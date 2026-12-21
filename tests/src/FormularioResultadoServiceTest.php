<?php

namespace Tests\AldirBlanc;

use AldirBlanc\Controller;
use AldirBlanc\Exceptions\IntegrationError;
use AldirBlanc\Services\FormularioEstrutura;
use AldirBlanc\Services\FormularioRegras;
use AldirBlanc\Services\FormularioResultadoService;
use MapasCulturais\Entities\Opportunity;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Abstract\TestCase;
use Tests\AldirBlanc\Doubles\FakeIntegrationProvider;
use Tests\AldirBlanc\Doubles\InMemoryProvider;
use Tests\AldirBlanc\Traits\LoadsConectaResponses;
use Tests\AldirBlanc\Traits\SendsOpportunityThroughJob;
use Tests\Traits\UserDirector;

/** Cache e resolução do formulário de resultado: o tipo de ação em três camadas, a estrutura com TTL próprio. */
class FormularioResultadoServiceTest extends TestCase
{
    use UserDirector;
    use SendsOpportunityThroughJob;
    use LoadsConectaResponses;

    private function comServico(int $formularioCacheTTL, callable $exercicio, int $cacheTTL = 0): void
    {
        FakeIntegrationProvider::reset();

        $this->comConfigDoPlugin(
            function (array $config) use ($formularioCacheTTL, $cacheTTL) {
                $config['integration']['formularioCacheTTL'] = $formularioCacheTTL;
                $config['integration']['cacheTTL'] = $cacheTTL;

                return $config;
            },
            fn() => $this->comProviderConfigurado(
                FakeIntegrationProvider::class,
                fn() => $exercicio(new FormularioResultadoService()),
            ),
        );
    }

    private function novoEditalId(): int
    {
        return (int) $this->createOpportunity($this->userDirector->createUser())->id;
    }

    private function gravarTipoAcaoMeta(int $editalId, string $valor): void
    {
        $this->app->em->getConnection()->executeStatement(
            'INSERT INTO opportunity_meta (object_id, key, value) VALUES (:id, :key, :value)',
            ['id' => $editalId, 'key' => Controller::OPPORTUNITY_META_CULT_BR_PAR_TIPO_ACAO_ID, 'value' => $valor],
        );
    }

    private function tipoAcaoMeta(int $editalId): string|false
    {
        $row = $this->app->em->getConnection()->fetchAssociative(
            'SELECT value FROM opportunity_meta WHERE object_id = :id AND key = :key',
            ['id' => $editalId, 'key' => Controller::OPPORTUNITY_META_CULT_BR_PAR_TIPO_ACAO_ID],
        );

        return $row === false ? false : (string) $row['value'];
    }

    function testComCacheLigadoAEstruturaEBuscadaUmaVezPorTipoDeAcao()
    {
        $this->comServico(300, function (FormularioResultadoService $servico) {
            FakeIntegrationProvider::$aoBuscarFormulario = fn() => ['id_formulario' => 40];

            $primeira = $servico->formStructureForTipoAcao(12);
            $segunda = $servico->formStructureForTipoAcao(12);

            $this->assertSame([12], FakeIntegrationProvider::$formulariosBuscados);
            $this->assertSame(['id_formulario' => 40], $primeira);
            $this->assertSame($primeira, $segunda);
        });
    }

    function testComCacheDesligadoCadaAcessoBusca()
    {
        $this->comServico(0, function (FormularioResultadoService $servico) {
            FakeIntegrationProvider::$aoBuscarFormulario = fn() => ['id_formulario' => 5];

            $servico->formStructureForTipoAcao(13);
            $servico->formStructureForTipoAcao(13);

            $this->assertSame([13, 13], FakeIntegrationProvider::$formulariosBuscados);
        });
    }

    function testGlobalCacheTTLNaoGovernaAEstrutura()
    {
        $this->comServico(0, function (FormularioResultadoService $servico) {
            FakeIntegrationProvider::$aoBuscarFormulario = fn() => ['id_formulario' => 1];

            $servico->formStructureForTipoAcao(30);
            $servico->formStructureForTipoAcao(30);

            $this->assertSame([30, 30], FakeIntegrationProvider::$formulariosBuscados, 'o cacheTTL global não pode cachear a estrutura');
        }, cacheTTL: 300);
    }

