<?php

namespace Tests\AldirBlanc;

use AldirBlanc\Services\FormularioEstrutura;
use AldirBlanc\Services\FormularioRespostasValidator;
use AldirBlanc\Services\FormularioTabela;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Abstract\TestCase;
use Tests\AldirBlanc\Traits\LoadsConectaResponses;

/** Validação pura das respostas contra a estrutura do formulário do PAR. */
class FormularioRespostasValidatorTest extends TestCase
{
    use LoadsConectaResponses;

    private const MULTIPLICACAO = ['tipo' => 'multiplicacao', 'operandos' => [['coluna' => 'vagas'], ['coluna' => 'valor']]];

    private function estrutura(array $questoes): array
    {
        return ['id_formulario' => 1, 'secoes' => [['etapas' => [['questoes' => $questoes]]]]];
    }

    private function questao(array $trocas = []): array
    {
        return $trocas + [
            'id_questao' => 10,
            'tipo_questao' => 'número',
            'tag' => 'total_inscritos',
            'requerida' => true,
            'opcao' => null,
            'config' => [],
            'valor_minimo' => null,
            'valor_maximo' => null,
            'somente_leitura' => false,
        ];
    }

    private function validator(array $questoes): FormularioRespostasValidator
    {
        return new FormularioRespostasValidator($this->estrutura($questoes));
    }

    function testRespostasValidasNaoGeramErro()
    {
        $validator = $this->validator([
            $this->questao(),
            $this->questao(['id_questao' => 11, 'tipo_questao' => 'texto', 'tag' => 'detalhe']),
        ]);

        $this->assertSame([], $validator->validate([10 => 25, 11 => 'tudo certo']));
    }

    function testQuestaoDesconhecidaERejeitada()
    {
        $erros = $this->validator([$this->questao()])->validate([99 => 'x']);

        $this->assertArrayHasKey(99, $erros);
    }

    function testQuestaoDeAnexoNaoRecebeResposta()
    {
        $validator = $this->validator([
            $this->questao(['id_questao' => 20, 'tipo_questao' => 'anexo', 'tag' => 'planilha_de_resultados']),
        ]);

        $this->assertArrayHasKey(20, $validator->validate([20 => 'arquivo.pdf']));
    }

    function testNumeroInvalidoEForaDoMinimoSaoRejeitados()
    {
        $validator = $this->validator([$this->questao(['valor_minimo' => 1.0])]);

        $this->assertArrayHasKey(10, $validator->validate([10 => 'abc']));
        $this->assertArrayHasKey(10, $validator->validate([10 => 0]));
        $this->assertSame([], $validator->validate([10 => '3']));
    }

    function testDataForaDoFormatoERejeitada()
    {
        $validator = $this->validator([
            $this->questao(['id_questao' => 12, 'tipo_questao' => 'data', 'tag' => 'data_inicio']),
        ]);

        $this->assertArrayHasKey(12, $validator->validate([12 => '19/10/2026']));
        $this->assertArrayHasKey(12, $validator->validate([12 => '2026-02-30']), 'data que o createFromFormat rola para março é inválida');
        $this->assertSame([], $validator->validate([12 => '2026-10-19']));
    }

    function testBooleanoSoAceitaVerdadeiroOuFalso()
    {
        $validator = $this->validator([
            $this->questao(['id_questao' => 13, 'tipo_questao' => 'booleano', 'tag' => 'executado']),
        ]);

        $this->assertArrayHasKey(13, $validator->validate([13 => 'sim']));
        $this->assertSame([], $validator->validate([13 => true]));
    }

    private function real(int $tipoAcao): FormularioRespostasValidator
    {
        return new FormularioRespostasValidator($this->respostaDaConecta("estrutura-tipo-{$tipoAcao}"));
    }

    #[DataProvider('respostasCompletas')]
    public function testRespostaCompletaDaEstruturaRealEAceita(int $tipoAcao, int $idQuestao, mixed $valor): void
    {
        $this->assertSame([], $this->real($tipoAcao)->validate([$idQuestao => $valor]));
        $this->assertArrayNotHasKey($idQuestao, $this->real($tipoAcao)->pendencias([$idQuestao => $valor]));
    }

    public static function respostasCompletas(): array
    {
        $integrante = ['nome' => 'Ana', 'cpf' => '111', 'vinculo' => 'voluntário', 'categoria_grupo' => 'Música'];

        return [
            'radio pelo id' => [1, 2186, 'fe_tec'],
            'radio com complemento' => [1, 2186, ['id' => 'fe_outros', 'complemento' => 'Convênio']],
            'declaração da 1.1' => [1, 2081, ['declaracao_integral']],
            'declaração da 2.1 com as duas' => [12, 2242, ['declaracao_integral', 'declaracao_portaria_206']],
            'declaração da 2.3 com as duas' => [14, 2551, ['declaracao_veracidade_2_3', 'declaracao_portaria_206_2025_2_3']],
            'declaração da 1.2 em checkbox' => [3, 2349, ['declaracao_responsabilidade_veracidade_1_2']],
            'exclusiva sozinha' => [1, 1842, ['nenhum']],
            'lista com complemento' => [12, 2476, ['heteroidentificacao', ['id' => 'outras_estrategias', 'complemento' => 'Banca local']]],
            'comissão da 1.1 em tabela' => [1, 2654, [$integrante]],
            'contratados da 1.2 em tabela dinâmica' => [3, 1764, [['tipo_documento' => 'CNPJ', 'numero_documento' => '11222333000181', 'nome_razao_social' => 'Casa', 'valor_contrato' => 10.5]]],
            'contratados da 3.1 sem linha, com mínimo zero' => [9, 2843, []],
            'CEP' => [5, 2374, '70068-900'],
            'CNPJ com pontuação' => [20, 2765, '11.222.333/0001-81'],
            'CNPJ alfanumérico' => [20, 2765, '12.ABC.345/01DE-35'],
            'CNPJ com dígito zero' => [20, 2765, '11222347000103'],
            'CNPJ alfanumérico em minúsculas' => [20, 2765, '12abc34501de35'],
            'moeda com centavos' => [1, 1840, 10.55],
            'moeda com centavos em texto' => [1, 1840, '10.50'],
            'moeda zero sem mínimo declarado' => [12, 1973, 0],
            'coluna de moeda zerada' => [3, 1764, [['tipo_documento' => 'CNPJ', 'numero_documento' => '11222333000181', 'nome_razao_social' => 'Casa', 'valor_contrato' => 0]]],
            'número negativo sem mínimo declarado' => [1, 1838, -3],
            'moeda no limite inferior' => [20, 2767, 600000],
            'moeda no limite superior' => [20, 2767, 2000000],
            'texto no limite de caracteres' => [1, 1845, str_repeat('ã', 700)],
            'data' => [1, 2280, '2026-12-31'],
            'booleano' => [1, 1843, false],
        ];
    }

