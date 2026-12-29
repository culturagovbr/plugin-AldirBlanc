<?php

namespace AldirBlanc;

use MapasCulturais\App;
use MapasCulturais\i;
use MapasCulturais\Traits;
use MapasCulturais\Entities\AgentRelation;
use MapasCulturais\Entities\Opportunity;
use AldirBlanc\Entities\FederativeEntityAgentRelation;
use AldirBlanc\Dtos\ParAction;
use AldirBlanc\Dtos\GestorDocument;
use AldirBlanc\Exceptions\IntegrationError;
use AldirBlanc\Exceptions\MissingGestorDocument;
use AldirBlanc\Helpers\IntegrationTokenHelper;
use AldirBlanc\Integration\FederativeEntityDocument;
use AldirBlanc\Integration\IntegrationProvider;
use AldirBlanc\Integration\ParActionPageLimits;
use AldirBlanc\Enum\Role;
use AldirBlanc\Enum\SyncFailure;
use AldirBlanc\Services\CultBrRequestLogService;
use AldirBlanc\Services\FederativeEntityService;
use AldirBlanc\Services\FormularioEstrutura;
use AldirBlanc\Services\FormularioResultadoService;
use AldirBlanc\Services\ModeloPlanilhaService;
use AldirBlanc\Jobs\GestorCultJob;
use AldirBlanc\Jobs\OpportunityBatchSyncJob;
use AldirBlanc\Jobs\OpportunityForceResyncJob;
use AldirBlanc\Services\BeneficiariosService;
use AldirBlanc\Services\OpportunityService;
use AldirBlanc\Services\ParSituationService;
use AldirBlanc\Services\ResultadoAnexosService;
use AldirBlanc\Services\ResultadoDeParaService;
use AldirBlanc\Services\ResultadoService;
use AldirBlanc\Services\UserService;
use AldirBlanc\Services\UserAccessService;
use MapasCulturais\Entities\File;
use MapasCulturais\Exceptions\FileUploadError;
use MapasCulturais\Exceptions\Halt;
use MapasCulturais\Exceptions\SaveFileError;

class Controller extends \MapasCulturais\Controllers\EntityController
{
    use Traits\ControllerAPI;

    private const SYNC_SESSION_TTL = 300;

    /**
     * `false` = ainda não resolvido (null é um valor de retorno legítimo de getRequestedEntity(),
     * não pode ser usado como sentinela de "não resolvido").
     */
    protected $_requestedEntity = false;

    /**
     * Sobrescreve ControllerEntity::getRequestedEntity() (que só resolve por urlData['id'] ou
     * action 'create'/'index') para rotas como completeProfile, que não têm id na URL mas
     * precisam de uma entidade "solicitada" pro layout montar lockedFields/lockedFieldSeals.
     */
    public function getRequestedEntity(): ?\MapasCulturais\Entity
    {
        if ($this->_requestedEntity !== false) {
            return $this->_requestedEntity;
        }
        return parent::getRequestedEntity();
    }

    /** Gravado em OportunidadeCultJob após PUT update bem-sucedido no Cult; registra o timestamp do último envio. */
    public const OPPORTUNITY_META_CULT_BR_LAST_SYNCED_AT = 'cultBrLastSyncedAt';

    /** Id do edital no PAR, ecoado pelo CultBR na resposta do envio; chave das rotas de resultado. */
    public const OPPORTUNITY_META_CULT_BR_PAR_EDITAL_ID = 'cultBrParEditalId';

    /** Tipo de ação do edital no PAR; resolvido uma vez e persistido para montar o formulário sem HTTP. */
    public const OPPORTUNITY_META_CULT_BR_PAR_TIPO_ACAO_ID = 'cultBrParTipoAcaoId';

    /** Id do resultado VIGENTE no PAR (o último 201); substituído a cada retificação. */
    public const OPPORTUNITY_META_CULT_BR_PAR_EDITAL_RESULTADO_ID = 'cultBrParEditalResultadoId';

    /** Carimbo de alteração pendente do resultado, na FASE FINAL; aberto pela mudança, limpo pelo envio. */

    /** Hash do conteúdo do último resultado enviado; dispensa o reenvio quando a alteração não muda o payload. */
    public const OPPORTUNITY_META_CULT_BR_RESULTADO_LAST_HASH = 'cultBrResultadoLastPayloadHash';

    /** Situação do último envio do resultado, para o gestor e para o próximo envio. */
    public const OPPORTUNITY_META_CULT_BR_RESULTADO_ULTIMO_ENVIO = 'cultBrResultadoUltimoEnvio';

    public const OPPORTUNITY_META_CULT_BR_RESULTADO_FORM = 'cultBrResultadoFormData';

    /** De/para por edital: coluna do modelo de planilha => fonte que a alimenta. */
    public const OPPORTUNITY_META_CULT_BR_RESULTADO_PLANILHA_DE_PARA = 'cultBrResultadoPlanilhaDePara';

    /** Células que o gestor digitou, na inscrição de origem, com o modelo de planilha a que pertencem. */
    public const REGISTRATION_META_CULT_BR_RESULTADO_PLANILHA_LINHA = 'cultBrResultadoPlanilhaLinha';

    /** Só o plugin as grava: a API do core as tira da criação, do PATCH e do PUT da oportunidade. */
    public const OPPORTUNITY_META_CULT_BR_GRAVADAS_PELO_PLUGIN = [
        self::OPPORTUNITY_META_CULT_BR_RESULTADO_FORM,
        self::OPPORTUNITY_META_CULT_BR_RESULTADO_ULTIMO_ENVIO,
        self::OPPORTUNITY_META_CULT_BR_RESULTADO_PLANILHA_DE_PARA,
        self::OPPORTUNITY_META_CULT_BR_PAR_EDITAL_ID,
        self::OPPORTUNITY_META_CULT_BR_PAR_TIPO_ACAO_ID,
        self::OPPORTUNITY_META_CULT_BR_PAR_EDITAL_RESULTADO_ID,
    ];

    /** Paginação da aba "Logs CultBr" (GET_opportunityCultLogs). */
    private const CULT_LOGS_DEFAULT_LIMIT = 20;
    private const CULT_LOGS_MAX_LIMIT = 100;

    /** Paginação da grade de beneficiários (GET_resultadoBeneficiarios). */
    private const BENEFICIARIOS_DEFAULT_LIMIT = 50;
    private const BENEFICIARIOS_MAX_LIMIT = 200;

    /** Teto de oportunidades por requisição, no disparo e na consulta de status. */
    public const MAX_OPPORTUNITIES_PER_REQUEST = 500;

    function __construct() {}

    /**
     * Retorna os entes federados associados ao usuário atual
     * 
     * GET /aldirblanc/federative-entities
     */
    function GET_federativeEntities()
    {
        $app = App::i();

        if (!UserAccessService::isGestorCultBr()) {
            $this->json([]);
            return;
        }

        $agent = $app->user->profile;
        if (!$agent) {
            $this->json([]);
            return;
        }

        $relations = $app->em->getRepository(FederativeEntityAgentRelation::class)->findBy([
            'agent' => $agent,
            'status' => AgentRelation::STATUS_ENABLED,
        ]);

        $parSituation = new ParSituationService();
        $federativeEntities = [];
        foreach ($relations as $relation) {
            $federativeEntity = $relation->owner;
            if (!$federativeEntity) {
                continue;
            }

            $exercices = $federativeEntity->exercices ?? [];

            $federativeEntities[] = [
                'id' => $federativeEntity->id,
                'name' => $federativeEntity->name,
                'document' => $federativeEntity->document,
                'exercices' => $exercices,
                'hasParData' => !empty($exercices),
                'parReason' => $parSituation->reasonFor($federativeEntity),
            ];
        }

        $this->json($federativeEntities);
    }

