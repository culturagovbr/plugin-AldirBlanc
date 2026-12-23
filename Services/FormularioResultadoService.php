<?php

namespace AldirBlanc\Services;

use AldirBlanc\Controller;
use AldirBlanc\Dtos\OpportunityId;
use AldirBlanc\Dtos\ParEditalId;
use AldirBlanc\Exceptions\IntegrationError;
use AldirBlanc\Integration\FetchesFormularioResultado;
use AldirBlanc\Integration\FetchesResultadoPermitido;
use AldirBlanc\Plugin;
use MapasCulturais\App;
use MapasCulturais\Entities\Opportunity;
use MapasCulturais\Entities\OpportunityFile;
use MapasCulturais\Entities\Registration;
use MapasCulturais\i;

/** Estrutura do formulário de resultado do PAR: resolve o tipo de ação do edital e busca com cache. */
class FormularioResultadoService
{
    public const ESTADO_SEM_FORMULARIO = 'sem-formulario';
    public const ESTADO_ACAO_SEM_RESULTADO = 'acao-sem-resultado';
    public const ESTADO_EDITAL_NAO_PUBLICADO = 'edital-nao-publicado';
    public const ESTADO_AGUARDANDO_PUBLICACAO = 'aguardando-publicacao';
    public const ESTADO_PENDENTE = 'pendente';
    public const ESTADO_COMPLETO = 'completo';
    public const ESTADO_ENVIADO = 'enviado';

    private const ESTADOS_DE_ENVIO = [self::ESTADO_COMPLETO, self::ESTADO_ENVIADO];

    private const STATUS_COM_RESULTADO = [Opportunity::STATUS_ENABLED, Opportunity::STATUS_ARCHIVED];

    private const SEM_IMPEDIMENTOS = ['pendencias' => [], 'bloqueios' => []];

    private const FONTE_ROTULO = 'rotulo';
    private const FONTE_CONTAGEM = 'contagem';
    private const FONTE_VALOR = 'valor';
    private const COLUNAS_DE_NOME = ['categoria', 'nome_categoria'];
    private const TAGS_DA_TABELA_DE_CATEGORIAS = ['dados_por_categoria', 'tabela_categorias'];

    private const ESPELHO_NUMERO_E_TITULO = '_espelho_numero_titulo';
    private const ESPELHO_DETALHAMENTO = '_espelho_detalhamento_objeto';
    private const ESPELHO_FORMA_DE_EXECUCAO = '_espelho_forma_execucao';
    private const LIMITE_DO_DETALHAMENTO = 600;

    private const FORMAS_DE_EXECUCAO = ['Execução cultural' => 'fe_tec', 'Bolsa cultural' => 'fe_bolsa', 'Outros' => 'fe_outros'];

    /** Por tipo de ação do PAR: 1 é a 1.1; 12 a 15, da 2.1 à 2.4. */
    private const FORMAS_DE_EXECUCAO_POR_ACAO = [
        1 => [
            'Execução cultural' => 'fe_tec',
            'Premiação cultural' => 'fe_premio',
            'Premiação Cultura Viva' => 'fe_premio',
            'Bolsa cultural' => 'fe_bolsa',
            'Bolsa Cultura Viva' => 'fe_bolsa',
            'Outros' => 'fe_outros',
        ],
        12 => ['TCC Pontos de Cultura' => 'fe_tcc_pontos'],
        13 => ['TCC Pontões de Cultura' => 'fe_tcc_pontoes'],
        14 => ['Premiação Cultura Viva' => 'fe_premio_cv', 'Premiação cultural' => 'fe_premio_cv'],
        15 => ['Bolsa Cultura Viva' => 'fe_bolsa_cv', 'Bolsa cultural' => 'fe_bolsa_cv'],
    ];

    private const CACHE_ESTRUTURA = 'aldirblanc:cultbr:formulario_resultado:tipo_acao:';
    private const CACHE_TIPO_ACAO = 'aldirblanc:cultbr:par_tipo_acao:oportunidade:';
    private const CACHE_PERMITE_RESULTADO = 'aldirblanc:cultbr:permite_resultado:edital:';

    /** Segundos até tentar de novo a leitura que falhou. */
    private const CACHE_FALHA_TTL = 60;

    /** @var array<int, array<int, mixed>> memoização por request: o save e o estado reusam o mesmo cálculo */
    private array $automaticasPorRaiz = [];

    /** @var array<int, array{0: ?array, 1: ?array}> estrutura e modelo de planilha relidos da origem para o envio */
    private array $leiturasDoEnvio = [];

    private ComissaoAvaliadora $comissao;

    public function __construct()
    {
        $this->comissao = new ComissaoAvaliadora();
    }

    /** Estrutura do formulário do edital, ou null quando ele não tem formulário de resultado no PAR. */
    public function formStructureForOpportunity(int $opportunityId): ?array
    {
        $idTipoAcao = $this->parTipoAcaoForOpportunity($opportunityId);

        return $idTipoAcao === null ? null : $this->formStructureForTipoAcao($idTipoAcao);
    }

    /** A mesma estrutura, relida da origem: o que vai ao CultBR não pode sair de uma versão guardada. */
    public function formStructureForEnvio(int $opportunityId): ?array
    {
        $idTipoAcao = $this->parTipoAcaoForOpportunity($opportunityId);

        if ($idTipoAcao === null) {
            return null;
        }

        $estrutura = $this->provider()->fetchFormularioResultado($idTipoAcao);
        $this->warmCache(self::CACHE_ESTRUTURA . $idTipoAcao, $estrutura, $this->formularioCacheTtl());

        return $estrutura;
    }