    public function testRespostaLimpaOuVaziaValeComoNaoRespondida(): void
    {
        foreach ([null, ''] as $vazia) {
            $this->assertSame([], $this->real(1)->validate([1838 => $vazia, 2186 => $vazia]));
            $this->assertSame('resposta obrigatória', $this->real(1)->pendencias([2186 => $vazia])[2186]);
        }
    }

    #[DataProvider('respostasInvalidas')]
    public function testRespostaInvalidaDaEstruturaRealERecusada(int $tipoAcao, int $idQuestao, mixed $valor, string $motivo): void
    {
        $erros = $this->real($tipoAcao)->validate([$idQuestao => $valor]);

        $this->assertStringContainsString($motivo, $erros[$idQuestao] ?? 'aceita');
    }

    public static function respostasInvalidas(): array
    {
        $integrante = ['nome' => 'Ana', 'cpf' => '1', 'vinculo' => 'voluntário', 'categoria_grupo' => 'Música'];

        return [
            'radio pelo rótulo' => [1, 2186, 'Termo de Execução Cultural (Lei nº 14.903/2024)', 'opção fora da lista'],
            'radio em lista' => [1, 2186, ['fe_tec'], 'opção fora da lista'],
            'complemento em opção simples' => [1, 2186, ['id' => 'fe_tec', 'complemento' => 'x'], 'não aceita complemento'],
            'complemento além do limite' => [1, 2186, ['id' => 'fe_outros', 'complemento' => str_repeat('a', 121)], '120 caracteres'],
            'complemento que não é texto' => [1, 2186, ['id' => 'fe_outros', 'complemento' => ['x']], 'deve ser texto'],
            'lista em texto' => [1, 2081, 'declaracao_integral', 'lista de opções'],
            'lista indexada por nome' => [1, 2081, ['a' => 'declaracao_integral'], 'lista de opções'],
            'opção desconhecida na lista' => [1, 1842, ['heteroidentificacao', 'libras'], 'opção fora da lista: libras'],
            'exclusiva com outra' => [1, 1842, ['nenhum', 'heteroidentificacao'], 'exclusiva'],
            'a mesma opção duas vezes' => [1, 1842, ['heteroidentificacao', 'heteroidentificacao'], 'mais de uma vez'],
            'tabela em texto' => [1, 2654, 'Ana', 'lista de linhas'],
            'tabela indexada por nome' => [1, 2654, ['a' => $integrante], 'lista de linhas'],
            'linha que não é conjunto' => [1, 2654, [$integrante, 'Ana'], 'lista de linhas'],
            'escolha da coluna fora da lista' => [1, 2654, [['vinculo' => 'parente'] + $integrante], 'linha 1: Vínculo: opção fora da lista'],
            'dropdown da coluna fora da lista' => [3, 1764, [['tipo_documento' => 'RG']], 'opção fora da lista'],
            'coluna de moeda com texto' => [3, 1764, [['valor_contrato' => 'dez']], 'numérico'],
            'coluna de texto além do máximo' => [5, 2372, [['outro_tipo' => str_repeat('a', 121)]], '120 caracteres'],
            'CEP com letra' => [5, 2374, '7006A-900', 'CEP inválido'],
            'CEP com dígito a mais' => [5, 2374, '700689001', 'CEP inválido'],
            'CNPJ com dígito errado' => [20, 2765, '11.222.333/0001-80', 'CNPJ inválido'],
            'CNPJ alfanumérico com dígito errado' => [20, 2765, '12ABC34501DE34', 'CNPJ inválido'],
            'CNPJ zerado' => [20, 2765, '00000000000000', 'CNPJ inválido'],
            'CNPJ com letra no dígito' => [20, 2765, '11222333000A81', 'CNPJ inválido'],
            'moeda abaixo do mínimo' => [20, 2767, 599999.99, 'valor mínimo'],
            'moeda acima do máximo' => [20, 2767, 2000000.01, 'valor máximo'],
            'número com casa decimal' => [1, 1838, 10.5, 'número inteiro'],
            'número negativo em questão com mínimo' => [9, 2838, -1, 'valor mínimo'],
            'moeda negativa sem mínimo declarado' => [12, 1973, -1, 'não pode ser negativo'],
            'moeda com três casas' => [1, 1840, 10.555, 'duas casas decimais'],
            'moeda com três casas em texto' => [1, 1840, '10.555', 'duas casas decimais'],
            'coluna de moeda com três casas' => [3, 1764, [['tipo_documento' => 'CNPJ', 'numero_documento' => '11222333000181', 'nome_razao_social' => 'Casa', 'valor_contrato' => 0.125]], 'duas casas decimais'],
            'coluna de moeda negativa' => [3, 1764, [['tipo_documento' => 'CNPJ', 'numero_documento' => '11222333000181', 'nome_razao_social' => 'Casa', 'valor_contrato' => -5]], 'linha 1: Valor do contrato: o valor em reais não pode ser negativo'],
            'texto além do limite' => [1, 1845, str_repeat('a', 701), '700 caracteres'],
            'texto que não é texto' => [1, 1845, 12, 'deve ser texto'],
            'data com hora em questão sem hora' => [1, 2280, '2026-12-31T10:00', 'data deve ser válida'],
        ];
    }

