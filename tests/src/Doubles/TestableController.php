<?php

namespace Tests\AldirBlanc\Doubles;

use AldirBlanc\Controller;
use AldirBlanc\Dtos\GestorDocument;
use AldirBlanc\Integration\IntegrationProvider;
use AldirBlanc\Jobs\GestorCultJob;
use MapasCulturais\Entities\Opportunity;

/**
 * Expõe os métodos protected de Controller usados na normalização de ações do PAR
 * como públicos, só para teste. Não altera nenhum comportamento.
 */
class TestableController extends Controller
{
    private string $gestorCpf = '12345678901';
    private ?\Throwable $cpfException = null;
    private $syncCallback = null;
    private int $syncCalls = 0;
    private ?\Throwable $controlPermissionException = null;
    private ?\Throwable $saveAfterPostGenerateException = null;
    private ?IntegrationProvider $integrationProviderDouble = null;

    public function callForceResyncOpportunities(): void
    {
        $this->POST_forceResyncOpportunities();
    }

    public function callOpportunitiesSyncStatus(): void
    {
        $this->GET_opportunitiesSyncStatus();
    }

    public function callSaveOpportunityPostGenerate(): void
    {
        $this->POST_saveOpportunityPostGenerate();
    }

    public function setControlPermissionException(\Throwable $exception): void
    {
        $this->controlPermissionException = $exception;
    }

    public function setSaveAfterPostGenerateException(\Throwable $exception): void
    {
        $this->saveAfterPostGenerateException = $exception;
    }

    protected function checkOpportunityControlPermission(Opportunity $opportunity): void
    {
        if ($this->controlPermissionException) {
            throw $this->controlPermissionException;
        }

        parent::checkOpportunityControlPermission($opportunity);
    }

    protected function saveOpportunityAfterPostGenerate(Opportunity $opportunity): void
    {
        if ($this->saveAfterPostGenerateException) {
            throw $this->saveAfterPostGenerateException;
        }

        parent::saveOpportunityAfterPostGenerate($opportunity);
    }

    public function setGestorCpf(string $cpf): void
    {
        $this->gestorCpf = $cpf;
    }

    public function setCpfException(\Throwable $exception): void
    {
        $this->cpfException = $exception;
    }

    public function setSyncCallback(callable $callback): void
    {
        $this->syncCallback = $callback;
    }

    public function getSyncCalls(): int
    {
        return $this->syncCalls;
    }

    public function callStartSync(): void
    {
        $this->POST_startSync();
    }

    public function callCheckSyncStatus(): void
    {
        $this->GET_checkSyncStatus();
    }

    public function callConsolidatingData(): void
    {
        $this->GET_consolidatingData();
    }

    public function callEnterDegraded(): void
    {
        $this->POST_enterDegraded();
    }

    public function callLogoutOnError(): void
    {
        $this->POST_logoutOnError();
    }

    protected function getGestorCpf(): string
    {
        if ($this->cpfException) {
            throw $this->cpfException;
        }

        return $this->gestorCpf;
    }

    protected function createGestorCultJob(GestorDocument $gestorDocument): GestorCultJob
    {
        $this->syncCalls++;
        $callback = $this->syncCallback;

        return new class($gestorDocument, $callback) extends GestorCultJob {
            private $callback;

            public function __construct(GestorDocument $gestorDocument, ?callable $callback)
            {
                parent::__construct($gestorDocument);
                $this->callback = $callback;
            }

            public function sync(): bool
            {
                if ($this->callback) {
                    return (bool) ($this->callback)();
                }

                return true;
            }
        };
    }

    public function callGetOpportunityCultLogs(): void
    {
        $this->GET_opportunityCultLogs();
    }

    public function callGetResultadoFormulario(): void
    {
        $this->GET_resultadoFormulario();
    }

    public function callGetResultadoUltimoEnvio(): void
    {
        $this->GET_resultadoUltimoEnvio();
    }

    public function callPostResultadoFormulario(): void
    {
        $this->POST_resultadoFormulario();
    }

    public function callPostResultadoAnexo(): void
    {
        $this->POST_resultadoAnexo();
    }

    public function callPostResultadoAnexoRetirar(): void
    {
        $this->POST_resultadoAnexoRetirar();
    }

    public function callPostResultadoEnviar(): void
    {
        $this->POST_resultadoEnviar();
    }

    public function callGetIntegrationOpportunities(): void
    {
        $ref = new \ReflectionMethod($this, '_getIntegrationOpportunities');
        $ref->setAccessible(true);
        $ref->invoke($this);
    }

    public function callIntegrationFederativeEntityOpportunities(): void
    {
        $this->API_integrationFederativeEntityOpportunities();
    }

    public function callGetIntegrationFederativeEntityOpportunities(): void
    {
        $this->_getIntegrationFederativeEntityOpportunities();
    }

    public function setIntegrationProvider(IntegrationProvider $provider): void
    {
        $this->integrationProviderDouble = $provider;
    }

    protected function integrationProvider(): IntegrationProvider
    {
        return $this->integrationProviderDouble ?? parent::integrationProvider();
    }

    public function callGetParAcoes(): void
    {
        $this->GET_parAcoes();
    }

    public function callRemoveDuplicatedParActions(array $actions): array
    {
        return $this->removeDuplicatedParActions($actions);
    }

    public function callGetParActionLabelKey(string $label): string
    {
        return $this->getParActionLabelKey($label);
    }

    public function callSortParActionsByLabel(array $actions): array
    {
        return $this->sortParActionsByLabel($actions);
    }
}