    function testTipoSemFormularioTambemEntraNoCache()
    {
        $this->comServico(300, function (FormularioResultadoService $servico) {
            FakeIntegrationProvider::$aoBuscarFormulario = fn() => null;

            $this->assertNull($servico->formStructureForTipoAcao(2));
            $this->assertNull($servico->formStructureForTipoAcao(2));

            $this->assertSame([2], FakeIntegrationProvider::$formulariosBuscados, 'o 404 repetido também é request desnecessária');
        });
    }

    function testEstruturaDoEditalResolveOTipoEBuscaOFormulario()
    {
        $editalId = $this->novoEditalId();

        $this->comServico(0, function (FormularioResultadoService $servico) use ($editalId) {
            FakeIntegrationProvider::$aoBuscarTipoAcao = fn() => 1;
            FakeIntegrationProvider::$aoBuscarFormulario = fn() => ['id_formulario' => 109];

            $estrutura = $servico->formStructureForOpportunity($editalId);

            $this->assertSame([$editalId], FakeIntegrationProvider::$tiposAcaoBuscados);
            $this->assertSame([1], FakeIntegrationProvider::$formulariosBuscados);
            $this->assertSame(['id_formulario' => 109], $estrutura);
        });
    }

    function testEditalSemTipoDeAcaoNaoBuscaFormulario()
    {
        $editalId = $this->novoEditalId();

        $this->comServico(0, function (FormularioResultadoService $servico) use ($editalId) {
            FakeIntegrationProvider::$aoBuscarTipoAcao = fn() => null;
            FakeIntegrationProvider::$aoBuscarFormulario = fn() => $this->fail('sem tipo de ação não há formulário a buscar');

            $this->assertNull($servico->formStructureForOpportunity($editalId));
            $this->assertFalse($this->tipoAcaoMeta($editalId), 'tipo nulo não vira metadado');
        });
    }

    function testTipoDeAcaoResolvidoPorHttpViraMetadadoEDispensaNovoHttp()
    {
        $editalId = $this->novoEditalId();

        $this->comServico(0, function (FormularioResultadoService $servico) use ($editalId) {
            FakeIntegrationProvider::$aoBuscarTipoAcao = fn() => 7;

            $this->assertSame(7, $servico->parTipoAcaoForOpportunity($editalId));
            $this->assertSame(7, $servico->parTipoAcaoForOpportunity($editalId));

            $this->assertSame([$editalId], FakeIntegrationProvider::$tiposAcaoBuscados, 'com o metadado gravado, a 2ª resolução não chama a API nem com cache desligado');
            $this->assertSame('7', $this->tipoAcaoMeta($editalId), 'o tipo resolvido por HTTP é persistido');
        });
    }

    function testTipoDeAcaoVindoDoMetadadoNaoChamaAApi()
    {
        $editalId = $this->novoEditalId();
        $this->gravarTipoAcaoMeta($editalId, '9');

        $this->comServico(0, function (FormularioResultadoService $servico) use ($editalId) {
            FakeIntegrationProvider::$aoBuscarTipoAcao = fn() => $this->fail('com metadado presente, não se pergunta à API');

            $this->assertSame(9, $servico->parTipoAcaoForOpportunity($editalId));
            $this->assertSame([], FakeIntegrationProvider::$tiposAcaoBuscados);
        });
    }

    function testTipoDeAcaoCacheadoDispensaBancoEApi()
    {
        $editalId = $this->novoEditalId();

        $this->comServico(300, function (FormularioResultadoService $servico) use ($editalId) {
            FakeIntegrationProvider::$aoBuscarTipoAcao = fn() => 14;

            $this->assertSame(14, $servico->parTipoAcaoForOpportunity($editalId));

            // Some o metadado: se a 2ª resolução ainda devolve, veio do cache, não do banco.
            $this->app->em->getConnection()->executeStatement(
                'DELETE FROM opportunity_meta WHERE object_id = :id AND key = :key',
                ['id' => $editalId, 'key' => Controller::OPPORTUNITY_META_CULT_BR_PAR_TIPO_ACAO_ID],
            );

            $this->assertSame(14, $servico->parTipoAcaoForOpportunity($editalId));
            $this->assertSame([$editalId], FakeIntegrationProvider::$tiposAcaoBuscados, 'a 2ª resolução sai do cache, sem banco nem API');
        });
    }