    #[DataProvider('respostasIncompletas')]
    public function testRespostaComecadaGravaEViraPendencia(int $tipoAcao, int $idQuestao, mixed $valor, string $motivo): void
    {
        $this->assertSame([], $this->real($tipoAcao)->validate([$idQuestao => $valor]), 'a incompleta pode ser gravada');
        $this->assertStringContainsString($motivo, $this->real($tipoAcao)->pendencias([$idQuestao => $valor])[$idQuestao] ?? 'completa');
    }

    public static function respostasIncompletas(): array
    {
        $integrante = ['nome' => 'Ana', 'cpf' => '1', 'vinculo' => 'voluntário', 'categoria_grupo' => 'Música'];

        return [
            'uma das duas declarações da 2.1' => [12, 2242, ['declaracao_integral'], 'pelo menos 2'],
            'uma das duas declarações da 2.3' => [14, 2551, ['declaracao_veracidade_2_3'], 'pelo menos 2'],
            'complemento ainda não escrito' => [1, 2186, 'fe_outros', 'falta o complemento'],
            'complemento vazio' => [1, 2186, ['id' => 'fe_outros', 'complemento' => ' '], 'falta o complemento'],
            'célula obrigatória vazia' => [1, 2654, [['nome' => ''] + $integrante], 'linha 1: '],
            'linha sem a coluna obrigatória' => [1, 2654, [$integrante, ['nome' => 'Beto']], 'linha 2: '],
            'tabela abaixo do mínimo de linhas' => [1, 2654, [], 'pelo menos 1 linha'],
            'CEP pela metade' => [5, 2374, '70068', 'CEP incompleto'],
            'CNPJ pela metade' => [20, 2765, '12.ABC', 'CNPJ incompleto'],
            'CNPJ sem o último dígito' => [20, 2765, '1122233300018', 'CNPJ incompleto'],
        ];
    }

    #[DataProvider('estruturasPublicadas')]
    public function testNenhumTipoOuMascaraPublicadoFicaSemTratamento(string $nome): void
    {
        foreach ((new FormularioEstrutura($this->respostaDaConecta($nome)))->questoes() as $id => $questao) {
            $validator = $this->validator([['somente_leitura' => false] + $questao]);

            foreach (['texto', [array_fill_keys($this->colunas($questao), 'texto')]] as $valor) {
                $motivo = $validator->validate([$id => $valor])[$id] ?? '';

                $this->assertDoesNotMatchRegularExpression('/não suportad|não é reconhecida/', $motivo, "{$nome}: {$questao['nome']}");
            }
        }
    }

    public static function estruturasPublicadas(): array
    {
        $versoes = [1 => 685, 2 => 676, 3 => 672, 4 => 674, 5 => 657, 6 => 675, 8 => 673, 9 => 682, 10 => 683, 12 => 678, 13 => 679, 14 => 680, 15 => 681, 16 => 580, 17 => 677, 20 => 624];

        $publicadas = array_combine(
            array_map(fn(int $tipo) => "tipo {$tipo}", array_keys($versoes)),
            array_map(fn(int $tipo, int $versao) => ["estrutura-tipo-{$tipo}-versao-{$versao}"], array_keys($versoes), $versoes),
        );

        return $publicadas;
    }

    /** @return list<string> */
    private function colunas(array $questao): array
    {
        return array_column(FormularioTabela::daQuestao($questao)->colunas, 'id');
    }

    public function testTipoDeQuestaoDesconhecidoERecusado(): void
    {
        $validator = $this->validator([$this->questao(['tipo_questao' => 'assinatura'])]);

        $this->assertSame([10 => 'tipo de questão não suportado'], $validator->validate([10 => 'x']));
    }

    #[DataProvider('mascarasInventadas')]
    public function testMascaraDesconhecidaERecusadaComONomeDaQuestao(array $trocas): void
    {
        $validator = $this->validator([$this->questao($trocas + ['tipo_questao' => 'texto', 'nome' => 'Telefone'])]);

        $this->assertSame([10 => 'Telefone: a máscara "telefone" não é reconhecida'], $validator->validate([10 => '61']));
    }

    public static function mascarasInventadas(): array
    {
        return ['na questão' => [['mascara' => 'telefone']], 'na configuração' => [['config' => ['padraoValidacao' => 'telefone']]]];
    }

    public function testMascaraNenhumaNaoConfereNada(): void
    {
        $validator = $this->validator([$this->questao(['tipo_questao' => 'texto', 'mascara' => 'nenhum', 'config' => ['padraoValidacao' => 'nenhum']])]);

        $this->assertSame([], $validator->validate([10 => 'qualquer texto']));
    }

    public function testTextoVazioNaoEConferidoPelaMascara(): void
    {
        $validator = $this->validator([$this->questao(['tipo_questao' => 'texto', 'mascara' => 'cep'])]);

        $this->assertSame([10 => 'resposta obrigatória'], $validator->pendencias([10 => '']));
    }

    private function tabelaComColuna(array $coluna): FormularioRespostasValidator
    {
        return $this->validator([$this->questao([
            'tipo_questao' => 'Tabela Dinâmica',
            'config' => ['minRows' => 0, 'columns' => [$coluna + ['key' => 'c', 'label' => 'Coluna', 'type' => 'text']]],
        ])]);
    }

    private const GRUPOS_DA_1_5 = [
        'Contemplados em ampla concorrência',
        'Contemplados em cotas para pessoas negras',
        'Contemplados em cotas para pessoas indígenas',
        'Contemplados em cotas para pessoas com deficiência',
        'Contemplados em cotas para outros grupos',
    ];

    private function contempladosPorGrupo(array $quantidades, array $grupos = self::GRUPOS_DA_1_5): array
    {
        return array_map(fn(string $grupo, mixed $quantidade) => ['grupo' => $grupo, 'quantidade' => $quantidade], $grupos, $quantidades);
    }

    private function da15(): FormularioRespostasValidator
    {
        return new FormularioRespostasValidator($this->respostaDaConecta('estrutura-tipo-5-versao-657'));
    }