    /** Faz a próxima leitura da estrutura do edital ir à origem. */
    public function forgetFormStructure(int $opportunityId): void
    {
        $idTipoAcao = $this->parTipoAcaoForOpportunity($opportunityId);
        App::i()->cache->delete(self::CACHE_ESTRUTURA . $idTipoAcao);
    }

    /** Estrutura do formulário do tipo de ação, ou null quando não há formulário publicado (404). */
    public function formStructureForTipoAcao(int $idTipoAcao): ?array
    {
        return $this->cached(
            self::CACHE_ESTRUTURA . $idTipoAcao,
            fn() => $this->provider()->fetchFormularioResultado($idTipoAcao),
            $this->formularioCacheTtl(),
        );
    }

    /**
     * Tipo de ação PAR do edital, ou null quando a oportunidade não existe na origem ou vem sem o tipo.
     * Resolve em três camadas — cache, metadado persistido, HTTP — para não repetir nem a API nem o banco.
     */
    public function parTipoAcaoForOpportunity(int $opportunityId): ?int
    {
        $chave = self::CACHE_TIPO_ACAO . $opportunityId;
        $app = App::i();
        $ttl = $this->formularioCacheTtl();

        if ($ttl > 0 && $app->cache->contains($chave)) {
            return $app->cache->fetch($chave)['valor'];
        }

        $doMetadado = $this->tipoAcaoFromMeta($opportunityId);
        if ($doMetadado !== null) {
            $this->warmCache($chave, $doMetadado, $ttl);
            return $doMetadado;
        }

        $idTipoAcao = $this->provider()->fetchParTipoAcao(new OpportunityId($opportunityId));
        if ($idTipoAcao !== null) {
            $this->upsertMeta($opportunityId, Controller::OPPORTUNITY_META_CULT_BR_PAR_TIPO_ACAO_ID, (string) $idTipoAcao);
        }
        $this->warmCache($chave, $idTipoAcao, $ttl);

        return $idTipoAcao;
    }

    /** A ação do edital não recebe resultado no CultBR? Sem id no PAR ou sem leitura, não dá para afirmar. */
    public function isAcaoSemResultado(int $opportunityId): bool
    {
        $idParEdital = (new ResultadoService())->parEditalId($opportunityId);

        return $idParEdital !== null && $this->resultadoPermitido($idParEdital) === false;
    }

    private function resultadoPermitido(int $idParEdital): ?bool
    {
        $provider = Plugin::getInstance()->integrationProvider();

        if (!$provider instanceof FetchesResultadoPermitido) {
            return null;
        }

        $chave = self::CACHE_PERMITE_RESULTADO . $idParEdital;
        $ttl = $this->formularioCacheTtl();

        try {
            return $this->cached($chave, fn() => $provider->fetchResultadoPermitido(new ParEditalId($idParEdital)), $ttl);
        } catch (IntegrationError $e) {
            App::i()->log->warning("[CultBR] Não foi possível saber se o edital {$idParEdital} recebe resultado: " . $e->getMessage());
            $this->warmCache($chave, null, self::CACHE_FALHA_TTL);

            return null;
        }
    }

    /** O que impede o preenchimento da ação que não recebe resultado. */
    public static function motivoAcaoSemResultado(): string
    {
        return i::__('A ação deste edital não recebe resultado no CultBR.');
    }

    /** Rascunho e lixeira não enviam resultado; o edital arquivado continua enviando. */
    public static function isStatusComResultado(Opportunity $raiz): bool
    {
        return in_array((int) $raiz->status, self::STATUS_COM_RESULTADO, true);
    }

    public static function motivoEditalNaoPublicado(): string
    {
        return i::__('O resultado só é enviado ao CultBR com o edital publicado.');
    }

    private function tipoAcaoFromMeta(int $opportunityId): ?int
    {
        $bruto = App::i()->em->getConnection()->fetchOne(
            'SELECT value FROM opportunity_meta WHERE object_id = :id AND key = :key',
            ['id' => $opportunityId, 'key' => Controller::OPPORTUNITY_META_CULT_BR_PAR_TIPO_ACAO_ID],
        );
        $idTipoAcao = filter_var($bruto, FILTER_VALIDATE_INT);

        return $idTipoAcao === false || $idTipoAcao < 1 ? null : $idTipoAcao;
    }

    private function warmCache(string $chave, mixed $valor, int $ttl): void
    {
        if ($ttl > 0) {
            App::i()->cache->save($chave, ['valor' => $valor], $ttl);
        }
    }

    private function formularioCacheTtl(): int
    {
        return (int) (Plugin::getInstance()->config['integration']['formularioCacheTTL'] ?? 0);
    }

