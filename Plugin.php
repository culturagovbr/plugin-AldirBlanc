<?php

namespace AldirBlanc;

use MapasCulturais\App;
use MapasCulturais\Traits\RegisterFunctions;
use MapasCulturais\i;
use AldirBlanc\Traits\DoctrineEventListenerTrait;
use AldirBlanc\Enum\Mode;
use AldirBlanc\Exceptions\IntegrationError;
use AldirBlanc\Integration\IntegrationProvider;
use AldirBlanc\Integration\ProviderResolver;
use AldirBlanc\Jobs\OportunidadeCultJob;
use AldirBlanc\Jobs\OpportunityBatchSyncJob;
use AldirBlanc\Jobs\OpportunityForceResyncJob;
use AldirBlanc\Jobs\ResultadoCultJob;
use AldirBlanc\Services\ResultadoAnexosService;
use MapasCulturais\Definitions\FileGroup;

class Plugin extends \MapasCulturais\Plugin
{
    use RegisterFunctions;
    use DoctrineEventListenerTrait;

    protected static $instance;

    private ?ProviderResolver $providerResolver = null;

    function __construct($config = [])
    {
        $config += [
            'client' => [
                'provider' => env('PNAB_CULTBR_PROVIDER', null),

                // Sem declaração, modo real: fixture silenciosa em produção é pior que falhar.
                'mode' => env('PNAB_CULTBR_MODE', 'live'),

                // Endpoint é fato sobre a API: só host e token mudam por instalação.
                'providers' => [
                    'gestao' => [
                        'host' => env('PNAB_CULTBR_HOST', null),
                        'token' => env('PNAB_CULTBR_TOKEN', null),
                        'entesEndpoint' => 'par/sefic/pessoa/{document}',
                        'parAcoesEndpoint' => 'par/sefic/acoes',
                        'oportunidadeEndpoint' => 'integracao/oportunidades/{id}',
                    ],
                    'conecta' => [
                        'host' => env('PNAB_CULTBR_HOST', null),
                        'token' => env('PNAB_CULTBR_TOKEN', null),
                        'entesEndpoint' => 'auth/pessoa/{document}/entes',
                        'parAcoesEndpoint' => 'par/acoes',
                        'oportunidadeEndpoint' => 'oportunidades/{id}',
                        'criarOportunidadeEndpoint' => 'oportunidades',
                        'listarOportunidadesEndpoint' => 'oportunidades',
                        'criarResultadoEndpoint' => 'editais/{id_edital}/resultado',
                        'resultadoPublicadoEndpoint' => 'editais/{id_edital}/resultado/publicado',
                        'modeloPlanilhaEndpoint' => 'editais/{id_edital}/resultado/modelo-planilha',
                        'formularioEstruturaEndpoint' => 'par/formularios/estrutura',
                        'validarTokenEndpoint' => 'validar-token',
                        'parCadastroAnalisesEndpoint' => 'par/cadastro/{document}/analises',
                        'parCadastroEndpoint' => 'par/cadastro/{id}',
                    ],
                ],
            ], 
            // Token de integração para consumo do CultBR
            'integration' => [
                'appName' => env('ALDIRBLANC_APPLICATION_NAME', null),
                'subsiteId' => env('ALDIRBLANC_SUBSITE_ID', null),
                // Zero desabilita o cache, e é intencional: não trocar por um TTL sem decisão.
                'cacheTTL' => env('ALDIRBLANC_INTEGRATION_CACHE_TTL', 0),
                // Estrutura e tipo de ação do formulário mudam raramente; cache próprio, ligado por padrão.
                'formularioCacheTTL' => env('ALDIRBLANC_FORMULARIO_CACHE_TTL', 900),
                'delayJob' => env('ALDIRBLANC_INTEGRATION_DELAY_JOB', '+10 seconds'),
                'retryDelayJob' => env('ALDIRBLANC_INTEGRATION_RETRY_DELAY_JOB', '+15 seconds'),
                'contempladasConferidasNoPedido' => env('ALDIRBLANC_CONTEMPLADAS_CONFERIDAS_NO_PEDIDO', 2000),
            ]
        ];

        parent::__construct($config);
        self::$instance = $this;
    }