    public function testLinhasFixasAceitamAQuantidadeNaOrdemDoFormulario(): void
    {
        $linhas = $this->contempladosPorGrupo([3, 1, 0, 2, 0]);

        $this->assertArrayNotHasKey(2984, $this->da15()->validate([2984 => $linhas]));
        $this->assertArrayNotHasKey(2984, $this->da15()->pendencias([2984 => $linhas]));
    }

    public function testCelulaFixadaAusenteEAceita(): void
    {
        $linhas = array_map(fn(int $quantidade) => ['quantidade' => $quantidade], [3, 1, 0, 2, 0]);

        $this->assertArrayNotHasKey(2984, $this->da15()->validate([2984 => $linhas]));
    }

    public function testLinhaForaDaOrdemDoFormularioEInvalida(): void
    {
        $grupos = self::GRUPOS_DA_1_5;
        [$grupos[0], $grupos[1]] = [$grupos[1], $grupos[0]];

        $this->assertSame('linha 1: a coluna grupo não pode ser alterada', $this->da15()->validate([2984 => $this->contempladosPorGrupo([3, 1, 0, 2, 0], $grupos)])[2984] ?? null);
    }

    public function testGrupoAlteradoEInvalido(): void
    {
        $grupos = self::GRUPOS_DA_1_5;
        $grupos[4] = 'Outro grupo';

        $this->assertArrayHasKey(2984, $this->da15()->validate([2984 => $this->contempladosPorGrupo([3, 1, 0, 2, 0], $grupos)]));
    }

    public function testQuantidadeVaziaPende(): void
    {
        $linhas = $this->contempladosPorGrupo([3, null, 0, 2, 0]);

        $this->assertArrayNotHasKey(2984, $this->da15()->validate([2984 => $linhas]));
        $this->assertArrayHasKey(2984, $this->da15()->pendencias([2984 => $linhas]));
    }

    private function espacoContemplado(array $trocas = []): array
    {
        return [$trocas + [
            'tipo_espaco' => 'Atelier',
            'quantidade' => 1,
            'nome_espaco_equipamento' => 'Espaço',
            'cep' => '70070-000',
            'territorios_prioritarios' => ['Área atingida por desastre natural', 'Assentamento ou acampamento'],
            'porte' => 'Pequeno: até 499 m²',
            'uso_subsidio' => ['Para custear atividades-meio (manutenção do espaço).'],
            'atividade_regular' => 'Sim',
            'data_finalizacao_subsidio' => '2026-12-30',
        ]];
    }

    public function testEspacoComVariasOpcoesDaListaEDataValidaPassa(): void
    {
        $respostas = [3156 => $this->espacoContemplado()];

        $this->assertArrayNotHasKey(3156, $this->da15()->validate($respostas));
        $this->assertArrayNotHasKey(3156, $this->da15()->pendencias($respostas));
    }

    #[DataProvider('celulasInvalidasDoEspaco')]
    public function testCelulaInvalidaDoEspacoERecusada(array $trocas, string $motivo): void
    {
        $this->assertStringEndsWith($motivo, $this->da15()->validate([3156 => $this->espacoContemplado($trocas)])[3156] ?? '');
    }

    public static function celulasInvalidasDoEspaco(): array
    {
        return [
            'opção fora da lista' => [['territorios_prioritarios' => ['Área atingida por desastre natural', 'Outra']], 'opção fora da lista'],
            'várias opções em texto' => [['uso_subsidio' => 'Para custear atividades-meio (manutenção do espaço).'], 'o valor deve ser uma lista de opções'],
            'data inexistente' => [['data_finalizacao_subsidio' => '2026-02-30'], 'formato AAAA-MM-DD'],
            'data em dia/mês/ano' => [['data_finalizacao_subsidio' => '30/12/2026'], 'formato AAAA-MM-DD'],
        ];
    }

    #[DataProvider('celulasVaziasDoEspaco')]
    public function testCelulaObrigatoriaVaziaDoEspacoPende(string $coluna, mixed $vazio): void
    {
        $respostas = [3156 => $this->espacoContemplado([$coluna => $vazio])];

        $this->assertArrayNotHasKey(3156, $this->da15()->validate($respostas));
        $this->assertStringEndsWith('preenchimento obrigatório', $this->da15()->pendencias($respostas)[3156] ?? '');
    }

    public static function celulasVaziasDoEspaco(): array
    {
        return [
            'várias opções' => ['territorios_prioritarios', []],
            'data' => ['data_finalizacao_subsidio', null],
        ];
    }

    private function tabelaDeLinhasFixas(bool $permiteNovasLinhas): FormularioRespostasValidator
    {
        return $this->validator([$this->questao([
            'tipo_questao' => 'tabela',
            'config' => ['tabela' => [
                'minLinhas' => 0,
                'permitirNovasLinhas' => $permiteNovasLinhas,
                'colunas' => [['id' => 'grupo', 'nome' => 'Grupo', 'tipo' => 'text', 'somenteLeitura' => true], ['id' => 'quantidade', 'nome' => 'Quantidade', 'tipo' => 'number']],
                'linhas' => [['celulas' => ['grupo' => ['valor' => 'A', 'fixado' => true], 'quantidade' => ['valor' => null, 'fixado' => false]]]],
            ]],
        ])]);
    }

    public function testLinhaAlemDasDoFormularioSoQuandoElePermite(): void
    {
        $linhas = [['grupo' => 'A', 'quantidade' => 1], ['grupo' => 'B', 'quantidade' => 2]];

        $this->assertSame('a tabela aceita só as linhas do formulário', $this->tabelaDeLinhasFixas(false)->validate([10 => $linhas])[10] ?? null);
        $this->assertArrayNotHasKey(10, $this->tabelaDeLinhasFixas(true)->validate([10 => $linhas]));
    }

    public function testTabelaSemLinhasFixasAceitaQualquerTexto(): void
    {
        $validator = $this->tabelaComColuna([]);

        $this->assertArrayNotHasKey(10, $validator->validate([10 => [['c' => 'qualquer'], ['c' => 'outro']]]));
    }