    /**
     * Lista exercícios PAR (`exercices`) do ente selecionado na sessão (apenas gestor CultBR).
     * Não usa parâmetros de URL: o ente vem só da sessão.
     *
     * GET /aldirblanc/parExercicios
     */
    function GET_parExercicios()
    {
        if (!UserAccessService::isGestorCultBr()) {
            $this->json(['exercicios' => []]);
            return;
        }

        $sessionEntityId = FederativeEntityService::getSelectedFederativeEntityIdFromSession();
        $this->json([
            'federativeEntityId' => $sessionEntityId,
            'exercicios' => FederativeEntityService::getParExerciciosForSessionSelectedEntity(),
        ]);
    }

    /**
     * Histórico de envios da oportunidade ao CultBR (aba "Logs CultBr").
     * Restrito a admin: o payload traz dados internos da integração.
     *
     * A API do core monta a URL em segmentos, não em query string:
     * GET /aldirblanc/opportunityCultLogs/opportunityId:123/skip:0/limit:20/
     */
    public function GET_opportunityCultLogs(): void
    {
        $this->requireAuthentication();

        if (!UserAccessService::isAdmin()) {
            $this->errorJson(i::__('Permissão negada.'), 403);
            return;
        }

        $opportunityId = isset($this->data['opportunityId']) ? (int) $this->data['opportunityId'] : 0;
        if ($opportunityId < 1) {
            $this->errorJson(i::__('Informe a oportunidade.'), 400);
            return;
        }

        $app = App::i();
        if ($app->repo('Opportunity')->find($opportunityId) === null) {
            $this->errorJson(i::__('Oportunidade não encontrada.'), 404);
            return;
        }

        $skip = isset($this->data['skip']) ? max(0, (int) $this->data['skip']) : 0;
        $limit = isset($this->data['limit']) ? (int) $this->data['limit'] : self::CULT_LOGS_DEFAULT_LIMIT;
        $limit = max(1, min($limit, self::CULT_LOGS_MAX_LIMIT));

        $actionGroup = isset($this->data['action']) ? (string) $this->data['action'] : null;
        if ($actionGroup !== null && !isset(CultBrRequestLogService::ACTION_GROUPS[$actionGroup])) {
            $this->errorJson(i::__('Grupo de envio desconhecido.'), 400);
            return;
        }

        $logService = new CultBrRequestLogService();

        $this->json([
            'data' => $logService->findByOpportunity($opportunityId, $skip, $limit, $actionGroup),
            'total' => $logService->countByOpportunity($opportunityId, $actionGroup),
            'skip' => $skip,
            'limit' => $limit,
        ]);
    }

    /**
     * Estado do formulário de resultado do CultBR no edital (estrutura, respostas salvas, ciclo).
     *
     * GET /aldirblanc/resultadoFormulario?opportunityId={id}
     */
    public function GET_resultadoFormulario(): void
    {
        $opportunity = $this->resultadoFormularioOpportunity();
        if ($opportunity === null) {
            return;
        }

        try {
            $estado = (new FormularioResultadoService())->formStateForOpportunity($opportunity);
        } catch (IntegrationError $e) {
            $this->failResultadoFormulario($e);
            return;
        }

        $this->json($estado);
    }

    /** Só a situação do último envio: o card acompanha o andamento sem refazer o formulário. */
    public function GET_resultadoUltimoEnvio(): void
    {
        $opportunity = $this->resultadoFormularioOpportunity();
        if ($opportunity === null) {
            return;
        }

        $this->json(['ultimoEnvio' => (new ResultadoService())->ultimoEnvio((int) $opportunity->id)]);
    }

    /**
     * Salva respostas (inclusive parciais) do formulário de resultado e devolve o estado novo.
     *
     * POST /aldirblanc/resultadoFormulario — body: opportunityId, id_formulario_versao, respostas {id_questao: valor}
     */
    public function POST_resultadoFormulario(): void
    {
        $opportunity = $this->resultadoFormularioOpportunity();
        if ($opportunity === null) {
            return;
        }

        $service = new FormularioResultadoService();
        $estrutura = $this->estruturaParaPreencher($opportunity);
        if ($estrutura === null) {
            return;
        }

        $respostas = $this->data['respostas'] ?? null;
        if (!is_array($respostas) || $respostas === []) {
            $this->errorJson(i::__('Informe as respostas.'), 400);
            return;
        }

        if ($this->isRespostaDeOutraVersao($estrutura)) {
            $this->json(['versaoAlterada' => true] + $service->formStateForOpportunity($opportunity));
            return;
        }

        $erros = $service->saveRespostas($opportunity, $respostas, $estrutura);

        $this->json($service->formStateForOpportunity($opportunity) + ['erros' => (object) $erros]);
    }

    /** Estrutura do formulário do edital, quando o gestor já pode preenchê-lo; respondeu erro = null. */
    private function estruturaParaPreencher(Opportunity $opportunity): ?array
    {
        $service = new FormularioResultadoService();

        try {
            $estrutura = $service->formStructureForOpportunity((int) $opportunity->id);
        } catch (IntegrationError $e) {
            $this->failResultadoFormulario($e);
            return null;
        }

        $motivo = match (true) {
            $estrutura === null => i::__('Este edital não tem formulário de resultado no CultBR.'),
            $service->isAcaoSemResultado((int) $opportunity->id) => FormularioResultadoService::motivoAcaoSemResultado(),
            !$service->isFaseFinalPublicada($opportunity) => i::__('Publique o resultado final do edital para preencher o formulário.'),
            default => null,
        };

        if ($motivo !== null) {
            $this->errorJson($motivo, 400);
            return null;
        }

        return $estrutura;
    }

    /**
     * Guarda o arquivo na questão de documento e devolve o estado novo.
     *
     * POST /aldirblanc/resultadoAnexo?opportunityId={id} — multipart: id_formulario_versao, id_questao, arquivo
     */
    public function POST_resultadoAnexo(): void
    {
        $this->alteraAnexos(function (ResultadoAnexosService $anexos, int $idQuestao): ?string {
            $arquivo = $this->arquivoEnviado();

            try {
                return is_string($arquivo) ? $arquivo : $anexos->anexar($idQuestao, $arquivo);
            } catch (SaveFileError $e) {
                return $e->getMessage();
            }
        });
    }

    /**
     * Retira da questão o arquivo, que é apagado, e devolve o estado novo.
     *
     * POST /aldirblanc/resultadoAnexoRetirar — body: opportunityId, id_formulario_versao, id_questao, id_arquivo
     */
    public function POST_resultadoAnexoRetirar(): void
    {
        $this->alteraAnexos(
            fn(ResultadoAnexosService $anexos, int $idQuestao): ?string => $anexos->retirar($idQuestao, (int) ($this->data['id_arquivo'] ?? 0))
                ? null
                : i::__('Arquivo não encontrado nesta questão.'),
        );
    }

    /** @param callable(ResultadoAnexosService, int): ?string $alteracao devolve o motivo da recusa */
    private function alteraAnexos(callable $alteracao): void
    {
        $opportunity = $this->resultadoFormularioOpportunity();
        $estrutura = $opportunity === null ? null : $this->estruturaParaPreencher($opportunity);

        if ($estrutura === null) {
            return;
        }

        $service = new FormularioResultadoService();

        if ($this->isRespostaDeOutraVersao($estrutura)) {
            $this->json(['versaoAlterada' => true] + $service->formStateForOpportunity($opportunity));
            return;
        }

        $motivo = $alteracao(new ResultadoAnexosService($opportunity, $estrutura), (int) ($this->data['id_questao'] ?? 0));

        if ($motivo !== null) {
            $this->errorJson($motivo, 400);
            return;
        }

        $this->json($service->formStateForOpportunity($opportunity));
    }

    /** O arquivo recebido, ou o motivo de não haver um. */
    private function arquivoEnviado(): File|string
    {
        $campo = 'arquivo';

        if (!is_string($_FILES[$campo]['name'] ?? null)) {
            return $this->isCorpoAcimaDoLimite() ? i::__('O arquivo enviado é maior do que o permitido.') : i::__('Selecione um arquivo.');
        }

        // O mesmo nome que o upload do core grava.
        $nome = pathinfo($_FILES[$campo]['name']);
        $_FILES[$campo]['name'] = App::i()->slugify($nome['filename']) . '.' . ($nome['extension'] ?? '');

        try {
            return App::i()->handleUpload($campo, Opportunity::getFileClassName());
        } catch (FileUploadError $e) {
            return $e->getMessage();
        }
    }