    /**
     * Retorna a instância do plugin
     * 
     * @return Plugin|null
     */
    public static function getInstance(): ?Plugin
    {
        return self::$instance;
    }

    /**
     * Resolvido sob demanda: em _init() o Plugin ainda não é acessível por getInstance().
     * Cada execução relê a configuração, então trocar o provedor com a fila cheia divide o lote.
     */
    public function integrationProvider(): IntegrationProvider
    {
        $this->providerResolver ??= new ProviderResolver($this->config['client']['provider'] ?? null);

        return $this->providerResolver->resolve();
    }

    /** O modo vale para a integração inteira: ou os dois provedores simulam, ou nenhum simula. */
    public static function modoDaIntegracao(): Mode
    {
        $config = self::getInstance()?->config['client']['mode'] ?? '';
        $declarado = is_string($config) ? trim($config) : '';

        $modo = Mode::tryFrom($declarado);

        if ($modo !== null) {
            return $modo;
        }

        $erro = IntegrationError::configuration('PNAB_CULTBR_MODE', 'valores aceitos: ' . implode(', ', Mode::valores()));
        App::i()->log->critical('[CultBR] ' . $erro->getMessage());

        throw $erro;
    }

    public function resetIntegrationProvider(): void
    {
        $this->providerResolver = null;
    }

    public function _init()
    {
        // Inicializa os mapeamentos do Doctrine para a entidade FederativeEntity
        $this->initDoctrineMappings();

        $app = App::i();

        // Registra shortcut customizado para API de integração
        $app->config['routes']['shortcuts']['aldirblanc/opportunities'] = [
            'aldirblanc',
            'integrationOpportunities'
        ];

        $app->config['routes']['shortcuts']['aldirblanc/federative-entity'] = [
            'aldirblanc',
            'integrationFederativeEntityOpportunities'
        ];

        $app->config['routes']['shortcuts']['beneficiarios-do-resultado'] = [
            'opportunity',
            'resultadoBeneficiarios'
        ];

        // Tela da grade de beneficiários: action nova no controller de oportunidade, view no tema.
        $app->hook('GET(opportunity.resultadoBeneficiarios)', function () use ($app) {
            $this->requireAuthentication();

            $opportunity = $this->requestedEntity;
            if (!$opportunity) {
                $app->pass();
            }

            $opportunity->checkPermission('@control');

            $this->render('resultado-beneficiarios', ['entity' => $opportunity]);
        });

        // A consulta pública do edital traz o nome até do arquivo privado.
        $app->hook('ApiQuery(<<*>>Opportunity).findResult', function (array &$editais) {
            foreach ($editais as &$edital) {
                unset($edital['files'][ResultadoAnexosService::GRUPO], $edital['@files:' . ResultadoAnexosService::GRUPO]);
            }
        });

        // private só filtra a leitura: sem isto, quem edita o edital gravaria por fora o que só o plugin escreve
        $retiraChavesDoPlugin = function (&$data) {
            $data = array_diff_key((array) $data, array_flip(Controller::OPPORTUNITY_META_CULT_BR_GRAVADAS_PELO_PLUGIN));
        };
        $app->hook('POST(opportunity.index):data', $retiraChavesDoPlugin);
        $app->hook('PATCH(opportunity.single):data', $retiraChavesDoPlugin);
        $app->hook('PUT(opportunity.single):data', $retiraChavesDoPlugin);

        // a linha da inscrição vale como digitada pelo gestor na grade
        $retiraLinhaDaInscricao = function (&$data) {
            $data = array_diff_key((array) $data, [Controller::REGISTRATION_META_CULT_BR_RESULTADO_PLANILHA_LINHA => true]);
        };
        $app->hook('POST(registration.index):data', $retiraLinhaDaInscricao);
        $app->hook('PATCH(registration.single):data', $retiraLinhaDaInscricao);
        $app->hook('PUT(registration.single):data', $retiraLinhaDaInscricao);

        // Valida campos obrigatórios antes de executar generateopportunity, evitando que
        // ausência de name cause violação NOT NULL no banco (fechando o EntityManager) e que
        // ownerEntity inexistente cause null dereference no core.
        $app->hook('ALL(opportunity.generateopportunity):before', function () use ($app) {
            $name = $this->postData['name'] ?? null;
            if (!is_string($name) || trim($name) === '') {
                $this->errorJson(['name' => 'O campo name é obrigatório'], 400);
            }

            if (isset($this->postData['objectType']) && isset($this->postData['ownerEntity'])) {
                $ownerEntity = $app->repo($this->postData['objectType'])->find($this->postData['ownerEntity']);
                if (is_null($ownerEntity)) {
                    throw new \InvalidArgumentException(
                        "Entidade do tipo {$this->postData['objectType']} com id {$this->postData['ownerEntity']} não encontrada"
                    );
                }
            }
        });
    }

