<?php

namespace Tests\AldirBlanc;

use AldirBlanc\Exceptions\IntegrationError;
use AldirBlanc\Services\ModeloPlanilhaService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Abstract\TestCase;
use Tests\AldirBlanc\Doubles\FakeIntegrationProvider;
use Tests\AldirBlanc\Doubles\InMemoryProvider;
use Tests\AldirBlanc\Traits\LoadsConectaResponses;
use Tests\AldirBlanc\Traits\SendsOpportunityThroughJob;

/** Leitura e cache do modelo de planilha do edital. */
class ModeloPlanilhaServiceTest extends TestCase
{
    use LoadsConectaResponses;
    use SendsOpportunityThroughJob;

    private static int $edital = 800000;

    private function comServico(int $ttl, callable $exercicio): void
    {
        FakeIntegrationProvider::reset();

        $this->comConfigDoPlugin(
            function (array $config) use ($ttl) {
                $config['integration']['formularioCacheTTL'] = $ttl;

                return $config;
            },
            fn() => $this->comProviderConfigurado(FakeIntegrationProvider::class, fn() => $exercicio(new ModeloPlanilhaService(), ++self::$edital)),
        );
    }

    public function testModeloDoEditalFicaGuardado(): void
    {
        $this->comServico(300, function (ModeloPlanilhaService $servico, int $edital) {
            FakeIntegrationProvider::$aoBuscarModelo = fn() => [
                'possui_planilha' => true, 'modelo' => 'tec', 'nome_modelo' => 'TEC', 'campos' => [['coluna' => 'cpf', 'tipo' => 'cpf']],
            ];
            $esperado = ['possui' => true, 'motivo' => null, 'modelo' => 'tec', 'nomeModelo' => 'TEC', 'colunas' => [
                ['coluna' => 'cpf', 'nome' => 'cpf', 'tipo' => 'cpf', 'obrigatoriedade' => '', 'condicao' => null, 'opcoes' => null, 'separador' => null, 'observacao' => null],
            ]];

            $this->assertSame($esperado, $servico->doEdital($edital));
            $this->assertSame($esperado, $servico->doEdital($edital));
            $this->assertSame([$edital], FakeIntegrationProvider::$modelosBuscados);
        });
    }

    public function testColunasVemDoModeloNaOrdemDele(): void
    {
        $this->comServico(0, function (ModeloPlanilhaService $servico, int $edital) {
            FakeIntegrationProvider::$aoBuscarModelo = fn() => $this->respostaDaConecta('modelo-pontos-de-cultura');

            $colunas = $servico->doEdital($edital)['colunas'];

            $this->assertCount(10, $colunas);
            $this->assertSame([
                'coluna' => 'cnpj', 'nome' => 'CNPJ', 'tipo' => 'cnpj', 'obrigatoriedade' => 'condicional',
                'condicao' => 'Em caso de pessoa jurídica ou MEI', 'opcoes' => null, 'separador' => null, 'observacao' => 'Validar CNPJ',
            ], $colunas[1]);
            $this->assertSame(['Branca', 'Preta', 'Parda', 'Amarela', 'Indígena'], $colunas[4]['opcoes']);
        });
    }

    public function testColunaDeVariosValoresTrazOSeparador(): void
    {
        $this->comServico(0, function (ModeloPlanilhaService $servico, int $edital) {
            FakeIntegrationProvider::$aoBuscarModelo = fn() => $this->respostaDaConecta('modelo-pontos-de-cultura-edital-54042');

            $povos = array_column($servico->doEdital($edital)['colunas'], null, 'coluna')['povos_comunidades_tradicionais'];

            $this->assertSame(['lista_multipla', '|'], [$povos['tipo'], $povos['separador']]);
        });
    }

    #[DataProvider('modelosDaAcaoUmPontoUm')]
    public function testAcaoUmPontoUmLeOModeloDaFormaDeExecucao(string $fixture, string $modelo, string $colunaDoValor): void
    {
        $this->comServico(0, function (ModeloPlanilhaService $servico, int $edital) use ($fixture, $modelo, $colunaDoValor) {
            FakeIntegrationProvider::$aoBuscarModelo = fn() => $this->respostaDaConecta($fixture);

            $lido = $servico->doEdital($edital);
            $colunas = array_column($lido['colunas'], 'coluna');

            $this->assertTrue($lido['possui']);
            $this->assertSame($modelo, $lido['modelo']);
            $this->assertSame(['tipo_agente', 'cnpj', 'cpf', 'nome_contemplado'], array_slice($colunas, 0, 4));
            $this->assertContains($colunaDoValor, $colunas);
        });
    }