    #[DataProvider('documentosDeColuna')]
    public function testColunaSoConfereDocumentoOndeHaMascara(?string $mascara, string $documento, string $erro, string $pendencia): void
    {
        $validator = $this->tabelaComColuna(['mask' => $mascara]);

        $this->assertSame($erro, $validator->validate([10 => [['c' => $documento]]])[10] ?? '');
        $this->assertSame($erro ?: $pendencia, $validator->pendencias([10 => [['c' => $documento]]])[10] ?? '');
    }

    public static function documentosDeColuna(): array
    {
        return [
            'sem máscara' => [null, '111', '', ''],
            'cpf certo' => ['cpf', '529.982.247-25', '', ''],
            'cpf errado' => ['cpf', '529.982.247-24', 'linha 1: Coluna: CPF inválido', ''],
            'cpf com letra' => ['cpf', '529A', 'linha 1: Coluna: CPF inválido', ''],
            'cpf pela metade' => ['cpf', '529.982', '', 'linha 1: Coluna: CPF incompleto'],
            'documento com cpf' => ['documento', '52998224725', '', ''],
            'documento com cpf errado' => ['documento', '52998224724', 'linha 1: Coluna: CPF inválido', ''],
            'documento com cnpj alfanumérico' => ['documento', '12ABC34501DE35', '', ''],
            'documento com cnpj errado' => ['documento', '11222333000180', 'linha 1: Coluna: CNPJ inválido', ''],
            'documento pela metade' => ['documento', '5299822', '', 'linha 1: Coluna: CPF ou CNPJ incompleto'],
            'máscara inventada' => ['telefone', '61', 'linha 1: Coluna: a máscara "telefone" não é reconhecida', ''],
        ];
    }

    #[DataProvider('celulasNumericas')]
    public function testColunaNumericaRespeitaOsLimites(array $coluna, mixed $valor, string $erro): void
    {
        $this->assertSame($erro, $this->tabelaComColuna($coluna)->validate([10 => [['c' => $valor]]])[10] ?? '');
    }

    public static function celulasNumericas(): array
    {
        return [
            'no mínimo' => [['type' => 'number', 'min' => 1], 1, ''],
            'abaixo do mínimo' => [['type' => 'number', 'min' => 1], 0, 'linha 1: Coluna: o valor mínimo é 1'],
            'acima do máximo' => [['type' => 'currency', 'max' => 10], 11, 'linha 1: Coluna: o valor máximo é 10'],
            'tipo inventado' => [['type' => 'mapa'], 'x', 'linha 1: Coluna: tipo de coluna não suportado: mapa'],
            'moeda negativa acima do mínimo declarado' => [['type' => 'currency', 'min' => -10], -5, ''],
        ];
    }

    public function testMoedaNegativaValeQuandoOMinimoDeclaradoAPermite(): void
    {
        $validator = $this->validator([$this->questao(['tipo_questao' => 'moeda', 'valor_minimo' => -100])]);

        $this->assertSame([], $validator->validate([10 => -50]));
    }

    public function testColunaSomenteLeituraNaoEConferida(): void
    {
        $validator = $this->tabelaComColuna(['type' => 'number', 'readOnly' => true, 'required' => true]);

        $this->assertSame([], $validator->validate([10 => [['c' => 'texto']]]));
        $this->assertSame([], $validator->pendencias([10 => [[]]]));
    }

    public function testTabelaAcimaDoMaximoDeLinhasERecusada(): void
    {
        foreach ([
            ['tipo_questao' => 'Tabela Dinâmica', 'config' => ['minRows' => 0, 'maxRows' => 1, 'columns' => []]],
            ['tipo_questao' => 'tabela', 'config' => ['tabela' => ['minLinhas' => 0, 'maxLinhas' => 1, 'colunas' => []]]],
        ] as $trocas) {
            $validator = $this->validator([$this->questao($trocas)]);

            $this->assertSame([], $validator->validate([10 => [['a' => 1]]]));
            $this->assertArrayHasKey(10, $validator->validate([10 => [['a' => 1], ['a' => 2]]]));
        }
    }

    public function testColunaDeTabelaRespeitaOsLimitesDeclarados(): void
    {
        $validator = $this->validator([$this->questao(['tipo_questao' => 'tabela', 'config' => ['tabela' => ['minLinhas' => 0, 'colunas' => [
            ['id' => 'nome', 'nome' => 'Nome', 'tipo' => 'text', 'maxCaracteres' => 3],
            ['id' => 'valor', 'nome' => 'Valor', 'tipo' => 'currency', 'valorMinimo' => 5, 'valorMaximo' => 9],
            ['id' => 'total', 'nome' => 'Total', 'tipo' => 'currency', 'somenteLeitura' => true, 'obrigatoria' => true],
        ]]]])]);

        $this->assertSame([], $validator->validate([10 => [['nome' => 'Ana', 'valor' => 5]]]));
        $this->assertSame([10 => 'linha 1: Nome: o texto passa de 3 caracteres'], $validator->validate([10 => [['nome' => 'Anas']]]));
        $this->assertSame([10 => 'linha 1: Valor: o valor mínimo é 5'], $validator->validate([10 => [['valor' => 4]]]));
        $this->assertSame([10 => 'linha 1: Valor: o valor máximo é 9'], $validator->validate([10 => [['valor' => 10]]]));
        $this->assertSame([], $validator->pendencias([10 => [['nome' => 'Ana']]]), 'a somente leitura não é cobrada');
    }

    public function testInvalidaPesaMaisQueIncompletaNaMesmaTabela(): void
    {
        $linhas = [['nome' => ''], ['vinculo' => 'parente']];

        $this->assertStringContainsString('linha 2: Vínculo', $this->real(1)->validate([2654 => $linhas])[2654]);
    }