    function register()
    {
        $app = App::i();
        
        // Registra o controller
        $app->registerController('aldirblanc', Controller::class);

        // Registra metadado federativeEntityId para entidades principais
        // Usa registerMetadata com namespace completo, seguindo o padrão do SpamDetector
        $entities = [
            'MapasCulturais\Entities\Opportunity',
            'MapasCulturais\Entities\Project',
            'MapasCulturais\Entities\Event',
            'MapasCulturais\Entities\Space',
            'MapasCulturais\Entities\Agent'
        ];

        foreach ($entities as $entityClass) {
            $this->registerMetadata($entityClass, 'federativeEntityId', [
                'label' => i::__('ID do Ente Federado'),
                'type' => 'integer',
                'private' => false
            ]);
        }

        // Registra metadado last_synced_at apenas para Agent
        $this->registerMetadata('MapasCulturais\Entities\Agent', 'gestorCultBrLastSyncedAt', [
            'label' => i::__('Data da última sincronização com API Gestor CultBR'),
            'type' => 'DateTime',
            'private' => true
        ]);

        // Registra metadado de data de publicação do edital para Opportunity (usado na integração com Oportunidade Cult)
        $this->registerMetadata('MapasCulturais\Entities\Opportunity', 'publishedTimestamp', [
            'label' => i::__('Data de publicação do edital'),
            'type' => 'DateTime',
            'private' => true,
        ]);

        // PAR: instrumento (exercício -> meta -> ação -> atividade) para vincular oportunidade ao cadastro do ente
        $this->registerMetadata('MapasCulturais\Entities\Opportunity', 'parExercicioId', [
            'label' => i::__('PAR - Exercício (ano)'),
            'type' => 'string',
            'private' => false,
        ]);
        $this->registerMetadata('MapasCulturais\Entities\Opportunity', 'parMetaId', [
            'label' => i::__('PAR - Meta'),
            'type' => 'string',
            'private' => false,
        ]);
        $this->registerMetadata('MapasCulturais\Entities\Opportunity', 'parAcaoId', [
            'label' => i::__('PAR - Ação'),
            'type' => 'string',
            'private' => false,
        ]);
        $this->registerMetadata('MapasCulturais\Entities\Opportunity', 'parAtividadeId', [
            'label' => i::__('PAR - Atividade'),
            'type' => 'string',
            'private' => false,
        ]);

        $this->registerMetadata('MapasCulturais\Entities\Opportunity', Controller::OPPORTUNITY_META_CULT_BR_LAST_SYNCED_AT, [
            'label' => i::__('Último envio ao CultBR (timestamp)'),
            'type' => 'string',
            'private' => true,
        ]);

        $this->registerMetadata('MapasCulturais\Entities\Opportunity', Controller::OPPORTUNITY_META_CULT_BR_PAR_EDITAL_ID, [
            'label' => i::__('Id do edital no PAR (CultBR)'),
            'type' => 'string',
            'private' => true,
        ]);

        $this->registerMetadata('MapasCulturais\Entities\Opportunity', Controller::OPPORTUNITY_META_CULT_BR_PAR_TIPO_ACAO_ID, [
            'label' => i::__('Tipo de ação do edital no PAR (CultBR)'),
            'type' => 'string',
            'private' => true,
        ]);

        $this->registerMetadata('MapasCulturais\Entities\Opportunity', Controller::OPPORTUNITY_META_CULT_BR_PAR_EDITAL_RESULTADO_ID, [
            'label' => i::__('Id do resultado vigente no PAR (CultBR)'),
            'type' => 'string',
            'private' => true,
        ]);

        $this->registerMetadata('MapasCulturais\Entities\Opportunity', Controller::OPPORTUNITY_META_CULT_BR_RESULTADO_ULTIMO_ENVIO, [
            'label' => i::__('Último envio do resultado (CultBR)'),
            'type' => 'json',
            'private' => true,
        ]);

        $this->registerMetadata('MapasCulturais\Entities\Opportunity', Controller::OPPORTUNITY_META_CULT_BR_RESULTADO_FORM, [
            'label' => i::__('Respostas do formulário de resultado (CultBR)'),
            'type' => 'json',
            'private' => true,
        ]);

        $this->registerMetadata('MapasCulturais\Entities\Opportunity', Controller::OPPORTUNITY_META_CULT_BR_RESULTADO_PLANILHA_DE_PARA, [
            'label' => i::__('De/para da planilha de contemplados (CultBR)'),
            'type' => 'json',
            'private' => true,
        ]);

        $this->registerMetadata('MapasCulturais\Entities\Registration', Controller::REGISTRATION_META_CULT_BR_RESULTADO_PLANILHA_LINHA, [
            'label' => i::__('Dados informados pelo gestor para a planilha de contemplados (CultBR)'),
            'type' => 'json',
            'private' => true,
        ]);

        $app->registerFileGroup('opportunity', new FileGroup(ResultadoAnexosService::GRUPO, private: true));

        $app->registerJobType(new OportunidadeCultJob(OportunidadeCultJob::SLUG));
        $app->registerJobType(new ResultadoCultJob(ResultadoCultJob::SLUG));
        $app->registerJobType(new OpportunityBatchSyncJob(OpportunityBatchSyncJob::SLUG));
        $app->registerJobType(new OpportunityForceResyncJob(OpportunityForceResyncJob::SLUG));
    }