    function testProvedorSemACapacidadeFalhaComoConfiguracao()
    {
        $this->comConfigDoPlugin(
            function (array $config) {
                $config['integration']['formularioCacheTTL'] = 0;

                return $config;
            },
            fn() => $this->comProviderConfigurado('gestao', function () {
                try {
                    (new FormularioResultadoService())->formStructureForTipoAcao(1);
                    $this->fail('Esperava falha de configuração com o provedor sem a capacidade');
                } catch (IntegrationError $e) {
                    $this->assertSame(IntegrationError::KIND_CONFIGURATION, $e->kind());
                }
            }),
        );
    }

    private function editalNoPar(): int
    {
        $editalId = $this->novoEditalId();
        $this->app->em->getConnection()->executeStatement(
            'INSERT INTO opportunity_meta (object_id, key, value) VALUES (:id, :key, :value)',
            ['id' => $editalId, 'key' => Controller::OPPORTUNITY_META_CULT_BR_PAR_EDITAL_ID, 'value' => (string) (900000 + $editalId)],
        );

        return $editalId;
    }

    public function testPermissaoDaAcaoEntraNoCacheDoFormulario(): void
    {
        $editalId = $this->editalNoPar();

        $this->comServico(300, function (FormularioResultadoService $servico) use ($editalId) {
            FakeIntegrationProvider::$aoBuscarPermissao = fn() => false;

            $this->assertTrue($servico->isAcaoSemResultado($editalId));
            $this->assertTrue($servico->isAcaoSemResultado($editalId));
            $this->assertCount(1, FakeIntegrationProvider::$permissoesBuscadas);
        });
    }

    public function testLeituraQueFalhouNaoSeRepeteACadaSalvamento(): void
    {
        $editalId = $this->editalNoPar();

        $this->comServico(300, function (FormularioResultadoService $servico) use ($editalId) {
            FakeIntegrationProvider::$aoBuscarPermissao = fn() => throw IntegrationError::transport('Connection timed out', 28);

            $this->assertFalse($servico->isAcaoSemResultado($editalId));
            $this->assertFalse($servico->isAcaoSemResultado($editalId));
            $this->assertCount(1, FakeIntegrationProvider::$permissoesBuscadas);
        });
    }

    public function testComCacheDesligadoAFalhaTambemNaoFicaGuardada(): void
    {
        $editalId = $this->editalNoPar();

        $this->comServico(0, function (FormularioResultadoService $servico) use ($editalId) {
            FakeIntegrationProvider::$aoBuscarPermissao = fn() => throw IntegrationError::transport('Connection timed out', 28);

            $servico->isAcaoSemResultado($editalId);
            $servico->isAcaoSemResultado($editalId);
            $this->assertCount(2, FakeIntegrationProvider::$permissoesBuscadas);
        });
    }

    public function testProvedorSemAConsultaNaoImpedeNada(): void
    {
        $editalId = $this->editalNoPar();

        $this->comProviderConfigurado(InMemoryProvider::class, function () use ($editalId) {
            $this->assertFalse((new FormularioResultadoService())->isAcaoSemResultado($editalId));
        });
    }

    public function testEditalSemFormularioNuncaEstaCompleto(): void
    {
        $owner = $this->userDirector->createUser();
        $edital = $this->createOpportunity($owner);

        $this->comServico(0, function (FormularioResultadoService $servico) use ($edital) {
            FakeIntegrationProvider::$aoBuscarTipoAcao = fn() => null;

            $this->assertFalse($servico->isFormularioCompleto($edital));
            $this->assertFalse($servico->isEnvioLiberado($edital));
        });
    }

    public function testEditalNoParSemFormularioNaoLeAPlanilhaParaOEnvio(): void
    {
        $edital = $this->app->repo('Opportunity')->find($this->editalNoPar());

        $this->comServico(0, function (FormularioResultadoService $servico) use ($edital) {
            FakeIntegrationProvider::$aoBuscarTipoAcao = fn() => 9104;
            FakeIntegrationProvider::$aoBuscarFormulario = fn() => null;

            $this->assertFalse($servico->isEnvioLiberado($edital));
            $this->assertSame([], FakeIntegrationProvider::$modelosBuscados);
        });
    }