    public function testLimiteDeMarcacoesERespeitado(): void
    {
        $opcao = ['limiteMarcacoes' => 1, 'itens' => [['id' => 'a', 'label' => 'A'], ['id' => 'b', 'label' => 'B']]];
        $validator = $this->validator([$this->questao(['tipo_questao' => 'checkbox', 'opcao' => $opcao])]);

        $this->assertSame([], $validator->validate([10 => ['a']]));
        $this->assertSame([10 => 'o limite é de 1 marcações'], $validator->validate([10 => ['a', 'b']]));
    }

    public function testComplementoComMascaraEConferido(): void
    {
        $opcao = ['itens' => [['id' => 'a', 'label' => 'A', 'campoComplementar' => ['nome' => 'CEP do local', 'padraoValidacao' => 'cep']]]];
        $validator = $this->validator([$this->questao(['tipo_questao' => 'radio', 'opcao' => $opcao])]);

        $this->assertSame([10 => 'CEP do local: CEP inválido'], $validator->validate([10 => ['id' => 'a', 'complemento' => 'x']]));
    }

    public function testDataComHoraSoNaQuestaoQueADeclara(): void
    {
        $validator = $this->validator([$this->questao(['tipo_questao' => 'data', 'config' => ['comHora' => true]])]);

        $this->assertSame([], $validator->validate([10 => '2026-12-31T10:30']));
        $this->assertSame([], $validator->validate([10 => '2026-12-31']));
        $this->assertArrayHasKey(10, $validator->validate([10 => '2026-12-31T25:00']));
    }

    #[DataProvider('datasNosLimites')]
    public function testDataForaDosLimitesPublicadosERecusada(string $data, array $esperado): void
    {
        $limites = [
            'dataMinima' => '2024-01-01',
            'dataMaxima' => '2030-12-31',
            'regrasValidacao' => [['tipoRegra' => 'DATA_MINIMA', 'valor' => '2024-01-01'], ['tipoRegra' => 'DATA_MAXIMA', 'valor' => '2030-12-31']],
        ];
        $validator = $this->validator([$this->questao(['tipo_questao' => 'data', 'config' => $limites])]);

        $this->assertSame($esperado, $validator->validate([10 => $data]));
        $this->assertSame([], $validator->bloqueios([]));
    }

    public static function datasNosLimites(): array
    {
        return [
            'no limite inferior' => ['2024-01-01', []],
            'no limite superior' => ['2030-12-31', []],
            'um dia antes' => ['2023-12-31', [10 => 'a data deve ser a partir de 01/01/2024']],
            'um dia depois' => ['2031-01-01', [10 => 'a data deve ser até 31/12/2030']],
        ];
    }

    public function testDataComHoraNoUltimoDiaDoLimiteEAceita(): void
    {
        $validator = $this->validator([$this->questao(['tipo_questao' => 'data', 'config' => ['comHora' => true, 'dataMaxima' => '2030-12-31']])]);

        $this->assertSame([], $validator->validate([10 => '2030-12-31T23:59']));
    }

    public function testDataSemLimitesAceitaQualquerAno(): void
    {
        $validator = $this->validator([$this->questao(['tipo_questao' => 'data'])]);

        $this->assertSame([], $validator->validate([10 => '1999-01-01']));
        $this->assertSame([], $validator->validate([10 => '2099-12-31']));
    }

    public function testLimitesDeTextoDaQuestaoValemOMaisRestrito(): void
    {
        $validator = $this->validator([$this->questao(['tipo_questao' => 'textarea', 'valor_minimo' => 2, 'valor_maximo' => 4.0, 'config' => ['limiteCaracteres' => 10]])]);

        $this->assertSame([], $validator->validate([10 => 'abcd']));
        $this->assertSame([], $validator->validate([10 => '']));
        $this->assertSame([10 => 'o texto passa de 4 caracteres'], $validator->validate([10 => 'abcde']));
        $this->assertSame([10 => 'o texto precisa de pelo menos 2 caracteres'], $validator->validate([10 => 'a']));
    }

    public function testMinimoNumericoVemDaQuestaoOuDaConfiguracao(): void
    {
        $validator = $this->validator([$this->questao(['valor_minimo' => 3, 'config' => ['numericoMinimo' => 1.0]])]);

        $this->assertSame([10 => 'o valor mínimo é 3'], $validator->validate([10 => 2]));
    }

    public function testPendenciasCobramDocumentoEIgnoramPlanilha(): void
    {
        $validator = $this->validator([
            $this->questao(),
            $this->questao(['id_questao' => 20, 'tipo_questao' => 'anexo', 'tag' => 'planilha', 'nome' => 'Planilha de resultados']),
            $this->questao(['id_questao' => 21, 'tipo_questao' => 'anexo', 'tag' => 'planilha', 'nome' => 'Planilha/PDF de comissão avaliadora']),
            $this->questao(['id_questao' => 22, 'tipo_questao' => 'múltiplos anexos', 'tag' => 'documentos', 'nome' => 'Documentos', 'requerida' => false]),
            $this->questao(['id_questao' => 23, 'tipo_questao' => 'anexo', 'tag' => 'documentos', 'nome' => 'Documentos', 'somente_leitura' => true]),
            $this->questao(['id_questao' => 16, 'tipo_questao' => 'texto', 'tag' => 'opcional', 'requerida' => false]),
        ]);

        $this->assertSame([10, 21], array_keys($validator->pendencias([])));
        $this->assertSame([21 => 'anexe o documento'], $validator->pendencias([10 => 5]));
        $this->assertSame([], $validator->pendencias([10 => 5, 21 => ['ata.pdf']]));
    }

    public function testComprovanteDispensadoNaoEPendenciaNemDocumentoRequerido(): void
    {
        $config = ['minRows' => 1, 'columns' => [['key' => 'a', 'label' => 'A', 'type' => 'text']]];
        $validator = $this->validator([
            $this->questao(['id_questao' => 30, 'tipo_questao' => 'anexo', 'tag' => 'upload_comissao_avaliadora_2_1', 'nome' => 'Comprovante da comissão']),
            $this->questao(['id_questao' => 31, 'tipo_questao' => 'anexo', 'tag' => 'upload_comissao_avaliadora_2_5', 'nome' => 'Comprovante da comissão']),
            $this->questao(['id_questao' => 32, 'tipo_questao' => 'Tabela Dinâmica', 'tag' => 'tabela_comissao_avaliadora_2_1', 'config' => $config]),
        ]);

        $this->assertEquals([31 => 'anexe o documento', 32 => 'resposta obrigatória'], $validator->pendencias([]));
        $this->assertSame([31], $validator->documentosRequeridos([]));
    }