    /** O retrato que a tela do edital consome: estado do ciclo, estrutura e respostas salvas. */
    public function formStateForOpportunity(Opportunity $raiz): array
    {
        $estrutura = $this->formStructureForOpportunity((int) $raiz->id);
        $anexos = $estrutura === null ? null : new ResultadoAnexosService($raiz, $estrutura);
        $respostas = $this->comComissaoDaConfiguracao($raiz, $estrutura, $this->savedRespostas((int) $raiz->id, $estrutura) + $this->respostasSugeridas($raiz, $estrutura));
        $automaticas = $this->respostasAutomaticas($raiz, $estrutura);
        $planilha = (new ModeloPlanilhaService())->daOportunidade((int) $raiz->id);
        $impedimentos = $this->impedimentos($raiz, $estrutura, $planilha);
        $estado = $this->estado($raiz, $estrutura, $impedimentos === self::SEM_IMPEDIMENTOS);

        return [
            'estado' => $estado,
            'motivo' => match ($estado) {
                self::ESTADO_ACAO_SEM_RESULTADO => self::motivoAcaoSemResultado(),
                self::ESTADO_EDITAL_NAO_PUBLICADO => self::motivoEditalNaoPublicado(),
                default => null,
            },
            'estrutura' => $estrutura,
            // (object): vazio precisa serializar como {} — como [] o cliente trataria respostas como lista.
            'respostas' => (object) array_diff_key($respostas, $anexos?->documentos() ?? []),
            'anexos' => (object) ($anexos?->paraATela() ?? []),
            'respostasAutomaticas' => (object) $automaticas,
            'questoesSemFonte' => $this->questoesSemFonte($raiz, $estrutura, $automaticas),
            'dispensadas' => (new FormularioEstrutura($estrutura))->dispensadas(),
            'espelhos' => (object) $this->espelhos($raiz, $estrutura),
            ...$impedimentos,
            'planilha' => $planilha === null ? null : array_diff_key($planilha, ['colunas' => true]),
            'ultimoEnvio' => (new ResultadoService())->ultimoEnvio((int) $raiz->id),
            'envioHabilitado' => in_array($estado, self::ESTADOS_DE_ENVIO, true) && $impedimentos === self::SEM_IMPEDIMENTOS,
            'dataPublicacao' => $this->dataPublicacaoAutomatica($raiz),
            'versaoAlterada' => $this->isDeOutraVersao($this->savedFormData((int) $raiz->id), $estrutura),
            'revisao' => $this->revisao($raiz),
        ];
    }

    /**
     * Respostas calculadas do próprio edital — o formulário não repete o que o CultEditais sabe:
     * contagens reais de inscritas e contempladas.
     * @return array<int, mixed> por id_questao; questão sem dado calculável fica de fora (vira campo)
     */
    public function respostasAutomaticas(Opportunity $raiz, ?array $estrutura): array
    {
        if ($estrutura === null) {
            return [];
        }

        if (isset($this->automaticasPorRaiz[(int) $raiz->id])) {
            return $this->automaticasPorRaiz[(int) $raiz->id];
        }

        $automaticas = [];

        foreach ((new FormularioEstrutura($estrutura))->questoes() as $id => $questao) {
            $valor = $this->valorAutomatico($raiz, $questao);

            if ($valor !== null) {
                $automaticas[$id] = $valor;
            }
        }

        return $this->automaticasPorRaiz[(int) $raiz->id] = $automaticas;
    }

    /**
     * Questões de natureza automática cuja fonte falta (edital sem Configurações de categorias):
     * não viram campo — o preenchimento é configurar as categorias no edital, a fonte única.
     * @return list<int>
     */
    private function questoesSemFonte(Opportunity $raiz, ?array $estrutura, array $automaticas): array
    {
        if ($estrutura === null) {
            return [];
        }

        $semFonte = [];

        foreach ((new FormularioEstrutura($estrutura))->questoes() as $id => $questao) {
            if ($this->isTagAutomatica((string) ($questao['tag'] ?? '')) && !array_key_exists($id, $automaticas)) {
                $semFonte[] = $id;
            }
        }

        return $semFonte;
    }

    /**
     * Dado do edital no Mapas para as questões espelho. Só exibição: fica fora das respostas, das regras e do envio.
     * @return array<int, string> por id_questao
     */
    public function espelhos(Opportunity $raiz, ?array $estrutura): array
    {
        $espelhos = [];

        foreach ((new FormularioEstrutura($estrutura))->questoes() as $id => $questao) {
            $valor = $this->valorDoEspelho($raiz, $questao);

            if ($valor !== null) {
                $espelhos[$id] = $valor;
            }
        }

        return $espelhos;
    }

    private function valorDoEspelho(Opportunity $raiz, array $questao): ?string
    {
        $tag = (string) ($questao['tag'] ?? '');

        return match (true) {
            str_contains($tag, self::ESPELHO_NUMERO_E_TITULO) => $this->textoOuNulo($raiz->name),
            str_contains($tag, self::ESPELHO_DETALHAMENTO) => $this->detalhamentoDoObjeto($raiz),
            str_contains($tag, self::ESPELHO_FORMA_DE_EXECUCAO) => $this->formaDeExecucao($raiz, $questao),
            default => null,
        };
    }

    /** O mesmo recorte da sincronização do edital. */
    private function detalhamentoDoObjeto(Opportunity $raiz): ?string
    {
        $descricao = $this->textoOuNulo($raiz->longDescription) ?? $this->textoOuNulo($raiz->shortDescription);

        return $descricao === null ? null : mb_substr($descricao, 0, self::LIMITE_DO_DETALHAMENTO);
    }