    public function testEstruturaDoEnvioVemDaOrigemERegravaOCache(): void
    {
        $editalId = $this->novoEditalId();

        $this->comServico(300, function (FormularioResultadoService $servico) use ($editalId) {
            FakeIntegrationProvider::$aoBuscarTipoAcao = fn() => 9101;
            FakeIntegrationProvider::$aoBuscarFormulario = fn() => ['id_formulario_versao' => 1];
            $servico->formStructureForOpportunity($editalId);

            FakeIntegrationProvider::$aoBuscarFormulario = fn() => ['id_formulario_versao' => 2];

            $this->assertSame(['id_formulario_versao' => 1], $servico->formStructureForOpportunity($editalId), 'a tela segue com a guardada');
            $this->assertSame(['id_formulario_versao' => 2], $servico->formStructureForEnvio($editalId));
            $this->assertSame(['id_formulario_versao' => 2], $servico->formStructureForOpportunity($editalId), 'o envio regravou a guardada');
        });
    }

    public function testEstruturaDoEnvioSemTipoDeAcaoNaoBuscaFormulario(): void
    {
        $editalId = $this->novoEditalId();

        $this->comServico(0, function (FormularioResultadoService $servico) use ($editalId) {
            FakeIntegrationProvider::$aoBuscarTipoAcao = fn() => null;

            $this->assertNull($servico->formStructureForEnvio($editalId));
            $this->assertSame([], FakeIntegrationProvider::$formulariosBuscados);
        });
    }

    public function testCorpoDoEnvioNaoSaiDaEstruturaGuardada(): void
    {
        $owner = $this->userDirector->createUser();
        $edital = $this->createOpportunity($owner);

        $this->comServico(300, function (FormularioResultadoService $servico) use ($edital) {
            FakeIntegrationProvider::$aoBuscarTipoAcao = fn() => 9103;
            FakeIntegrationProvider::$aoBuscarFormulario = fn() => ['id_formulario_versao' => 1];
            $servico->formStructureForOpportunity((int) $edital->id);

            $servico->conteudoParaEnvio($edital);

            $this->assertCount(2, FakeIntegrationProvider::$formulariosBuscados);
        });
    }

    public function testColunaCalculadaFicaForaDoCorpoEAsEditaveisViajamComoNumero(): void
    {
        $edital = $this->createOpportunity($this->userDirector->createUser());
        $linha = ['nome_categoria' => 'Música', 'quantidade_contemplados' => '3', 'valor_individual' => '40000.00', 'valor_total_categoria' => 120000];
        $this->app->em->getConnection()->executeStatement(
            'INSERT INTO opportunity_meta (object_id, key, value) VALUES (:id, :key, :value)',
            ['id' => $edital->id, 'key' => Controller::OPPORTUNITY_META_CULT_BR_RESULTADO_FORM, 'value' => json_encode([
                'id_formulario' => 40, 'id_formulario_versao' => 664, 'versao' => 14, 'respostas' => [2241 => [$linha]],
            ])],
        );

        $this->comServico(0, function (FormularioResultadoService $servico) use ($edital) {
            FakeIntegrationProvider::$aoBuscarTipoAcao = fn() => 12;
            FakeIntegrationProvider::$aoBuscarFormulario = fn() => $this->respostaDaConecta('estrutura-tipo-12-versao-664');

            $corpo = array_column($servico->conteudoParaEnvio($edital)['respostas'], 'resposta', 'id_par_questao');

            $this->assertSame(
                [['nome_categoria' => 'Música', 'quantidade_contemplados' => 3, 'valor_individual' => 40000]],
                $corpo[18610]['resposta'],
            );
        });
    }

    public function testImpedimentosDoEnvioLeemOModeloDePlanilhaDaOrigem(): void
    {
        $edital = $this->app->repo('Opportunity')->find($this->editalNoPar());

        $this->comServico(300, function (FormularioResultadoService $servico) use ($edital) {
            FakeIntegrationProvider::$aoBuscarTipoAcao = fn() => 9104;
            FakeIntegrationProvider::$aoBuscarFormulario = fn() => ['id_formulario_versao' => 1];
            $this->assertFalse($servico->formStateForOpportunity($edital)['planilha']['possui']);
            $this->assertTrue($servico->isEnvioLiberado($edital));

            FakeIntegrationProvider::$aoBuscarModelo = fn() => throw IntegrationError::transport('Connection timed out', 28);
            $outroPedido = new FormularioResultadoService();

            $this->assertFalse($outroPedido->formStateForOpportunity($edital)['planilha']['possui'], 'a tela segue com o guardado');
            $this->assertFalse($outroPedido->isEnvioLiberado($edital));
            $this->assertCount(1, $outroPedido->impedimentosDoEnvio($edital)['bloqueios']);
        });
    }