    /** Acima do limite, o PHP descarta o corpo inteiro e só o tamanho declarado denuncia o motivo. */
    private function isCorpoAcimaDoLimite(): bool
    {
        return (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > App::i()->getMaxUploadSize(false) * 1024;
    }

    /** A aba aberta antes da troca de versão responde a questões que podem ter mudado de sentido. */
    private function isRespostaDeOutraVersao(array $estrutura): bool
    {
        $versao = $this->data['id_formulario_versao'] ?? null;

        return $versao !== null && (int) $versao !== (new FormularioEstrutura($estrutura))->versao();
    }

    /**
     * Enfileira o envio do resultado ao CultBR a pedido do gestor. É o único caminho do primeiro envio.
     *
     * POST /aldirblanc/resultadoEnviar — body: opportunityId
     */
    public function POST_resultadoEnviar(): void
    {
        $opportunity = $this->resultadoFormularioOpportunity();
        if ($opportunity === null) {
            return;
        }

        // O id recebido pode ser de uma fase: a raiz é quem identifica o edital no PAR e no job.
        $raiz = $opportunity->firstPhase ?: $opportunity;
        $faseFinal = $raiz->lastPhase;

        if (!FormularioResultadoService::isStatusComResultado($raiz)) {
            $this->errorJson(FormularioResultadoService::motivoEditalNaoPublicado(), 400);
            return;
        }

        if (!$faseFinal || !$faseFinal->publishedRegistrations) {
            $this->errorJson(i::__('Publique o resultado final do edital antes de enviar.'), 400);
            return;
        }

        $service = new ResultadoService();

        if (!$service->isEligibleForResultSync($faseFinal)) {
            $this->errorJson(i::__('Este edital ainda não está integrado ao CultBR.'), 400);
            return;
        }

        if ((new FormularioResultadoService())->isAcaoSemResultado((int) $raiz->id)) {
            $this->errorJson(FormularioResultadoService::motivoAcaoSemResultado(), 400);
            return;
        }

        $novoPedidoEm = $service->ultimoEnvio((int) $raiz->id)['novoPedidoEm'] ?? null;
        if ($novoPedidoEm !== null) {
            $hora = (new \DateTime($novoPedidoEm))->format('H:i');
            $this->errorJson(sprintf(i::__('Já há um envio em andamento. Um novo pedido poderá ser feito às %s.'), $hora), 409);
            return;
        }

        $revisao = $this->data['revisao'] ?? null;
        if ($revisao !== null && (string) $revisao !== (new FormularioResultadoService())->revisao($raiz)) {
            $this->errorJson(FormularioResultadoService::motivoRespostasDesatualizadas(), 400);
            return;
        }

        if (!$service->isResultadoFormComplete($raiz)) {
            $this->errorJson(
                ['message' => i::__('Complete o formulário do resultado antes de enviar.')] + $service->impedimentosDoEnvio($raiz),
                400,
            );
            return;
        }

        $totalPendentes = $service->totalPendentesDaPlanilha($raiz);
        if ($totalPendentes > 0) {
            $this->errorJson(['message' => ResultadoService::motivoPlanilhaPendente(), 'totalPendentes' => $totalPendentes], 400);
            return;
        }

        $service->enqueueResultadoSync($raiz);

        $this->json(['enfileirado' => true]);
    }

    /**
     * Colunas do modelo de planilha do edital, fontes possíveis e o de/para gravado.
     *
     * GET /aldirblanc/resultadoDePara?opportunityId=
     */
    public function GET_resultadoDePara(): void
    {
        $opportunity = $this->resultadoFormularioOpportunity();
        if ($opportunity === null) {
            return;
        }

        $service = new ResultadoDeParaService();
        $planilha = (new ModeloPlanilhaService())->daOportunidade((int) $opportunity->id);
        $modelo = $planilha['modelo'] ?? null;

        $this->json([
            'planilha' => $planilha === null ? null : array_diff_key($planilha, ['colunas' => true]),
            'colunas' => array_map(
                fn(array $coluna) => $coluna + ['porTipoDeProponente' => ResultadoDeParaService::isPorTipoDeProponente($coluna)],
                $planilha['colunas'] ?? [],
            ),
            'campos' => $service->camposDaFicha($opportunity),
            'dadosDaInscricao' => $service->dadosDaInscricao(),
            'tiposDeProponente' => $service->tiposDeProponente(),
        ] + $this->deParaParaATela($opportunity, $planilha ?? ['colunas' => []], [
            'fontes' => $service->fontes((int) $opportunity->id, $modelo),
            'equivalencias' => $service->equivalencias((int) $opportunity->id, $modelo),
        ]));
    }

    /**
     * Salva o de/para das colunas da planilha de resultado.
     *
     * POST /aldirblanc/resultadoDePara — body: opportunityId, mapeamento {coluna: fonte ou {tipo: fonte}},
     * equivalencias {coluna: {valor da fonte: opção}}
     */
    public function POST_resultadoDePara(): void
    {
        $opportunity = $this->resultadoFormularioOpportunity();
        if ($opportunity === null) {
            return;
        }

        $mapeamento = $this->data['mapeamento'] ?? [];
        if (!is_array($mapeamento)) {
            $this->errorJson(i::__('Informe o de/para.'), 400);
            return;
        }

        $planilha = $this->planilhaDoEdital($opportunity);
        if ($planilha === null) {
            return;
        }

        $equivalencias = $this->data['equivalencias'] ?? [];
        $gravado = (new ResultadoDeParaService())->salvar($opportunity, $planilha, $mapeamento, is_array($equivalencias) ? $equivalencias : []);

        $this->json(['recusas' => (object) $gravado['recusas']] + $this->deParaParaATela($opportunity, $planilha, $gravado));
    }

    /** (object): vazio precisa serializar como {} — como [] o cliente trataria o de/para como lista. */
    private function deParaParaATela(Opportunity $opportunity, array $planilha, array $gravado): array
    {
        return [
            'mapeamento' => (object) $gravado['fontes'],
            'equivalencias' => (object) array_map(fn(array $porValor) => (object) $porValor, $gravado['equivalencias']),
            'valoresSemOpcao' => (object) (new ResultadoDeParaService())->valoresSemOpcao($opportunity, $planilha, $gravado['fontes']),
        ];
    }

    /** Modelo de planilha do edital, ou null com o motivo já respondido. */
    private function planilhaDoEdital(Opportunity $opportunity): ?array
    {
        $planilha = (new ModeloPlanilhaService())->daOportunidade((int) $opportunity->id);

        if (($planilha['possui'] ?? null) === true) {
            return $planilha;
        }

        $isIndisponivel = $planilha !== null && $planilha['possui'] === null;
        $this->errorJson($planilha['motivo'] ?? i::__('Este edital ainda não está integrado ao CultBR.'), $isIndisponivel ? 502 : 400);

        return null;
    }

    /**
     * Beneficiários do edital para a grade de resultado, uma página por vez.
     *
     * GET /aldirblanc/resultadoBeneficiarios/opportunityId:123/skip:0/limit:50
     */
    public function GET_resultadoBeneficiarios(): void
    {
        $opportunity = $this->resultadoFormularioOpportunity();
        if ($opportunity === null) {
            return;
        }

        $planilha = $this->planilhaDoEdital($opportunity);
        if ($planilha === null) {
            return;
        }

        $service = new BeneficiariosService($planilha);
        $colunas = $planilha['colunas'];
        $faseFinal = $service->faseFinalPublicada($opportunity);
        $isRecusasAlemDoTeto = (new ResultadoService())->recusasDeCelula((int) $opportunity->id)['isAlemDoTeto'];

        // A tabela da aplicação já pagina e filtra; aqui só vêm as células das inscrições que ela listou.
        if (isset($this->data['registrationIds'])) {
            $ids = array_slice($this->idsInformados($this->data['registrationIds']), 0, self::BENEFICIARIOS_MAX_LIMIT);

            $this->json([
                'data' => $service->linhasDe($opportunity, $ids),
                'colunas' => $colunas,
                'faseFinal' => $faseFinal ? (int) $faseFinal->id : null,
                'recusasAlemDoTeto' => $isRecusasAlemDoTeto,
            ]);
            return;
        }

        $skip = isset($this->data['skip']) ? max(0, (int) $this->data['skip']) : 0;
        $limit = isset($this->data['limit']) ? (int) $this->data['limit'] : self::BENEFICIARIOS_DEFAULT_LIMIT;
        $limit = max(1, min($limit, self::BENEFICIARIOS_MAX_LIMIT));

        $pagina = $service->pagina($opportunity, $skip, $limit);

        $this->json([
            'data' => $pagina['linhas'],
            'total' => $pagina['total'],
            'skip' => $skip,
            'limit' => $limit,
            'colunas' => $colunas,
            'recusasAlemDoTeto' => $isRecusasAlemDoTeto,
        ]);
    }

    /** Aceita a lista como array ou como string separada por vírgula, e descarta o que não for id. */
    private function idsInformados(mixed $bruto): array
    {
        $itens = is_array($bruto) ? $bruto : explode(',', (string) $bruto);
        $ids = array_filter(array_map('intval', $itens), fn(int $id) => $id > 0);

        return array_values(array_unique($ids));
    }

    /**
     * Salva as células digitadas de uma linha da grade e devolve a linha recalculada.
     *
     * POST /aldirblanc/resultadoBeneficiarioLinha — body: opportunityId, registrationId, celulas
     */
    public function POST_resultadoBeneficiarioLinha(): void
    {
        $opportunity = $this->resultadoFormularioOpportunity();
        if ($opportunity === null) {
            return;
        }

        $registrationId = isset($this->data['registrationId']) ? (int) $this->data['registrationId'] : 0;
        $celulas = $this->data['celulas'] ?? null;
        if ($registrationId < 1 || !is_array($celulas)) {
            $this->errorJson(i::__('Informe a inscrição e as células.'), 400);
            return;
        }

        $planilha = $this->planilhaDoEdital($opportunity);
        if ($planilha === null) {
            return;
        }

        $service = new BeneficiariosService($planilha);
        if ($service->faseFinalPublicada($opportunity) === null) {
            $this->errorJson(i::__('O resultado deste edital ainda não foi publicado.'), 409);
            return;
        }

        $linha = $service->salvarCelulas($opportunity, $registrationId, $celulas);
        if ($linha === null) {
            $this->errorJson(i::__('Inscrição contemplada não encontrada neste edital.'), 404);
            return;
        }

        $this->json(['linha' => $linha]);
    }

    /** API da Conecta indisponível não é culpa do gestor: 502 com o motivo no log, como no catálogo. */
    private function failResultadoFormulario(IntegrationError $erro): void
    {
        App::i()->log->error('[CultBR] Não foi possível obter o formulário de resultado: ' . $erro->getMessage());

        $this->errorJson(i::__('Não recebemos dados pela API CultBr'), 502);
    }

    /** Resolve e autoriza o edital dos endpoints do formulário de resultado; respondeu erro = null. */
    private function resultadoFormularioOpportunity(): ?Opportunity
    {
        $this->requireAuthentication();

        $opportunityId = isset($this->data['opportunityId']) ? (int) $this->data['opportunityId'] : 0;
        if ($opportunityId < 1) {
            $this->errorJson(i::__('Informe a oportunidade.'), 400);
            return null;
        }

        $opportunity = App::i()->repo('Opportunity')->find($opportunityId);
        if ($opportunity === null) {
            $this->errorJson(i::__('Oportunidade não encontrada.'), 404);
            return null;
        }

        try {
            $this->checkOpportunityControlPermission($opportunity);
        } catch (\MapasCulturais\Exceptions\PermissionDenied) {
            $this->errorJson(i::__('Permissão negada.'), 403);
            return null;
        }

        return $opportunity;
    }

    /** Enfileira o reenvio ao CultBR da seleção: POST /aldirblanc/forceResyncOpportunities */
    public function POST_forceResyncOpportunities(): void
    {
        $this->requireAuthentication();

        if (!UserAccessService::isSaasSuperAdmin()) {
            $this->errorJson(i::__('Permissão negada.'), 403);
            return;
        }

        $ids = $this->requestedOpportunityIds();

        if ($ids === null) {
            $this->errorJson(i::__('Seleção inválida.'), 400);
            return;
        }

        if (!$ids) {
            $this->errorJson(i::__('Selecione ao menos uma oportunidade.'), 400);
            return;
        }

        if (count($ids) > self::MAX_OPPORTUNITIES_PER_REQUEST) {
            $this->errorJson($this->tooManyOpportunitiesMessage(), 400);
            return;
        }

        App::i()->enqueueOrReplaceJob(OpportunityForceResyncJob::SLUG, ['opportunityIds' => $ids]);

        // Aceitas, não enviadas: o job revalida a elegibilidade e descarta o que não passa.
        $this->json(['accepted' => count($ids)]);
    }

    /** Elegibilidade e último envio dos cards: GET /aldirblanc/opportunitiesSyncStatus/opportunityIds:1,2,3 */
    public function GET_opportunitiesSyncStatus(): void
    {
        $this->requireAuthentication();

        if (!UserAccessService::isSaasSuperAdmin()) {
            $this->errorJson(i::__('Permissão negada.'), 403);
            return;
        }

        $ids = $this->requestedOpportunityIds();

        if ($ids === null) {
            $this->errorJson(i::__('Seleção inválida.'), 400);
            return;
        }

        if (count($ids) > self::MAX_OPPORTUNITIES_PER_REQUEST) {
            $this->errorJson($this->tooManyOpportunitiesMessage(), 400);
            return;
        }

        $opportunityService = new OpportunityService();
        $opportunities = $opportunityService->findOpportunitiesForEligibilityCheck($ids);

        $logService = new CultBrRequestLogService();
        $lastLogs = $logService->findLastByOpportunities(array_keys($opportunities));
        $lastOutcomes = $logService->lastOutcomeByOpportunity($lastLogs);

        $status = [];
        foreach ($opportunities as $id => $opportunity) {
            $reason = $opportunityService->syncIneligibilityReason($opportunity);
            $lastLog = $lastLogs[$id] ?? null;

            $status[$id] = [
                'syncable' => $reason === null,
                'reason' => $reason ? i::__($reason->label()) : null,
                'lastSync' => $lastLog ? [
                    'result' => $lastOutcomes[$id]['result'],
                    'provider' => $lastOutcomes[$id]['provider'],
                    'date' => $lastLog->createTimestamp?->format(\DateTime::ATOM),
                ] : null,
            ];
        }

        $this->json($status);
    }

    private function tooManyOpportunitiesMessage(): string
    {
        return sprintf(i::__('Selecione no máximo %d oportunidades por vez.'), self::MAX_OPPORTUNITIES_PER_REQUEST);
    }

    /**
     * Ids da seleção, ou null se a entrada não for uma lista de ids; o GET manda separado por vírgula.
     *
     * @return int[]|null
     */
    private function requestedOpportunityIds(): ?array
    {
        $raw = $this->data['opportunityIds'] ?? null;

        if (is_string($raw)) {
            $raw = $raw === '' ? [] : explode(',', $raw);
        }

        if (!is_array($raw)) {
            return null;
        }

        $ids = [];
        foreach ($raw as $value) {
            $id = is_string($value) || is_int($value) ? filter_var(trim((string) $value), FILTER_VALIDATE_INT) : false;
            if ($id === false || $id < 1) {
                return null;
            }
            $ids[$id] = $id;
        }

        return array_values($ids);
    }

    /**
     * Lista ações do PAR diretamente da API CultBR.
     *
     * GET /aldirblanc/parAcoes
     */
    function GET_parAcoes()
    {
        $this->requireAuthentication();

        if (!UserAccessService::canAssociatePARAction()) {
            $this->errorJson(i::__('Permissão negada.'), 403);
            return;
        }

        $skip = isset($this->data['skip']) ? (int) $this->data['skip'] : ParActionPageLimits::DEFAULT_SKIP;
        $limit = isset($this->data['limit']) ? (int) $this->data['limit'] : ParActionPageLimits::DEFAULT_LIMIT;

        try {
            $page = $this->integrationProvider()->listParActions($skip, $limit);
        } catch (\Throwable $exception) {
            $this->failParActionsCatalog($exception->getMessage(), $this->apiRespondeuAoCatalogo($exception));
            return;
        }

        if (!$page->items) {
            $this->failParActionsCatalog('a API respondeu sem nenhuma ação', apiRespondeu: true);
            return;
        }

        $normalizedData = array_values(array_filter(array_map(
            fn(ParAction $action) => $action->label !== '' ? $action->toArray() : null,
            $page->items
        )));
        $normalizedData = $this->removeDuplicatedParActions($normalizedData);
        $normalizedData = $this->sortParActionsByLabel($normalizedData);

        $this->json([
            'pagination' => [
                'skip' => $page->skip,
                'limit' => $page->limit,
                'total' => $page->total,
                'next' => $page->next,
                'previous' => $page->previous,
            ],
            'data' => $normalizedData,
        ]);
    }

    /** Responde a falha do catálogo deixando no log o motivo, que a mensagem de tela não carrega. */
    private function failParActionsCatalog(string $motivo, bool $apiRespondeu): void
    {
        App::i()->log->error("[CultBR] Não foi possível listar as ações do PAR: {$motivo}");

        if ($apiRespondeu) {
            $this->errorJson(i::__('Não recebemos dados pela API CultBr'), 502);
            return;
        }

        $this->errorJson(i::__('Não conseguimos estabelecer conexão com a API CultBr'), 504);
    }

    /** Só o que nunca chegou a ter resposta é indisponibilidade; o resto a API respondeu. */
    private function apiRespondeuAoCatalogo(\Throwable $exception): bool
    {
        return $exception instanceof IntegrationError
            && $exception->kind() !== IntegrationError::KIND_TRANSPORT;
    }

    protected function removeDuplicatedParActions(array $actions): array
    {
        $uniqueActions = [];
        $seenLabels = [];

        foreach ($actions as $action) {
            $label = trim((string) ($action['label'] ?? ''));
            $labelKey = $this->getParActionLabelKey($label);

            if ($labelKey === '' || isset($seenLabels[$labelKey])) {
                continue;
            }

            $seenLabels[$labelKey] = true;
            $uniqueActions[] = $action;
        }

        return $uniqueActions;
    }

    protected function getParActionLabelKey(string $label): string
    {
        if (preg_match('/^\s*([0-9]+(?:\.[0-9]+)*)\b/u', $label, $matches)) {
            return $matches[1];
        }

        return mb_strtolower($label);
    }

    protected function sortParActionsByLabel(array $actions): array
    {
        usort($actions, fn(array $firstAction, array $secondAction) => strnatcasecmp(
            (string) ($firstAction['label'] ?? ''),
            (string) ($secondAction['label'] ?? '')
        ));

        return $actions;
    }

    /**
     * Dispara a sincronização
     * 
     * POST /aldirblanc/start-sync
     */
    function POST_startSync()
    {
        $app = App::i();
        $userId = $app->user->id ?? 'N/A';

        // Evita disparos paralelos enquanto a sincronização atual ainda está em andamento
        $syncStarted = isset($_SESSION['gestor_cult_sync_started']) && $_SESSION['gestor_cult_sync_started'] === true;
        $syncCompleted = isset($_SESSION['gestor_cult_sync_completed']) && $_SESSION['gestor_cult_sync_completed'] === true;
        if ($syncStarted && !$syncCompleted && !$this->isSyncSessionStale()) {
            $app->log->info("[Gestores CultBR] startSync ignorado: sincronização já em andamento | Usuário ID: {$userId}");
            $this->json(['started' => true]);
            return;
        }

        $app->log->info("[Gestores CultBR] startSync disparado | Usuário ID: {$userId}");

        // Marca que o sync começou e limpa a marca de modo degradado anterior
        $_SESSION['gestor_cult_sync_started'] = true;
        $_SESSION['gestor_cult_sync_completed'] = false;
        $_SESSION['gestor_cult_sync_started_at'] = time();
        unset($_SESSION['gestor_cult_sync_degraded']);

        // Dispara a sincronização em background
        try {
            $syncExecuted = $this->createGestorCultJob($this->gestorDocument())->sync();

            // Só o lock devolve false, e lock ativo é concorrência local: o sync está em curso
            // em outra requisição, ou acabou de terminar. Dizer "sem conexão" com a API no ar
            // mandaria o gestor esperar por nada — o caminho é consultar o status.
            if (!$syncExecuted) {
                $app->log->info("[Gestores CultBR] startSync concorrente, delegando ao status | Usuário ID: {$userId}");

                $this->json(['started' => true]);
                return;
            }

            $_SESSION['gestor_cult_sync_completed'] = true;
            $this->enqueueBatchSyncJobs($app->user->profile);
        } catch (Halt $e) {
            throw $e;
        } catch (\Throwable $e) {
            $falha = $this->syncFailureFor($e);
            $userId = $app->user->id ?? 'N/A';

            // Único alerta da falha: o job registra o contexto, mas não sabe classificar a causa.
            $app->log->critical("[Gestores CultBR] Sincronização falhou ({$falha->value}) | Usuário ID: {$userId} | Erro: " . $e->getMessage() . " | Código: " . $e->getCode());

            $this->enterDespiteSyncFailure($falha->value);
            $this->json(['started' => true, 'degraded' => true]);
            return;
        }

        $app->log->info("[Gestores CultBR] startSync finalizado | Usuário ID: {$userId}");
        $this->json(['started' => true]);
    }

    /** Classifica a causa da falha para o alerta no log; a entrada segue em modo degradado. */
    protected function syncFailureFor(\Throwable $e): SyncFailure
    {
        if (!$e instanceof IntegrationError) {
            return SyncFailure::InternalError;
        }

        if ($e->kind() === IntegrationError::KIND_CONFIGURATION) {
            return SyncFailure::ConfigurationError;
        }

        // As duas APIs divergem aqui: credencial recusada é 403 na Gestão e 401 na Conecta.
        if (in_array($e->httpStatus(), [401, 403], true)) {
            return SyncFailure::CredentialRefused;
        }

        $foraDoContrato = in_array($e->kind(), [IntegrationError::KIND_CONTRACT, IntegrationError::KIND_PARSE], true);

        return $foraDoContrato ? SyncFailure::UnexpectedResponse : SyncFailure::ApiUnavailable;
    }

    /** Sem CPF no perfil não há o que consultar: a chamada iria para a API com o documento vazio. */
    private function gestorDocument(): GestorDocument
    {
        $cpf = $this->getGestorCpf();
        if ($cpf === '') {
            throw new MissingGestorDocument();
        }

        return new GestorDocument($cpf);
    }

    protected function getGestorCpf(): string
    {
        return (new UserService())->getCpf();
    }

    protected function integrationProvider(): IntegrationProvider
    {
        return Plugin::getInstance()->integrationProvider();
    }

    protected function createGestorCultJob(GestorDocument $gestorDocument): GestorCultJob
    {
        return new GestorCultJob($gestorDocument);
    }

    protected function enqueueBatchSyncJobs(?\MapasCulturais\Entities\Agent $agent): void
    {
        if (!$agent) {
            return;
        }

        $subsiteId = (int) env('ALDIRBLANC_SUBSITE_ID', 0);
        if (!$subsiteId) {
            return;
        }

        App::i()->enqueueOrReplaceJob(OpportunityBatchSyncJob::SLUG, [
            'agentId'   => $agent->id,
            'subsiteId' => $subsiteId,
        ]);
    }

    /** Falha da sincronização nunca barra a entrada: papel e vínculos gravados ficam como estão. */
    private function enterDespiteSyncFailure(string $causa): void
    {
        $_SESSION['gestor_cult_sync_completed'] = true;
        $_SESSION['gestor_cult_sync_degraded'] = true;

        $userId = App::i()->user->id ?? 'N/A';
        App::i()->log->warning("[Gestores CultBR] Entrando apesar da falha da sincronização (modo degradado) | Usuário ID: {$userId} | Causa: {$causa}");
    }

    protected function isSyncSessionStale(): bool
    {
        $startedAt = $_SESSION['gestor_cult_sync_started_at'] ?? null;

        return is_numeric($startedAt) && ((time() - (int) $startedAt) > self::SYNC_SESSION_TTL);
    }

    /**
     * Entrada em modo degradado quando a própria requisição de sincronização falhou sem responder.
     * Só vale depois de uma tentativa real nesta sessão, para não servir de atalho que pula a sincronização.
     *
     * POST /aldirblanc/enter-degraded
     */
    public function POST_enterDegraded(): void
    {
        $syncStarted = isset($_SESSION['gestor_cult_sync_started']) && $_SESSION['gestor_cult_sync_started'] === true;
        $syncCompleted = isset($_SESSION['gestor_cult_sync_completed']) && $_SESSION['gestor_cult_sync_completed'] === true;

        if ($syncCompleted) {
            $this->json(['entered' => true]);
            return;
        }

        if (!$syncStarted) {
            $this->errorJson(i::__('Nenhuma sincronização foi iniciada nesta sessão.'), 409);
            return;
        }

        $this->enterDespiteSyncFailure('requisição de sincronização sem resposta');
        $this->json(['entered' => true, 'degraded' => true]);
    }

    /**
     * Faz logout quando há erro de consolidação
     * 
     * POST /aldirblanc/logout-on-error
     */
    function POST_logoutOnError()
    {
        $app = App::i();
        $userId = $app->user->id ?? 'N/A';
        $app->log->info("[Gestores CultBR] Logout por erro de consolidação | Usuário ID: {$userId}");

        // Limpa todas as flags de sync
        unset($_SESSION['gestor_cult_sync_started']);
        unset($_SESSION['gestor_cult_sync_completed']);
        unset($_SESSION['gestor_cult_sync_started_at']);
        unset($_SESSION['gestor_cult_sync_degraded']);
        unset($_SESSION['selectedFederativeEntity']);
        unset($_SESSION['federative_entity_redirect_uri']);
        
        // Faz logout
        $app->auth->logout();
        
        // Redireciona para login
        $this->json([
            'success' => true,
            'redirectTo' => $app->createUrl('auth', 'login')
        ]);
    }

    /**
     * Verifica o status da sincronização
     * Retorna true quando a sincronização terminar
     * 
     * GET /aldirblanc/check-sync-status
     */
    function GET_checkSyncStatus()
    {
        $app = App::i();
        $userId = $app->user->id ?? 'N/A';
        $sessionId = session_id() ?: 'N/A';

        // Verifica se o sync foi iniciado
        $syncStarted = isset($_SESSION['gestor_cult_sync_started']) && $_SESSION['gestor_cult_sync_started'] === true;

        // Verifica se o sync foi concluído
        $syncCompleted = isset($_SESSION['gestor_cult_sync_completed']) && $_SESSION['gestor_cult_sync_completed'] === true;

        $app->log->info("[Gestores CultBR] checkSyncStatus chamado | Usuário ID: {$userId} | Sessão: {$sessionId} | started: " . ($syncStarted ? '1' : '0') . " | completed: " . ($syncCompleted ? '1' : '0'));

        // Se o sync não foi iniciado, ainda não está pronto
        if (!$syncStarted && !$syncCompleted) {
            $app->log->info("[Gestores CultBR] checkSyncStatus: sync não iniciado, retornando ready=false | Usuário ID: {$userId} | Sessão: {$sessionId}");
            $this->json(['ready' => false]);
            return;
        }

        if ($syncStarted && !$syncCompleted && $this->isSyncSessionStale()) {
            $this->enterDespiteSyncFailure('sessão de sincronização vencida');
            $syncCompleted = true;
        }

        if ($syncCompleted) {
            $app->log->info("[Gestores CultBR] checkSyncStatus: concluído, retornando ready=true | Usuário ID: {$userId} | Sessão: {$sessionId}");
            $this->json(['ready' => true]);
            return;
        }

        // Sync ainda em andamento
        $app->log->info("[Gestores CultBR] checkSyncStatus: sync em andamento, retornando ready=false | Usuário ID: {$userId} | Sessão: {$sessionId}");
        $this->json(['ready' => false]);
    }

    /**
     * Página de consolidação de dados (tela de loading)
     * 
     * GET /aldirblanc/consolidating-data
     */
    public function GET_consolidatingData()
    {
        $app = App::i();
        $userId = $app->user->id ?? 'N/A';

        $syncCompleted = isset($_SESSION['gestor_cult_sync_completed']) && $_SESSION['gestor_cult_sync_completed'] === true;

        if ($syncCompleted) {
            $app->log->info("[Gestores CultBR] consolidatingData: sync já concluído, redirecionando ao painel | Usuário ID: {$userId}");
            $app->redirect($app->createUrl('panel', 'index'));
            return;
        }

        $app->log->info("[Gestores CultBR] consolidatingData: exibindo tela de consolidação (vai disparar sync) | Usuário ID: {$userId}");
        // Mostra a tela de consolidação (que vai disparar o sync)
        $this->render('consolidating-data');
    }

    /**
     * Limpa a seleção e redireciona para a página de seleção
     * 
     * GET /aldirblanc/change-federative-entity
     */
    public function GET_changeFederativeEntity()
    {
        $app = App::i();

        // Limpa a seleção da sessão
        unset($_SESSION['selectedFederativeEntity']);
        unset($_SESSION['federative_entity_redirect_uri']);

        // Redireciona para a página de seleção
        $url = $app->createUrl('aldirblanc', 'selectFederativeEntity');
        $app->redirect($url);
    }

    /**
     * Página para seleção de entidade federativa
     * 
     * GET /aldirblanc/select-federative-entity
     */
    public function GET_selectFederativeEntity()
    {
        $app = App::i();

        // Se já tem uma seleção válida, redireciona para onde estava
        if (isset($_SESSION['selectedFederativeEntity'])) {
            $redirectUri = $_SESSION['federative_entity_redirect_uri'] ?? $app->createUrl('panel', 'index');
            unset($_SESSION['federative_entity_redirect_uri']);
            $app->redirect($redirectUri);
            return;
        }

        $this->render('select-federative-entity');
    }

    /**
     * Salva a entidade federativa selecionada na sessão
     * 
     * POST /aldirblanc/select-federative-entity
     */
    public function POST_selectFederativeEntity()
    {
        $app = App::i();

        $entityId = $this->data['entityId'] ?? null;

        if (!$entityId || !is_numeric($entityId)) {
            $this->errorJson(i::__('ID da entidade federativa não informado'), 400);
            return;
        }

        if (!UserAccessService::isGestorCultBr()) {
            $this->errorJson(i::__('Permissão negada.'), 403);
            return;
        }

        $agent = $app->user->profile;
        if (!$agent) {
            $this->errorJson(i::__('Permissão negada.'), 403);
            return;
        }

        // Não confia em entityName/entityDocument enviados pelo client: só aceita o entityId
        // se houver de fato uma FederativeEntityAgentRelation do agente logado para ele, e usa
        // os dados reais da entidade (não o que o client mandou) ao gravar na sessão.
        $relation = $app->em->getRepository(FederativeEntityAgentRelation::class)->findOneBy([
            'agent' => $agent,
            'owner' => (int) $entityId,
        ]);

        if (!$relation || !$relation->owner) {
            $this->errorJson(i::__('Você não tem permissão para selecionar este Ente Federado.'), 403);
            return;
        }

        $entityDocument = $relation->owner->document;

        // Salva na sessão como JSON
        $federativeEntity = [
            'id' => $relation->owner->id,
            'name' => $relation->owner->name,
            'document' => $entityDocument
        ];
        $_SESSION['selectedFederativeEntity'] = json_encode($federativeEntity);

        $userId = $app->user->id ?? 'N/A';
        $app->log->info("[Gestores CultBR] Ente Federado selecionado | Usuário ID: {$userId} | Ente ID: {$entityId} | Documento: " . ($entityDocument ?? 'N/A'));

        // Limpa cache de permissões sempre que o Ente Federado é alterado
        $userAgent = $app->user->profile;
        if ($userAgent) {
            if (method_exists($userAgent, 'clearPermissionCache')) {
                $userAgent->clearPermissionCache();
            }
            
            // Dispara hook para que outros módulos possam limpar cache também
            $app->applyHook('aldirblanc.selectFederativeEntity:after');
        }

        // Retorna a URI de redirecionamento se houver
        $redirectUri = $_SESSION['federative_entity_redirect_uri'] ?? null;
        if ($redirectUri) {
            unset($_SESSION['federative_entity_redirect_uri']);
        }

        $this->json([
            'success' => true,
            'entityId' => $relation->owner->id,
            'redirectUri' => $redirectUri
        ]);
    }

    /**
     * Página para complementar cadastro (apenas campos obrigatórios faltantes).
     * Exibida antes da escolha do ente (gestor) ou antes do painel (usuário comum).
     * GET /aldirblanc/complete-profile
     */
    public function GET_completeProfile()
    {
        $app = App::i();

        if ($app->user->is('guest')) {
            $app->redirect($app->createUrl('auth', 'login'));
            return;
        }

        $profile = $app->user->profile;
        if (!$profile) {
            $app->redirect($app->createUrl('panel', 'index'));
            return;
        }

        $theme = $app->view;
        if (!method_exists($theme, 'getRequeredsAgentIndividualMetadata') || !method_exists($theme, 'hasRequiredAgentFieldsFilled')) {
            $app->redirect($app->createUrl('panel', 'index'));
            return;
        }

        $profile->refresh();
        if ($theme->hasRequiredAgentFieldsFilled($profile)) {
            if (UserAccessService::isGestorCultBr() && !isset($_SESSION['selectedFederativeEntity'])) {
                $app->redirect($app->createUrl('aldirblanc', 'selectFederativeEntity'));
            } else {
                $app->redirect($app->createUrl('panel', 'index'));
            }
            return;
        }

        $redirectUri = $app->createUrl('panel', 'index');
        if (UserAccessService::isGestorCultBr() && !isset($_SESSION['selectedFederativeEntity'])) {
            $redirectUri = $app->createUrl('aldirblanc', 'selectFederativeEntity');
        }
        $app->view->jsObject['completeProfile'] = [
            'redirectUri' => $redirectUri,
        ];

        // Define a entidade solicitada para o layout/Theme (evita "lockedFields on null" no Theme.php)
        // — ver getRequestedEntity() sobrescrito acima, que de fato expõe isto pro core.
        $this->_requestedEntity = $profile;

        $this->render('complete-profile', [
            'entity' => $profile,
        ]);
    }

    /**
     * Salva os dados do formulário de complementação e redireciona.
     * POST /aldirblanc/complete-profile
     */
    public function POST_completeProfile()
    {
        $app = App::i();

        if ($app->user->is('guest')) {
            $this->errorJson('Não autorizado', 403);
            return;
        }

        $profile = $app->user->profile;
        if (!$profile) {
            $this->errorJson('Perfil não encontrado', 400);
            return;
        }

        $theme = $app->view;
        if (!method_exists($theme, 'getRequeredsAgentIndividualMetadata')) {
            $this->errorJson('Configuração indisponível', 500);
            return;
        }

        $data = $this->data;
        $requiredKeys = $theme->getRequeredsAgentIndividualMetadata();

        try {
            foreach ($requiredKeys as $key) {
                if (!array_key_exists($key, $data)) {
                    continue;
                }
                $value = $data[$key];
                if (is_array($value) && empty($value)) {
                    $value = null;
                }
                $profile->$key = $value;
            }

            // Usa a validação declarativa do próprio metadado (agent-types.php: v::email(), v::brPhone(),
            // formato de CPF etc.) — o mesmo mecanismo que o PATCH genérico do agente usa. Sem isso, esse
            // endpoint aceitava qualquer valor pras chaves obrigatórias. Só bloqueia pelos campos que vieram
            // no corpo desta requisição (não por outros campos já inválidos antes, fora do que foi pedido aqui).
            $relevantErrors = array_intersect_key($profile->validationErrors, $data);
            if ($relevantErrors) {
                $this->errorJson($relevantErrors);
                return;
            }

            $profile->save(true);
        } catch (Halt $e) {
            // errorJson()/json() chamados dentro deste try (validação acima) halt via exceção —
            // deixa passar direto, sem cair no catch genérico abaixo.
            throw $e;
        } catch (\Throwable $e) {
            // Valor mal formatado pra um campo tipado (ex.: data inválida em dataDeNascimento)
            // lança exceção do próprio setter/Doctrine — não deixa subir sem tratamento.
            $app->log->error("[CompleteProfile] Erro ao salvar campos do perfil | Usuário ID: {$app->user->id} | Erro: " . $e->getMessage());
            $this->errorJson(i::__('Não foi possível salvar os dados informados. Verifique os valores e tente novamente.'), 400);
            return;
        }

        // Revalida a partir do estado real (não confia em "salvei o que veio no corpo, logo terminei") —
        // quem normalmente persiste os campos é o PATCH genérico do agente, chamado antes deste endpoint
        // pelo front; sem essa revalidação, uma chamada com corpo vazio (ou direta, sem o PATCH) declararia
        // sucesso mesmo com o perfil ainda incompleto.
        $profile->refresh();
        if (method_exists($theme, 'hasRequiredAgentFieldsFilled') && !$theme->hasRequiredAgentFieldsFilled($profile)) {
            $this->json([
                'success' => false,
                'redirectUri' => $app->createUrl('aldirblanc', 'completeProfile'),
            ]);
            return;
        }

        $redirectUri = $app->createUrl('panel', 'index');
        if (UserAccessService::isGestorCultBr() && !isset($_SESSION['selectedFederativeEntity'])) {
            $redirectUri = $app->createUrl('aldirblanc', 'selectFederativeEntity');
        }

        $this->json([
            'success' => true,
            'redirectUri' => $redirectUri,
        ]);
    }

    /**
     * Persiste descrição curta e metadados PAR após "usar modelo", sem passar pelo PATCH da oportunidade
     * (evita validações e merges do tema nesse fluxo parcial).
     *
     * POST /aldirblanc/save-opportunity-post-generate
     *
     * Body JSON: opportunityId (obrigatório), shortDescription (obrigatório),
     * parExercicioId, parMetaId, parAcaoId, parAtividadeId (opcionais).
     */
    public function POST_saveOpportunityPostGenerate(): void
    {
        $application = App::i();

        $this->requireAuthentication();

        $requestBody = $this->data;
        $opportunityId = isset($requestBody['opportunityId'])
            ? (int) $requestBody['opportunityId']
            : 0;
        if ($opportunityId < 1) {
            $this->errorJson(['opportunityId' => [i::__('ID da oportunidade inválido.')]], 400);
            return;
        }

        $shortDescriptionRaw = $requestBody['shortDescription'] ?? null;
        if ($shortDescriptionRaw !== null && !is_string($shortDescriptionRaw) && !is_numeric($shortDescriptionRaw)) {
            $this->errorJson(['shortDescription' => [i::__('O campo "Descrição curta" tem um formato inválido.')]], 400);
            return;
        }

        $shortDescriptionFromRequest = trim((string) $shortDescriptionRaw);
        if ($shortDescriptionFromRequest === '') {
            $this->errorJson(['shortDescription' => [i::__('O campo "Descrição curta" é obrigatório.')]], 400);
            return;
        }

        /** @var Opportunity|null $opportunity */
        $opportunity = $application->repo('Opportunity')->find($opportunityId);
        if (!$opportunity) {
            $this->errorJson(['opportunityId' => [i::__('Oportunidade não encontrada.')]], 404);
            return;
        }

        try {
            $this->checkOpportunityControlPermission($opportunity);
        } catch (\MapasCulturais\Exceptions\PermissionDenied) {
            $this->errorJson(i::__('Permissão negada.'), 403);
            return;
        } catch (\Throwable $permissionCheckFailure) {
            $application->log->error(
                '[AldirBlanc] saveOpportunityPostGenerate: falha ao verificar permissão: '
                . $permissionCheckFailure->getMessage()
            );
            $this->errorJson(i::__('Não foi possível verificar a permissão. Tente novamente.'), 500);
            return;
        }

        $parInstrumentMetadataKeys = [
            'parExercicioId',
            'parMetaId',
            'parAcaoId',
            'parAtividadeId',
        ];
        $requestIncludesAnyParField = false;
        foreach ($parInstrumentMetadataKeys as $parFieldKey) {
            if (array_key_exists($parFieldKey, $requestBody)) {
                $requestIncludesAnyParField = true;
                break;
            }
        }

        try {
            $opportunity->shortDescription = $shortDescriptionFromRequest;

            if ($requestIncludesAnyParField) {
                foreach ($parInstrumentMetadataKeys as $parFieldKey) {
                    if (!array_key_exists($parFieldKey, $requestBody)) {
                        continue;
                    }
                    $incomingParFieldValue = $requestBody[$parFieldKey];
                    $normalizedParMetadataValue =
                        ($incomingParFieldValue === null || $incomingParFieldValue === '')
                            ? null
                            : (string) $incomingParFieldValue;
                    $opportunity->setMetadata($parFieldKey, $normalizedParMetadataValue);
                }
            }

            $this->saveOpportunityAfterPostGenerate($opportunity);
        } catch (\Throwable $persistenceOrMetadataFailure) {
            $application->log->error(
                '[AldirBlanc] saveOpportunityPostGenerate: '
                . $persistenceOrMetadataFailure->getMessage()
            );
            $this->errorJson(i::__('Não foi possível salvar os dados. Tente novamente.'), 500);
            return;
        }

        $this->json(['success' => true, 'id' => $opportunity->id]);
    }

    /**
     * Extraído como ponto de extensão para permitir testar o catch genérico de
     * saveOpportunityPostGenerate sem depender de um cenário real de falha de ACL.
     */
    protected function checkOpportunityControlPermission(Opportunity $opportunity): void
    {
        $opportunity->checkPermission('@control');
    }

    /**
     * Extraído como ponto de extensão para permitir testar o catch de persistência de
     * saveOpportunityPostGenerate sem depender de uma falha real de banco/Doctrine.
     */
    protected function saveOpportunityAfterPostGenerate(Opportunity $opportunity): void
    {
        $opportunity->save(true);
    }

    /*
     * GET /aldirblanc/federative-entity/{document}/opportunities
     */
    public function API_integrationFederativeEntityOpportunities()
    {
        $app = App::i();

        $method = strtoupper($app->request->getMethod());
        if ($method !== 'GET') {
            $this->json(['error' => true, 'message' => 'Método ' . $method . ' não permitido'], 405);
            return;
        }

        IntegrationTokenHelper::validateOrFail();

        $this->_getIntegrationFederativeEntityOpportunities();
    }

    protected function _getIntegrationFederativeEntityOpportunities(): void
    {
        $app = App::i();

        $cacheTTL = (int) ($app->plugins['AldirBlanc']->config['integration']['cacheTTL']);
        $subsiteId = (int) ($app->plugins['AldirBlanc']->config['integration']['subsiteId'] ?? null);

        // Extrai o CNPJ do path: /(api/)aldirblanc/federative-entity/{document}/opportunities
        $pathParts = array_values(array_filter(explode('/', $app->request->getPathInfo())));
        $feIdx = array_search('federative-entity', $pathParts);
        $document = ($feIdx !== false && ($pathParts[$feIdx + 2] ?? null) === 'opportunities')
            ? FederativeEntityDocument::normalize($pathParts[$feIdx + 1] ?? null)
            : '';

        if ($document === '') {
            $this->json(['error' => true, 'message' => 'document (CNPJ) não informado'], 400);
            return;
        }

        $cacheKey = "aldirblanc:integration_opportunities:federative_entity:{$subsiteId}:document:{$document}";
        if ($app->cache->contains($cacheKey)) {
            $this->json($app->cache->fetch($cacheKey));
            return;
        }

        $service = new OpportunityService();
        $opportunities = $service->findOpportunitiesByFederativeEntity($document, $subsiteId);

        $data = array_map(fn($opp) => $service->mapOpportunityToIntegrationPayload($opp), $opportunities);

        $response = [
            'success' => true,
            'data' => array_values($data),
        ];
        $app->cache->save($cacheKey, $response, $cacheTTL);

        $this->json($response);
    }

    /*
    * Endpoint de integração de oportunidades
     *
     * GET /aldirblanc/opportunities/{id}
     */
    public function API_integrationOpportunities()
    {
        $app = App::i();

        // validação via JWT de "Meus Aplicativos"
        IntegrationTokenHelper::validateOrFail();

        $method = strtoupper($app->request->getMethod());

        if ($method === 'GET') {
            return $this->_getIntegrationOpportunities();
        }

        $this->json(['error' => true, 'message' => 'Método ' . $method . ' não permitido'], 405);
    }

    private function _getIntegrationOpportunities()
    {
        $app = App::i();

        $cacheTTL = (int) ($app->plugins['AldirBlanc']->config['integration']['cacheTTL']);

        // Obtém o ID da oportunidade
        $idOportunity = $this->data['id'] ?? null;

        // Verifica se o ID da oportunidade foi informado
        if (!$idOportunity) {
            $this->json(['error' => true, 'message' => 'ID da oportunidade não informado'], 400);
            return;
        }

        // verifica se a oportunidade já está em cache
        $cacheKey = "aldirblanc:integration_opportunity:{$idOportunity}";
        if ($app->cache->contains($cacheKey)) {
            $this->json($app->cache->fetch($cacheKey));
            return;
        }

        $service = new OpportunityService();
        // Obtém a oportunidade com metadados, arquivos, subsite e primeira fase
        $opportunity = $service->findOpportunityWithIntegrationData((int) $idOportunity);

        // Verifica se a oportunidade existe
        if (!$opportunity) {
            $this->json(['error' => true, 'message' => 'Oportunidade não encontrada'], 404);
            return;
        }

        // Verifica se a oportunidade está no subsite configurado para integração
        $subsiteId = (int) ($app->plugins['AldirBlanc']->config['integration']['subsiteId'] ?? null);
        if (!$opportunity->subsite || (isset($opportunity->subsite->id) && $opportunity->subsite->id !== $subsiteId)) {
            $this->json(['error' => true, 'message' => 'Oportunidade não encontrada no subsite configurado'], 404);
            return;
        }

        $federativeEntityId = $opportunity->getMetadata('federativeEntityId') ?? $service->getRawMetadataValue($opportunity, 'federativeEntityId');
        // verifica se a oportunidade tem o federativeEntityId
        if (!$federativeEntityId) {
            $this->json(['error' => true, 'message' => 'Oportunidade não tem o federativeEntityId'], 404);
            return;
        }

        $payload = $service->mapOpportunityToIntegrationPayload($opportunity);

        $response = [
            'success' => true,
            'data' => $payload
        ];
        $app->cache->save($cacheKey, $response, $cacheTTL);

        $this->json($response);
    }

}