    /** Rótulo da opção equivalente ao tipo de edital, só quando o formulário da ação a declara. */
    private function formaDeExecucao(Opportunity $raiz, array $questao): ?string
    {
        $equivalencias = self::FORMAS_DE_EXECUCAO_POR_ACAO[$this->parTipoAcaoForOpportunity((int) $raiz->id)] ?? self::FORMAS_DE_EXECUCAO;
        $opcao = $equivalencias[(string) $raiz->getMetadata('tipoDeEdital')] ?? null;

        return array_column(FormularioEstrutura::itens($questao), 'label', 'id')[$opcao] ?? null;
    }

    private function textoOuNulo(?string $texto): ?string
    {
        $texto = trim((string) $texto);

        return $texto === '' ? null : $texto;
    }

    private function isTagAutomatica(string $tag): bool
    {
        foreach (['total_inscritos', 'total_contemplados', 'total_vagas_contempladas'] as $prefixo) {
            if (str_starts_with($tag, $prefixo)) {
                return true;
            }
        }

        return false;
    }

    private function valorAutomatico(Opportunity $raiz, array $questao): mixed
    {
        $tag = (string) ($questao['tag'] ?? '');

        if (str_starts_with($tag, 'total_inscritos')) {
            return $this->totalInscritas($raiz);
        }

        if (str_starts_with($tag, 'total_contemplados') || str_starts_with($tag, 'total_vagas_contempladas')) {
            return $this->totalContempladas($raiz);
        }

        return null;
    }

    /**
     * Pré-preenchimentos editáveis: valores calculáveis que o gestor pode ajustar — o valor total
     * repassado e a tabela de categorias. Resposta salva sempre vence a sugestão.
     * @return array<int, mixed> por id_questao
     */
    public function respostasSugeridas(Opportunity $raiz, ?array $estrutura): array
    {
        if ($estrutura === null) {
            return [];
        }

        $sugeridas = [];

        foreach ((new FormularioEstrutura($estrutura))->questoes() as $id => $questao) {
            $valor = $this->valorSugerido($raiz, $questao);

            if ($valor !== null) {
                $sugeridas[$id] = $valor;
            }
        }

        return $sugeridas;
    }

    private function valorSugerido(Opportunity $raiz, array $questao): mixed
    {
        $tag = (string) ($questao['tag'] ?? '');

        return match (true) {
            str_starts_with($tag, 'valor_total_repassado') => $this->valorTotalRepassado($raiz),
            $this->isTabelaDeCategorias($tag) => $this->linhasPorCategoria($raiz, $questao),
            FormularioTabela::daQuestao($questao)->linhasFixas !== [] => $this->linhasDoFormulario($questao),
            default => null,
        };
    }

    /** As linhas que o formulário publica, com as células fixadas preenchidas e as demais em branco. */
    private function linhasDoFormulario(array $questao): array
    {
        $tabela = FormularioTabela::daQuestao($questao);
        $emBranco = array_fill_keys(array_column($tabela->colunas, 'id'), null);

        return array_map(fn(array $fixadas) => array_replace($emBranco, $fixadas), $tabela->linhasFixas);
    }

    private function isTabelaDeCategorias(string $tag): bool
    {
        foreach (self::TAGS_DA_TABELA_DE_CATEGORIAS as $prefixo) {
            if (str_starts_with($tag, $prefixo)) {
                return true;
            }
        }

        return false;
    }

    private function totalInscritas(Opportunity $raiz): int
    {
        return (int) App::i()->repo('Registration')->count([
            'opportunity' => $raiz,
            'status' => [
                Registration::STATUS_SENT,
                Registration::STATUS_INVALID,
                Registration::STATUS_NOTAPPROVED,
                Registration::STATUS_WAITLIST,
                Registration::STATUS_APPROVED,
            ],
        ]);
    }

    private function totalContempladas(Opportunity $raiz): int
    {
        $faseFinal = $raiz->lastPhase;

        if (!$faseFinal || !$faseFinal->isLastPhase) {
            return 0;
        }

        return (int) App::i()->repo('Registration')->count([
            'opportunity' => $faseFinal,
            'status' => Registration::STATUS_APPROVED,
        ]);
    }

    private function faixas(Opportunity $raiz): FaixasDoEdital
    {
        return new FaixasDoEdital($raiz->registrationRanges);
    }

    /** Contemplado é desfecho, não vaga. @return array<string, int> contagem real por rótulo da faixa */
    private function contempladasPorFaixa(Opportunity $raiz): array
    {
        $faseFinal = $raiz->lastPhase;
        $temFaseFinal = $faseFinal && $faseFinal->isLastPhase;
        $contempladas = [];

        // Um count por faixa (são poucas): hidratar as selecionadas pesaria em edital grande.
        foreach ($this->faixas($raiz)->rotulos() as $rotulo) {
            $contempladas[$rotulo] = $temFaseFinal ? (int) App::i()->repo('Registration')->count([
                'opportunity' => $faseFinal,
                'status' => Registration::STATUS_APPROVED,
                'range' => $rotulo,
            ]) : 0;
        }

        return $contempladas;
    }

    private function valorTotalRepassado(Opportunity $raiz): ?float
    {
        $contempladas = $this->contempladasPorFaixa($raiz);

        return $contempladas === [] ? null : $this->faixas($raiz)->totalRepassado($contempladas);
    }