    public function testLiberacaoEImpedimentosDoMesmoPedidoLeemAOrigemUmaVez(): void
    {
        $edital = $this->app->repo('Opportunity')->find($this->editalNoPar());

        $this->comServico(300, function (FormularioResultadoService $servico) use ($edital) {
            FakeIntegrationProvider::$aoBuscarTipoAcao = fn() => 9104;
            FakeIntegrationProvider::$aoBuscarFormulario = fn() => ['id_formulario_versao' => 1];

            $servico->isEnvioLiberado($edital);
            $servico->impedimentosDoEnvio($edital);
            $servico->isEnvioLiberado($edital);

            $this->assertCount(1, FakeIntegrationProvider::$formulariosBuscados);
            $this->assertCount(1, FakeIntegrationProvider::$modelosBuscados);
        });
    }

    private function editalComTipo(?string $tipoDeEdital, string $descricao = 'Objeto do edital'): Opportunity
    {
        $edital = $this->createOpportunity($this->userDirector->createUser());
        $edital->longDescription = $descricao;
        $edital->tipoDeEdital = $tipoDeEdital;
        $edital->save(true);

        return $edital;
    }

    private function comFormulario(int $tipoAcao, string $estrutura, callable $exercicio): void
    {
        $this->comServico(0, function (FormularioResultadoService $servico) use ($tipoAcao, $estrutura, $exercicio) {
            FakeIntegrationProvider::$aoBuscarTipoAcao = fn() => $tipoAcao;
            FakeIntegrationProvider::$aoBuscarFormulario = fn() => $this->respostaDaConecta($estrutura);
            $exercicio($servico, $this->respostaDaConecta($estrutura));
        });
    }

    public function testTabelaDeLinhasFixasAbreComAsLinhasDoFormulario(): void
    {
        $edital = $this->editalComTipo(null);

        $this->comFormulario(5, 'estrutura-tipo-5-versao-657', function (FormularioResultadoService $servico) use ($edital) {
            $linhas = (array) $servico->formStateForOpportunity($edital)['respostas'];

            $this->assertSame([
                ['grupo' => 'Contemplados em ampla concorrência', 'quantidade' => null],
                ['grupo' => 'Contemplados em cotas para pessoas negras', 'quantidade' => null],
                ['grupo' => 'Contemplados em cotas para pessoas indígenas', 'quantidade' => null],
                ['grupo' => 'Contemplados em cotas para pessoas com deficiência', 'quantidade' => null],
                ['grupo' => 'Contemplados em cotas para outros grupos', 'quantidade' => null],
            ], $linhas[2984] ?? null);
        });
    }

    public function testEnvioLevaACelulaFixadaDoFormularioEAQuantidadeDoGestor(): void
    {
        $edital = $this->editalComTipo(null);
        $this->app->em->getConnection()->executeStatement(
            'INSERT INTO opportunity_meta (object_id, key, value) VALUES (:id, :key, :value)',
            ['id' => $edital->id, 'key' => Controller::OPPORTUNITY_META_CULT_BR_RESULTADO_FORM, 'value' => json_encode([
                'id_formulario' => 1, 'id_formulario_versao' => 657, 'versao' => 14,
                'respostas' => [2984 => array_map(fn(string $quantidade) => ['quantidade' => $quantidade], ['3', '1', '0', '2', '0'])],
            ])],
        );

        $this->comFormulario(5, 'estrutura-tipo-5-versao-657', function (FormularioResultadoService $servico) use ($edital) {
            $corpo = array_column($servico->conteudoParaEnvio($edital)['respostas'], 'resposta', 'id_par_questao');

            $this->assertSame([
                ['quantidade' => 3, 'grupo' => 'Contemplados em ampla concorrência'],
                ['quantidade' => 1, 'grupo' => 'Contemplados em cotas para pessoas negras'],
                ['quantidade' => 0, 'grupo' => 'Contemplados em cotas para pessoas indígenas'],
                ['quantidade' => 2, 'grupo' => 'Contemplados em cotas para pessoas com deficiência'],
                ['quantidade' => 0, 'grupo' => 'Contemplados em cotas para outros grupos'],
            ], $corpo[18387]['resposta'] ?? null);
        });
    }