    public static function modelosDaAcaoUmPontoUm(): array
    {
        return [
            'execução cultural' => ['modelo-fomento-cultural-tec-edital-54053', 'fomento_cultural_tec', 'valor_proposta'],
            'bolsa cultural' => ['modelo-fomento-cultural-bolsa-edital-53790', 'fomento_cultural_bolsa', 'valor_total_bolsa'],
            'premiação cultural' => ['modelo-fomento-cultural-premiacao-edital-52504', 'fomento_cultural_premiacao', 'valor_premio'],
        ];
    }

    public function testSubsidioNaAcaoUmPontoUmVoltaSemPlanilhaComOMotivo(): void
    {
        $this->comServico(0, function (ModeloPlanilhaService $servico, int $edital) {
            FakeIntegrationProvider::$aoBuscarModelo = fn() => $this->respostaDaConecta('modelo-subsidio-na-acao-1-1-sem-planilha-edital-25444');

            $lido = $servico->doEdital($edital);

            $this->assertFalse($lido['possui']);
            $this->assertSame([], $lido['colunas']);
            $this->assertSame('Forma de execução sem modelo de planilha na ação 1.1: Subsídio a espaços culturais', $lido['motivo']);
        });
    }

    public function testComCacheDesligadoCadaLeituraBusca(): void
    {
        $this->comServico(0, function (ModeloPlanilhaService $servico, int $edital) {
            $servico->doEdital($edital);
            $servico->doEdital($edital);

            $this->assertCount(2, FakeIntegrationProvider::$modelosBuscados);
        });
    }

    public function testComCacheDesligadoAFalhaNaoFicaGuardada(): void
    {
        $this->comServico(0, function (ModeloPlanilhaService $servico, int $edital) {
            FakeIntegrationProvider::$aoBuscarModelo = fn() => throw IntegrationError::transport('Connection timed out', 28);
            $this->assertNull($servico->doEdital($edital));

            FakeIntegrationProvider::$aoBuscarModelo = fn() => ['possui_planilha' => true];
            $this->assertTrue($servico->doEdital($edital)['possui']);
        });
    }

    public function testLeituraDoEnvioVaiAOrigemERegravaOGuardado(): void
    {
        $this->comServico(300, function (ModeloPlanilhaService $servico, int $edital) {
            $servico->doEdital($edital);
            FakeIntegrationProvider::$aoBuscarModelo = fn() => ['possui_planilha' => true];

            $this->assertTrue($servico->doEnvio($edital)['possui']);
            $this->assertTrue($servico->doEdital($edital)['possui']);
            $this->assertCount(2, FakeIntegrationProvider::$modelosBuscados);
        });
    }

    #[DataProvider('leiturasQueFalham')]
    public function testLeituraQueFalhaNaoSeRepeteNaTelaEErraNoEnvio(callable $leitura): void
    {
        $this->comServico(300, function (ModeloPlanilhaService $servico, int $edital) use ($leitura) {
            FakeIntegrationProvider::$aoBuscarModelo = $leitura;

            $this->assertNull($servico->doEdital($edital));
            $this->assertNull($servico->doEdital($edital));
            $this->assertCount(1, FakeIntegrationProvider::$modelosBuscados);

            $this->expectException(IntegrationError::class);
            $servico->doEnvio($edital);
        });
    }

    public static function leiturasQueFalham(): array
    {
        return [
            'origem fora do ar' => [fn() => throw IntegrationError::transport('Connection timed out', 28)],
            'resposta sem a chave' => [fn() => ['motivo' => 'x']],
            'chave em texto' => [fn() => ['possui_planilha' => 'false']],
        ];
    }

    public function testProvedorSemAConsultaDeixaOModeloIndisponivel(): void
    {
        $this->comProviderConfigurado(InMemoryProvider::class, function () {
            $this->assertNull((new ModeloPlanilhaService())->doEdital(++self::$edital));
        });
    }
}