    /** Uma linha por faixa, nas colunas da questão; null sem faixas ou com coluna que o edital não responde. */
    private function linhasPorCategoria(Opportunity $raiz, array $questao): ?array
    {
        $fontes = $this->fontesDasColunas(FormularioTabela::daQuestao($questao)->colunas);
        $contempladas = $this->contempladasPorFaixa($raiz);

        if ($fontes === null || $contempladas === []) {
            return null;
        }

        $faixas = $this->faixas($raiz);
        $linhas = [];

        foreach ($contempladas as $rotulo => $quantidade) {
            $valores = [
                self::FONTE_ROTULO => (string) $rotulo,
                self::FONTE_CONTAGEM => $quantidade,
                self::FONTE_VALOR => $faixas->valorPorContemplado((string) $rotulo),
            ];
            $linhas[] = array_map(fn(string $fonte) => $valores[$fonte], $fontes);
        }

        return $linhas;
    }

    /**
     * De onde sai cada coluna, pelo tipo; null quando falta fonte para uma obrigatória ou duas disputam a mesma.
     * @return array<string, string>|null fonte por id da coluna
     */
    private function fontesDasColunas(array $colunas): ?array
    {
        $fontes = [];

        foreach ($colunas as $coluna) {
            $fonte = $this->fonteDaColuna($coluna);

            if ($fonte === null && !$coluna['obrigatoria']) {
                continue;
            }

            if ($fonte === null || in_array($fonte, $fontes, true)) {
                return null;
            }

            $fontes[$coluna['id']] = $fonte;
        }

        return $fontes === [] ? null : $fontes;
    }

    private function fonteDaColuna(array $coluna): ?string
    {
        return match (true) {
            $coluna['formula'] !== null => null,
            $coluna['tipo'] === 'text' && in_array($coluna['id'], self::COLUNAS_DE_NOME, true) => self::FONTE_ROTULO,
            $coluna['tipo'] === 'number' => self::FONTE_CONTAGEM,
            $coluna['tipo'] === 'currency' => self::FONTE_VALOR,
            $coluna['tipo'] === 'text' && $coluna['somenteLeitura'] => self::FONTE_ROTULO,
            default => null,
        };
    }

    /** A data que o envio usará (a questão do formulário é somente leitura); null antes de publicar. */
    private function dataPublicacaoAutomatica(Opportunity $raiz): ?string
    {
        $faseFinal = $raiz->lastPhase;

        return $faseFinal?->publishTimestamp?->format(\DateTime::ATOM);
    }

    private function estado(Opportunity $raiz, ?array $estrutura, bool $isCompleto): string
    {
        if ($estrutura === null) {
            return self::ESTADO_SEM_FORMULARIO;
        }

        if ($this->isAcaoSemResultado((int) $raiz->id)) {
            return self::ESTADO_ACAO_SEM_RESULTADO;
        }

        if (!self::isStatusComResultado($raiz)) {
            return self::ESTADO_EDITAL_NAO_PUBLICADO;
        }

        if (!$this->isFaseFinalPublicada($raiz)) {
            return self::ESTADO_AGUARDANDO_PUBLICACAO;
        }

        if ((new ResultadoService())->isPublicadoNoCultBr((int) $raiz->id)) {
            return self::ESTADO_ENVIADO;
        }

        return $isCompleto ? self::ESTADO_COMPLETO : self::ESTADO_PENDENTE;
    }

    /**
     * O que impede o envio, com a estrutura e o modelo de planilha relidos da origem.
     * @return array{pendencias: list<array>, bloqueios: list<array>}
     */
    public function impedimentosDoEnvio(Opportunity $raiz): array
    {
        return $this->impedimentos($raiz, ...$this->leituraDoEnvio($raiz));
    }

    /** Uma leitura da origem por instância: a recusa e a liberação do mesmo pedido olham o mesmo dado. */
    private function leituraDoEnvio(Opportunity $raiz): array
    {
        $raizId = (int) $raiz->id;

        if (!isset($this->leiturasDoEnvio[$raizId])) {
            $estrutura = $this->formStructureForEnvio($raizId);
            $planilha = $estrutura === null ? null : (new ModeloPlanilhaService())->daOportunidade($raizId, isEnvio: true);
            $this->leiturasDoEnvio[$raizId] = [$estrutura, $planilha];
        }

        return $this->leiturasDoEnvio[$raizId];
    }

    private function impedimentos(Opportunity $raiz, ?array $estrutura, ?array $planilha): array
    {
        if ($estrutura === null) {
            return self::SEM_IMPEDIMENTOS;
        }

        $automaticas = $this->respostasAutomaticas($raiz, $estrutura);
        $respostas = $this->respostasVigentes($raiz, $estrutura);
        $validator = new FormularioRespostasValidator($estrutura);
        $documentos = $validator->documentosRequeridos($respostas);
        $anexados = array_intersect_key($respostas, $validator->documentosVisiveis($respostas));

        // A sem fonte nem aparece na tela: não pode travar o envio invisivelmente.
        $foraDoGestor = $automaticas + array_flip($this->questoesSemFonte($raiz, $estrutura, $automaticas));
        $pendencias = array_diff_key($validator->pendencias($respostas), $foraDoGestor);

        // O CultBR não recebe planilha e documentos no mesmo envio: pedir o documento não resolveria.
        if (($planilha['possui'] ?? null) === true) {
            $pendencias = array_diff_key($pendencias, array_flip($documentos));
        }

        return [
            'pendencias' => $this->comNomes($pendencias, $estrutura),
            'bloqueios' => [
                ...$this->bloqueioDaPlanilha($planilha, $documentos, $anexados),
                ...$this->comNomes(array_diff_key($validator->bloqueios($respostas), $foraDoGestor), $estrutura),
            ],
        ];
    }