    public function testEnvioLevaAsVariasOpcoesDaColunaComoLista(): void
    {
        $edital = $this->editalComTipo(null);
        $espaco = [
            'tipo_espaco' => 'Atelier', 'quantidade' => '1', 'nome_espaco_equipamento' => 'Espaço', 'cep' => '70070-000',
            'territorios_prioritarios' => ['Área atingida por desastre natural', 'Assentamento ou acampamento'],
            'porte' => 'Pequeno: até 499 m²', 'uso_subsidio' => ['Para custear atividades-meio (manutenção do espaço).'],
            'atividade_regular' => 'Sim', 'data_finalizacao_subsidio' => '2026-12-30',
        ];
        $this->app->em->getConnection()->executeStatement(
            'INSERT INTO opportunity_meta (object_id, key, value) VALUES (:id, :key, :value)',
            ['id' => $edital->id, 'key' => Controller::OPPORTUNITY_META_CULT_BR_RESULTADO_FORM, 'value' => json_encode([
                'id_formulario' => 1, 'id_formulario_versao' => 657, 'versao' => 14, 'respostas' => [3156 => [$espaco]],
            ])],
        );

        $this->comFormulario(5, 'estrutura-tipo-5-versao-657', function (FormularioResultadoService $servico) use ($edital) {
            $linha = array_column($servico->conteudoParaEnvio($edital)['respostas'], 'resposta', 'id_par_questao')[18389]['resposta'][0] ?? [];

            $this->assertSame(['Área atingida por desastre natural', 'Assentamento ou acampamento'], $linha['territorios_prioritarios'] ?? null);
            $this->assertSame('2026-12-30', $linha['data_finalizacao_subsidio'] ?? null);
        });
    }

    public function testEspelhosMostramODadoDoEditalForaDasRespostas(): void
    {
        $edital = $this->editalComTipo('TCC Pontos de Cultura', str_repeat('a', 700));

        $this->comFormulario(12, 'estrutura-tipo-12-versao-678', function (FormularioResultadoService $servico) use ($edital) {
            $estado = $servico->formStateForOpportunity($edital);

            $this->assertSame([
                2238 => 'Termo de Compromisso Cultural (TCC) para projetos de Pontos de Cultura',
                2239 => $edital->name,
                2240 => str_repeat('a', 600),
            ], (array) $estado['espelhos']);
            $this->assertSame([], array_intersect_key((array) $estado['respostas'] + (array) $estado['respostasAutomaticas'], (array) $estado['espelhos']));
        });
    }

    public function testDetalhamentoCaiNaDescricaoCurta(): void
    {
        $edital = $this->editalComTipo(null, ' ');
        $edital->shortDescription = 'Resumo do edital';
        $edital->save(true);

        $this->comFormulario(12, 'estrutura-tipo-12-versao-678', function (FormularioResultadoService $servico) use ($edital) {
            $espelhos = $servico->espelhos($edital, $servico->formStructureForOpportunity((int) $edital->id));

            $this->assertSame('Resumo do edital', $espelhos[2240]);
            $this->assertArrayNotHasKey(2238, $espelhos, 'sem tipo de edital, o espelho mantém o texto');
        });
    }

    public static function equivalencias(): array
    {
        return [
            '1.1 premiação cultura viva' => [1, 'estrutura-tipo-1-versao-666', 2186, 'Premiação Cultura Viva', 'fe_premio'],
            '1.1 bolsa cultura viva' => [1, 'estrutura-tipo-1-versao-666', 2186, 'Bolsa Cultura Viva', 'fe_bolsa'],
            '1.1 execução cultural' => [1, 'estrutura-tipo-1-versao-666', 2186, 'Execução cultural', 'fe_tec'],
            '1.1 outros' => [1, 'estrutura-tipo-1-versao-666', 2186, 'Outros', 'fe_outros'],
            '1.1 tcc pontos sem opção' => [1, 'estrutura-tipo-1-versao-666', 2186, 'TCC Pontos de Cultura', null],
            '1.1 subsídio sem opção' => [1, 'estrutura-tipo-1-versao-666', 2186, 'Subsídio a espaços culturais', null],
            '2.1 tcc pontos' => [12, 'estrutura-tipo-12-versao-678', 2238, 'TCC Pontos de Cultura', 'fe_tcc_pontos'],
            '2.1 execução sem opção' => [12, 'estrutura-tipo-12-versao-678', 2238, 'Execução cultural', null],
            '2.3 premiação cultura viva' => [14, 'estrutura-tipo-14-versao-680', 2250, 'Premiação Cultura Viva', 'fe_premio_cv'],
            '2.3 premiação cultural' => [14, 'estrutura-tipo-14-versao-680', 2250, 'Premiação cultural', 'fe_premio_cv'],
            'demais ações, execução declarada' => [5, 'estrutura-tipo-5-versao-657', 2212, 'Execução cultural', 'fe_tec'],
            'demais ações, bolsa não declarada' => [5, 'estrutura-tipo-5-versao-657', 2212, 'Bolsa cultural', null],
            'demais ações, premiação sem equivalência' => [5, 'estrutura-tipo-5-versao-657', 2212, 'Premiação cultural', null],
        ];
    }