    public function testPendenciasCobramOMinimoDeLinhasDaTabela(): void
    {
        $config = ['minRows' => 2, 'columns' => [['key' => 'a', 'label' => 'A', 'type' => 'number']]];
        $validator = $this->validator([
            $this->questao(['id_questao' => 15, 'tipo_questao' => 'Tabela Dinâmica', 'tag' => 'categorias', 'config' => $config]),
        ]);

        $this->assertSame([15 => 'preencha pelo menos 2 linha(s)'], $validator->pendencias([15 => [['a' => 1]]]));
        $this->assertSame([], $validator->pendencias([15 => [['a' => 1], ['a' => 2]]]));
        $this->assertSame([15 => 'resposta obrigatória'], $validator->pendencias([]));
    }

    public function testTabelaComMinimoZeroESatisfeitaPelaListaVazia(): void
    {
        $this->assertArrayNotHasKey(2843, $this->real(9)->pendencias([2843 => []]));
        $this->assertSame('resposta obrigatória', $this->real(9)->pendencias([])[2843]);
    }

    public function testDocumentosRequeridosDa23ContamEAPlanilhaNao(): void
    {
        $pendencias = $this->real(14)->pendencias([]);

        $this->assertSame([2547, 2548], array_values(array_intersect([2546, 2547, 2548, 2549], array_keys($pendencias))));
        $this->assertArrayNotHasKey(1979, $this->real(12)->pendencias([]));
    }

    public function testRequeridaInvisivelNaoConta(): void
    {
        $this->assertArrayNotHasKey(1845, $this->real(1)->pendencias([1843 => true]));
        $this->assertSame('resposta obrigatória', $this->real(1)->pendencias([1843 => false])[1845]);
        $this->assertArrayNotHasKey(1845, $this->real(1)->pendencias([1843 => true, 1845 => 12]), 'nem a resposta inválida da invisível conta');
    }

    #[DataProvider('respostasGravadasComoTexto')]
    public function testTextoGravadoEmOutroTipoEPendencia(int $idQuestao, string $motivo): void
    {
        $this->assertStringContainsString($motivo, $this->real(1)->pendencias([$idQuestao => 'texto livre'])[$idQuestao]);
    }

    public static function respostasGravadasComoTexto(): array
    {
        return [
            'radio' => [2186, 'opção fora da lista'],
            'lista de opções' => [1842, 'lista de opções'],
            'tabela' => [2654, 'lista de linhas'],
        ];
    }

    public function testRespostaInvalidaDeQuestaoOpcionalEPendencia(): void
    {
        $validator = $this->validator([$this->questao(['requerida' => false])]);

        $this->assertSame([], $validator->pendencias([]));
        $this->assertSame([], $validator->pendencias([10 => '']), 'vazia é como não respondida');
        $this->assertSame([10 => 'o valor deve ser numérico'], $validator->pendencias([10 => 'abc']));
    }

    public function testListaDeOpcoesVaziaERespostaObrigatoria(): void
    {
        $this->assertSame('resposta obrigatória', $this->real(12)->pendencias([2242 => []])[2242]);
        $this->assertSame('marque pelo menos 2 opções', $this->real(12)->pendencias([2242 => ['declaracao_integral']])[2242]);
    }

    #[DataProvider('questoesQueBloqueiam')]
    public function testOQueOSistemaNaoTrataBloqueia(array $trocas, string $motivo): void
    {
        $validator = $this->validator([$this->questao($trocas + ['requerida' => false])]);

        $this->assertSame([10 => $motivo], $validator->bloqueios([]));
    }