    /** @return list<array{id_questao: null, nome: string, motivo: string}> */
    private function bloqueioDaPlanilha(?array $planilha, array $documentosRequeridos, array $anexados): array
    {
        $motivo = match (true) {
            $planilha === null, $planilha['possui'] === false => null,
            $planilha['possui'] === null => $planilha['motivo'],
            self::isDependenteDoCultBr($planilha, $documentosRequeridos) => self::motivoPlanilhaComDocumentos(),
            $anexados !== [] => self::motivoPlanilhaComAnexos(),
            default => null,
        };

        return $motivo === null ? [] : [['id_questao' => null, 'nome' => '', 'motivo' => $motivo]];
    }

    /** O edital tem modelo de planilha e documento requerido, e o CultBR não recebe os dois no mesmo envio. */
    public static function isDependenteDoCultBr(?array $planilha, array $documentosRequeridos): bool
    {
        return ($planilha['possui'] ?? null) === true && $documentosRequeridos !== [];
    }

    public static function motivoRespostasDesatualizadas(): string
    {
        return i::__('As respostas mudaram em outra guia ou por outra pessoa, e a tela foi atualizada. Confira e envie de novo.');
    }

    public static function motivoPlanilhaComAnexos(): string
    {
        return i::__('O CultBR ainda não recebe a planilha de contemplados junto com documentos. Retire os arquivos anexados para enviar.');
    }

    /** Com planilha, o documento não recebe arquivo, obrigatório ou não. */
    public static function motivoDocumentoComPlanilha(): string
    {
        return i::__('Este edital envia a planilha de contemplados, e o CultBR ainda não recebe documentos junto com ela.');
    }

    public static function motivoPlanilhaComDocumentos(): string
    {
        return i::__('Esta ação exige planilha e documentos, e o CultBR ainda não recebe os dois juntos.');
    }

    /** @return list<array{id_questao: int, nome: string, motivo: string}> */
    private function comNomes(array $motivos, array $estrutura): array
    {
        $questoes = (new FormularioEstrutura($estrutura))->questoes();

        return array_map(
            fn(int $id, string $motivo) => ['id_questao' => $id, 'nome' => $questoes[$id]['nome'] ?? '', 'motivo' => $motivo],
            array_keys($motivos),
            $motivos,
        );
    }

    /** Nada impede o envio? Independe de já haver envio — vale para retificações. */
    public function isEnvioLiberado(Opportunity $raiz): bool
    {
        [$estrutura, $planilha] = $this->leituraDoEnvio($raiz);

        return $estrutura !== null && $this->impedimentos($raiz, $estrutura, $planilha) === self::SEM_IMPEDIMENTOS;
    }

    /** Falta alguma resposta? Não olha a planilha, que o envio confere por conta própria. */
    public function isFormularioCompleto(Opportunity $raiz): bool
    {
        $estrutura = $this->formStructureForEnvio((int) $raiz->id);

        return $estrutura !== null && $this->impedimentos($raiz, $estrutura, null) === self::SEM_IMPEDIMENTOS;
    }

    /**
     * O que o formulário leva no envio: automáticas, salvas e sugeridas, só as visíveis e válidas, e os documentos.
     * @return array{respostas: ?list<array{id_par_questao: int, resposta: array{resposta: mixed}}>, arquivos: list<array>} respostas nulas sem formulário
     */
    public function conteudoParaEnvio(Opportunity $raiz): array
    {
        $estrutura = $this->formStructureForEnvio((int) $raiz->id);

        if ($estrutura === null) {
            return ['respostas' => null, 'arquivos' => []];
        }

        $leitura = new FormularioEstrutura($estrutura);
        $validator = new FormularioRespostasValidator($estrutura);
        $automaticas = array_filter(
            $this->respostasAutomaticas($raiz, $estrutura),
            fn(int $id) => empty($leitura->questoes()[$id]['somente_leitura']),
            ARRAY_FILTER_USE_KEY,
        );
        $valores = $this->respostasVigentes($raiz, $estrutura);
        $anexados = array_intersect_key($valores, $validator->documentosVisiveis($valores));

        $enviaveis = $automaticas + $validator->enviaveis($valores) + array_map($this->nomesDosArquivos(...), $anexados);
        $regras = new FormularioRegras($leitura);
        $respostas = [];
        $arquivos = [];

        foreach (array_intersect_key($leitura->questoes(), $enviaveis) as $id => $questao) {
            // No envio a questão é endereçada pelo id_questao_etapa, não pelo id_questao.
            $idEnvio = (int) ($questao['id_questao_etapa'] ?? 0);

            if ($idEnvio !== 0 && $regras->isVisivel($questao, $valores)) {
                $respostas[] = ['id_par_questao' => $idEnvio, 'resposta' => ['resposta' => $this->valorParaEnvio($questao, $enviaveis[$id])]];
                $arquivos = [...$arquivos, ...array_map(
                    fn(OpportunityFile $arquivo) => ResultadoAnexosService::paraOEnvio($arquivo, $questao),
                    array_values($anexados[$id] ?? []),
                )];
            }
        }

        return ['respostas' => $respostas, 'arquivos' => $arquivos];
    }