    #[DataProvider('equivalencias')]
    public function testFormaDeExecucaoSegueAOpcaoDaAcao(int $tipoAcao, string $estrutura, int $questao, string $tipoDeEdital, ?string $opcao): void
    {
        $edital = $this->editalComTipo($tipoDeEdital);

        $this->comFormulario($tipoAcao, $estrutura, function (FormularioResultadoService $servico, array $formulario) use ($edital, $questao, $opcao) {
            $rotulos = array_column(FormularioEstrutura::itens((new FormularioEstrutura($formulario))->questoes()[$questao]), 'label', 'id');

            $this->assertSame($opcao === null ? null : $rotulos[$opcao], $servico->espelhos($edital, $formulario)[$questao] ?? null);
        });
    }

    public function testEspelhoPreenchidoNaoMudaRegrasBloqueiosNemOCorpo(): void
    {
        $semTipo = $this->editalComTipo(null);
        $comTipo = $this->editalComTipo('Premiação cultural');

        $this->comFormulario(1, 'estrutura-tipo-1-versao-666', function (FormularioResultadoService $servico, array $formulario) use ($semTipo, $comTipo) {
            $estrutura = new FormularioEstrutura($formulario);
            $regras = new FormularioRegras($estrutura);
            $visiveis = fn(Opportunity $edital) => array_map(
                fn(int $id) => $regras->isVisivel($estrutura->questoes()[$id], $servico->respostasVigentes($edital, $formulario)),
                [2077, 2966, 2967],
            );
            $impedimentos = fn(Opportunity $edital) => array_intersect_key($servico->formStateForOpportunity($edital), ['pendencias' => true, 'bloqueios' => true]);

            $this->assertSame('Prêmio (Lei nº 14.903/2024)', $servico->espelhos($comTipo, $formulario)[2186]);
            $this->assertArrayNotHasKey(2186, $servico->respostasVigentes($comTipo, $formulario));
            $this->assertSame($visiveis($semTipo), $visiveis($comTipo));
            $this->assertSame($impedimentos($semTipo), $impedimentos($comTipo));
            $this->assertSame($servico->conteudoParaEnvio($semTipo)['respostas'], $servico->conteudoParaEnvio($comTipo)['respostas']);
        });
    }

    private function gravaRespostas(int $editalId, string $respostas): void
    {
        $conexao = $this->app->em->getConnection();
        $conexao->executeStatement('DELETE FROM opportunity_meta WHERE object_id = :id AND key = :key', ['id' => $editalId, 'key' => Controller::OPPORTUNITY_META_CULT_BR_RESULTADO_FORM]);
        $conexao->executeStatement(
            'INSERT INTO opportunity_meta (object_id, key, value) VALUES (:id, :key, :value)',
            ['id' => $editalId, 'key' => Controller::OPPORTUNITY_META_CULT_BR_RESULTADO_FORM, 'value' => '{"id_formulario_versao":1,"respostas":' . $respostas . '}'],
        );
    }

    public function testMarcaDasRespostasNaoDependeDaOrdemEmQueForamGravadas(): void
    {
        $edital = $this->createOpportunity($this->userDirector->createUser());
        $servico = new FormularioResultadoService();

        $this->gravaRespostas((int) $edital->id, '{"11":"texto","10":25}');
        $primeira = $servico->revisao($edital);
        $this->gravaRespostas((int) $edital->id, '{"10":25,"11":"texto"}');
        $mesmas = $servico->revisao($edital);
        $this->gravaRespostas((int) $edital->id, '{"10":26,"11":"texto"}');

        $this->assertSame($primeira, $mesmas);
        $this->assertNotSame($primeira, $servico->revisao($edital));
    }
}