    public static function questoesQueBloqueiam(): array
    {
        $regra = ['tipo' => 'visibilidade', 'efeito' => ['mostrar' => true], 'quando' => ['operador' => 'gt', 'valor' => 1, 'fonteIdQuestaoEtapa' => 1]];
        $complemento = ['id' => 'a', 'label' => 'A', 'campoComplementar' => ['padraoValidacao' => 'telefone']];

        return [
            'tipo' => [['tipo_questao' => 'assinatura'], 'tipo de questão não suportado'],
            'regra' => [['config' => ['regras' => ['itens' => [$regra]]]], 'regra de exibição não suportada'],
            'regra em documento' => [['tipo_questao' => 'anexo', 'config' => ['regras' => ['itens' => [$regra]]]], 'regra de exibição não suportada'],
            'máscara da questão' => [['tipo_questao' => 'texto', 'mascara' => 'telefone'], 'máscara não reconhecida: telefone'],
            'máscara da configuração' => [['tipo_questao' => 'texto', 'config' => ['padraoValidacao' => 'telefone']], 'máscara não reconhecida: telefone'],
            'máscara do complemento' => [['tipo_questao' => 'radio', 'opcao' => ['itens' => [$complemento]]], 'máscara não reconhecida: telefone'],
            'máscara da coluna' => [['tipo_questao' => 'Tabela Dinâmica', 'config' => ['columns' => [['key' => 'a', 'type' => 'text', 'mask' => 'telefone']]]], 'máscara não reconhecida: telefone'],
            'regra de validação' => [['tipo_questao' => 'texto', 'config' => ['regrasValidacao' => [['tipoRegra' => 'CPF_VALIDO', 'valor' => null]]]], 'regra de validação não suportada: CPF_VALIDO'],
            'tipo da coluna' => [['tipo_questao' => 'tabela', 'config' => ['tabela' => ['colunas' => [['id' => 'a', 'tipo' => 'mapa']]]]], 'tipo de coluna não suportado: mapa'],
            'fórmula que não é multiplicação' => [self::tabelaCalculada(['tipo' => 'soma', 'operandos' => [['coluna' => 'vagas'], ['coluna' => 'valor']]]), 'coluna calculada não suportada: Total (só a multiplicação de duas colunas)'],
            'multiplicação de três colunas' => [self::tabelaCalculada(['tipo' => 'multiplicacao', 'operandos' => [['coluna' => 'vagas'], ['coluna' => 'valor'], ['coluna' => 'vagas']]]), 'coluna calculada não suportada: Total (só a multiplicação de duas colunas)'],
            'operando fora da tabela' => [self::tabelaCalculada(['tipo' => 'multiplicacao', 'operandos' => [['coluna' => 'vagas'], ['coluna' => 'preco']]]), 'coluna calculada não suportada: Total (operando que não é coluna da tabela)'],
            'operando que é a própria coluna' => [self::tabelaCalculada(['tipo' => 'multiplicacao', 'operandos' => [['coluna' => 'vagas'], ['coluna' => 'total']]]), 'coluna calculada não suportada: Total (operando que não é coluna da tabela)'],
            'rodapé com outra agregação' => [self::tabelaCalculada(self::MULTIPLICACAO, ['total' => ['tipo' => 'valor', 'agregacao' => 'media']]), 'rodapé da tabela não suportado: total'],
            'rodapé com célula de outro tipo' => [self::tabelaCalculada(self::MULTIPLICACAO, ['total' => ['tipo' => 'formula', 'agregacao' => 'soma']]), 'rodapé da tabela não suportado: total'],
            'rodapé de coluna inexistente' => [self::tabelaCalculada(self::MULTIPLICACAO, ['preco' => ['tipo' => 'valor', 'agregacao' => 'soma']]), 'rodapé da tabela não suportado: preco'],
            'fórmula em texto com coluna inexistente' => [self::dinamicaCalculada('vagas * preco'), 'coluna calculada não suportada: Total (operando que não é coluna da tabela)'],
            'fórmula em texto com outro operador' => [self::dinamicaCalculada('vagas + valor'), 'coluna calculada não suportada: Total (só a multiplicação de duas colunas)'],
            'fórmula que não é texto na dinâmica' => [self::dinamicaCalculada(['tipo' => 'multiplicacao']), 'coluna calculada não suportada: Total (só a multiplicação de duas colunas)'],
        ];
    }

    private static function tabelaCalculada(array $formula, array $rodape = []): array
    {
        return ['tipo_questao' => 'tabela', 'config' => ['tabela' => [
            'colunas' => [
                ['id' => 'nome', 'nome' => 'Nome', 'tipo' => 'text'],
                ['id' => 'vagas', 'nome' => 'Vagas', 'tipo' => 'number'],
                ['id' => 'valor', 'nome' => 'Valor', 'tipo' => 'currency'],
                ['id' => 'total', 'nome' => 'Total', 'tipo' => 'formula', 'formula' => $formula, 'somenteLeitura' => true],
            ],
            'linhaRodape' => ['celulas' => $rodape],
        ]]];
    }

    private static function dinamicaCalculada(mixed $formula): array
    {
        return ['tipo_questao' => 'Tabela Dinâmica', 'config' => ['columns' => [
            ['key' => 'vagas', 'label' => 'Vagas', 'type' => 'number'],
            ['key' => 'valor', 'label' => 'Valor', 'type' => 'currency'],
            ['key' => 'total', 'label' => 'Total', 'type' => 'currency', 'formula' => $formula, 'readOnly' => true],
        ]]];
    }

    #[DataProvider('tabelasCalculadasReconhecidas')]
    public function testColunaCalculadaReconhecidaNaoBloqueia(array $questao): void
    {
        $validator = $this->validator([$this->questao($questao + ['requerida' => false])]);

        $this->assertSame([], $validator->bloqueios([]));
    }

    public static function tabelasCalculadasReconhecidas(): array
    {
        return [
            'multiplicação com rodapé de soma e texto' => [self::tabelaCalculada(self::MULTIPLICACAO, [
                'nome' => ['tipo' => 'texto', 'texto' => 'Total'],
                'vagas' => ['tipo' => 'valor', 'agregacao' => 'soma'],
                'total' => ['tipo' => 'valor', 'agregacao' => 'soma'],
            ])],
            'multiplicação sem rodapé' => [self::tabelaCalculada(self::MULTIPLICACAO)],
            'fórmula em texto na dinâmica' => [self::dinamicaCalculada('vagas * valor')],
            'fórmula em texto sem espaços' => [self::dinamicaCalculada('vagas*valor')],
        ];
    }

    public function testCelulaCalculadaNaoEConferidaNaLinha(): void
    {
        $validator = $this->validator([$this->questao(self::tabelaCalculada(self::MULTIPLICACAO))]);

        $this->assertSame([], $validator->validate([10 => [['nome' => 'Música', 'vagas' => 2, 'valor' => 100, 'total' => 'qualquer']]]));
    }

    public function testQuestaoInvisivelOuSomenteLeituraNaoBloqueia(): void
    {
        $regra = ['tipo' => 'visibilidade', 'efeito' => ['mostrar' => true], 'quando' => ['operador' => 'eq', 'valor' => true, 'fonteIdQuestaoEtapa' => 1]];
        $validator = $this->validator([
            $this->questao(['id_questao' => 1, 'id_questao_etapa' => 1, 'tipo_questao' => 'booleano']),
            $this->questao(['id_questao' => 2, 'tipo_questao' => 'assinatura', 'config' => ['regras' => ['itens' => [$regra]]]]),
            $this->questao(['id_questao' => 3, 'tipo_questao' => 'assinatura', 'somente_leitura' => true]),
        ]);

        $this->assertSame([], $validator->bloqueios([1 => false]));
        $this->assertSame([2], array_keys($validator->bloqueios([1 => true])));
    }

    #[DataProvider('estruturasPublicadas')]
    public function testNenhumaEstruturaPublicadaBloqueia(string $nome): void
    {
        $this->assertSame([], (new FormularioRespostasValidator($this->respostaDaConecta($nome)))->bloqueios([]));
    }
}