    /** A questão de documento é respondida pelo nome do arquivo, ou pela lista deles. */
    private function nomesDosArquivos(array $arquivos): string|array
    {
        $nomes = array_map(fn(OpportunityFile $arquivo) => $arquivo->name, array_values($arquivos));

        return count($nomes) === 1 ? $nomes[0] : $nomes;
    }

    /** Ajusta o valor ao que o CultBR aceita por tipo de questão; os demais tipos viajam como estão. */
    private function valorParaEnvio(array $questao, mixed $valor): mixed
    {
        return match ($questao['tipo_questao'] ?? '') {
            'número', 'moeda' => $this->comoNumero($valor),
            'radio' => $this->comoRotulo($questao, $valor),
            'checkbox', 'múltipla escolha' => array_map(fn(mixed $escolha) => $this->comoRotulo($questao, $escolha), $valor),
            'tabela', 'Tabela Dinâmica' => $this->comoLinhas($questao, $valor),
            default => $valor,
        };
    }

    /** Inteiro sem casa decimal: 15000 e 15000.0 são o mesmo conteúdo. */
    private function comoNumero(mixed $valor): int|float
    {
        $numero = $valor + 0;

        return floor($numero) == $numero ? (int) $numero : $numero;
    }

    /** A opção viaja pelo texto, e a complementada como "Rótulo: texto". */
    private function comoRotulo(array $questao, mixed $escolha): string
    {
        $id = is_array($escolha) ? $escolha['id'] : $escolha;
        $rotulos = array_column(FormularioEstrutura::itens($questao), 'label', 'id');

        return is_array($escolha) ? "{$rotulos[$id]}: {$escolha['complemento']}" : $rotulos[$id];
    }

    /** A coluna calculada fica fora do corpo: o CultBR aceita a linha sem ela. */
    private function comoLinhas(array $questao, array $linhas): array
    {
        $tabela = FormularioTabela::daQuestao($questao);
        $colunas = $tabela->colunas;
        $tipos = array_column($colunas, 'tipo', 'id');
        $calculadas = array_column(array_filter($colunas, fn(array $coluna) => $coluna['formula'] !== null), 'id');

        return array_map(function (array $linha, int $indice) use ($tipos, $calculadas, $tabela) {
            $linha = array_diff_key(array_replace($linha, $tabela->linhasFixas[$indice] ?? []), array_flip($calculadas));

            return array_combine(
                array_keys($linha),
                array_map(
                    fn(string $coluna, mixed $celula) => $this->isCelulaNumerica($tipos[$coluna] ?? '', $celula) ? $this->comoNumero($celula) : $celula,
                    array_keys($linha),
                    $linha,
                ),
            );
        }, array_values($linhas), array_keys(array_values($linhas)));
    }

    private function isCelulaNumerica(string $tipo, mixed $celula): bool
    {
        return in_array($tipo, ['number', 'currency'], true) && is_numeric($celula);
    }

    /** O travamento do card tem espelho aqui: sem a publicação final, nada se edita nem se salva. */
    public function isFaseFinalPublicada(Opportunity $raiz): bool
    {
        $faseFinal = $raiz->lastPhase;

        return (bool) ($faseFinal && $faseFinal->isLastPhase && $faseFinal->publishedRegistrations);
    }

    /** @return array<int, mixed> automáticas, salvas e sugeridas, por id_questao; a de documento são os arquivos dela */
    public function respostasVigentes(Opportunity $raiz, array $estrutura): array
    {
        $anexos = new ResultadoAnexosService($raiz, $estrutura);

        return $this->respostasAutomaticas($raiz, $estrutura)
            + $anexos->porQuestao()
            + $this->comComissaoDaConfiguracao($raiz, $estrutura, array_diff_key($this->savedRespostas((int) $raiz->id, $estrutura), $anexos->documentos())
            + $this->respostasSugeridas($raiz, $estrutura));
    }

    /** A tabela da comissão é sempre a configuração do edital; da resposta fica só o vínculo. */
    private function comComissaoDaConfiguracao(Opportunity $raiz, ?array $estrutura, array $respostas, bool $isSoAsRecebidas = false): array
    {
        foreach ((new FormularioEstrutura($estrutura))->questoes() as $id => $questao) {
            if (ComissaoAvaliadora::isComissao($questao) && (!$isSoAsRecebidas || array_key_exists($id, $respostas))) {
                $respostas[$id] = $this->comissao->linhas($raiz, $questao, $respostas[$id] ?? null);
            }
        }

        return $respostas;
    }

    /**
     * Respostas salvas na versão vigente do formulário; as de outra versão não valem.
     * @return array<int, mixed> por id_questao
     */
    public function savedRespostas(int $raizId, ?array $estrutura): array
    {
        $dados = $this->savedFormData($raizId);

        return $this->isDeOutraVersao($dados, $estrutura) ? [] : $this->respostasGravadas($dados);
    }

    /** A marca das respostas gravadas, que o pedido de envio traz para provar que a tela as mostrava. */
    public function revisao(Opportunity $raiz): string
    {
        $respostas = $this->respostasGravadas($this->savedFormData((int) $raiz->id));
        ksort($respostas);

        return md5(json_encode($respostas, JSON_UNESCAPED_UNICODE));
    }