    /**
     * Inicializa os mapeamentos do Doctrine para a entidade FederativeEntity
     * 
     * @return void
     */
    private function initDoctrineMappings()
    {
        $app = App::i();

        // Garante que a classe AgentRelation seja carregada antes de inicializar o listener
        class_exists(\AldirBlanc\Entities\FederativeEntityAgentRelation::class);

        // Inicializa o listener do Doctrine para estender o DiscriminatorMap do AgentRelation
        $this->initAgentRelationListener($app);

        // Merge explícito: cobre metadados vindos de cache / ordem de carregamento sem o evento
        if ($app->em) {
            $this->ensureAgentRelationDiscriminatorMap($app->em);
        }

        // Registra o valor no ENUM PHP ObjectType
        $app->hook('doctrine.emum(object_type).values', function (&$values) {
            $values['FederativeEntity'] = \AldirBlanc\Entities\FederativeEntity::class;
        });
    }

    /**
     * Retorna os novos mapeamentos a serem adicionados ao DiscriminatorMap do AgentRelation
     * 
     * Formato: "NomeCompletoDaClasse" => "NomeCompletoDaClasseAgentRelation"
     * 
     * IMPORTANTE: Se você adicionar uma nova entidade aqui, também precisa adicionar
     * o nome da classe ao ENUM 'object_type' no banco de dados via db-updates.php
     * 
     * @return array
     */
    protected function getAgentRelationMappings()
    {
        return [
            'AldirBlanc\Entities\FederativeEntity' => 'AldirBlanc\Entities\FederativeEntityAgentRelation',
        ];
    }
}