    private function isDeOutraVersao(array $dados, ?array $estrutura): bool
    {
        if ($estrutura === null || $this->respostasGravadas($dados) === []) {
            return false;
        }

        $versaoGravada = isset($dados['id_formulario_versao']) ? (int) $dados['id_formulario_versao'] : null;

        return $versaoGravada !== (new FormularioEstrutura($estrutura))->versao();
    }

    private function respostasGravadas(array $dados): array
    {
        $respostas = $dados['respostas'] ?? [];

        return is_array($respostas) ? $respostas : [];
    }

    /**
     * Merge das respostas válidas sobre as salvas na versão vigente (null limpa a resposta). A recusada
     * não apaga a que estava salva, e o que não cabe ao gestor responder é descartado.
     * @return array<int, string> erros das recusadas, por id_questao
     */
    public function saveRespostas(Opportunity $raiz, array $respostas, array $estrutura): array
    {
        $validator = new FormularioRespostasValidator($estrutura);
        $doGestor = $this->comComissaoDaConfiguracao($raiz, $estrutura, $this->semCalculadas($raiz, $validator->editaveis($respostas), $estrutura), isSoAsRecebidas: true);
        $erros = $validator->validate($doGestor);
        $validas = array_diff_key($doGestor, $erros);

        if ($validas !== []) {
            $antes = $this->savedRespostas((int) $raiz->id, $estrutura);
            $this->gravaRespostas($raiz, $validas, $estrutura);
            (new ResultadoService())->marcaRecusasAlteradas((int) $raiz->id, $this->alteradas($antes, $validas));
        }

        return $erros;
    }

    /** @return list<int> as questões cuja resposta gravada mudou */
    private function alteradas(array $antes, array $recebidas): array
    {
        $alteradas = array_filter(
            array_keys($recebidas),
            fn(int|string $id) => json_encode($antes[$id] ?? null) !== json_encode($recebidas[$id]),
        );

        return array_values(array_map('intval', $alteradas));
    }

    /**
     * Merge sobre as salvas na versão vigente (null limpa, e na questão sugerida fica gravado como apagada);
     * na troca de versão, saem também os documentos.
     */
    public function gravaRespostas(Opportunity $raiz, array $respostas, array $estrutura): void
    {
        $raizId = (int) $raiz->id;
        $isTrocaDeVersao = $this->isDeOutraVersao($this->savedFormData($raizId), $estrutura);
        $salvas = array_replace($this->savedRespostas($raizId, $estrutura), $respostas);
        $sugeridas = $this->respostasSugeridas($raiz, $estrutura);

        $this->upsertMeta($raizId, Controller::OPPORTUNITY_META_CULT_BR_RESULTADO_FORM, json_encode([
            'id_formulario' => $estrutura['id_formulario'] ?? null,
            'id_formulario_versao' => $estrutura['id_formulario_versao'] ?? null,
            'versao' => $estrutura['versao'] ?? null,
            'respostas' => array_filter($salvas, fn($valor, $id) => $valor !== null || isset($sugeridas[$id]), ARRAY_FILTER_USE_BOTH),
        ], JSON_UNESCAPED_UNICODE));

        if ($isTrocaDeVersao) {
            (new ResultadoAnexosService($raiz, $estrutura))->retirarSemQuestao();
        }
    }

    /** Fora também as sem fonte: o cálculo do edital é a única origem delas. */
    private function semCalculadas(Opportunity $raiz, array $respostas, array $estrutura): array
    {
        $automaticas = $this->respostasAutomaticas($raiz, $estrutura);

        return array_diff_key($respostas, $automaticas, array_flip($this->questoesSemFonte($raiz, $estrutura, $automaticas)));
    }

    private function savedFormData(int $raizId): array
    {
        $bruto = App::i()->em->getConnection()->fetchOne(
            'SELECT value FROM opportunity_meta WHERE object_id = :id AND key = :key',
            ['id' => $raizId, 'key' => Controller::OPPORTUNITY_META_CULT_BR_RESULTADO_FORM],
        );

        $dados = is_string($bruto) && $bruto !== '' ? json_decode($bruto, true) : null;

        return is_array($dados) ? $dados : [];
    }

    private function upsertMeta(int $raizId, string $key, string $value): void
    {
        $conn = App::i()->em->getConnection();

        $updated = $conn->executeStatement(
            'UPDATE opportunity_meta SET value = :value WHERE object_id = :id AND key = :key',
            ['value' => $value, 'id' => $raizId, 'key' => $key],
        );
        if ($updated === 0) {
            $conn->executeStatement(
                'INSERT INTO opportunity_meta (object_id, key, value) VALUES (:id, :key, :value)',
                ['id' => $raizId, 'key' => $key, 'value' => $value],
            );
        }
    }

    private function provider(): FetchesFormularioResultado
    {
        $provider = Plugin::getInstance()->integrationProvider();

        if (!$provider instanceof FetchesFormularioResultado) {
            throw IntegrationError::configuration('client.provider', 'o provedor configurado não serve o formulário de resultado');
        }

        return $provider;
    }

    /** O null (sem formulário / não sincronizada) também é cacheado — por isso o embrulho em array. */
    private function cached(string $chave, callable $busca, int $ttl): mixed
    {
        if ($ttl <= 0) {
            return $busca();
        }

        $app = App::i();

        if ($app->cache->contains($chave)) {
            return $app->cache->fetch($chave)['valor'];
        }

        $valor = $busca();
        $app->cache->save($chave, ['valor' => $valor], $ttl);

        return $valor;
    }
}
