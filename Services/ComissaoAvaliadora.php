<?php

namespace AldirBlanc\Services;

use MapasCulturais\App;
use MapasCulturais\Entities\EvaluationMethodConfigurationAgentRelation;
use MapasCulturais\Entities\Opportunity;

/** Tabela da comissão avaliadora: o reflexo dos avaliadores configurados nas fases de seleção do edital. */
final class ComissaoAvaliadora
{
    private const TAG = 'comissao_avaliadora';
    private const TIPOS_DE_TABELA = ['tabela', 'Tabela Dinâmica'];

    private const COLUNAS_DE_NOME = ['nome', 'nome_integrante'];
    private const COLUNAS_DE_CPF = ['cpf', 'cpf_integrante'];
    private const COLUNAS_DE_CATEGORIA = ['categoria_grupo', 'categorias_grupos_avaliadas'];
    private const COLUNA_DE_VINCULO = 'vinculo';

    private const DIGITOS_DO_CPF = 11;

    /** @var array<int, list<array{nome: string, cpf: string, categoria: string}>> por raiz */
    private array $integrantesPorRaiz = [];

    /** Se a questão é a tabela da comissão avaliadora, pela tag do contrato. */
    public static function isComissao(array $questao): bool
    {
        return in_array($questao['tipo_questao'] ?? null, self::TIPOS_DE_TABELA, true)
            && str_contains((string) ($questao['tag'] ?? ''), self::TAG);
    }

    /**
     * Uma linha por integrante configurado; da resposta só se aproveita o vínculo, pelo mesmo CPF.
     * @return list<array<string, ?string>>
     */
    public function linhas(Opportunity $raiz, array $questao, mixed $resposta): array
    {
        $colunas = array_column(FormularioTabela::daQuestao($questao)->colunas, 'id');
        $vinculos = $this->vinculosPorCpf(is_array($resposta) ? $resposta : [], $colunas);

        return array_map(
            fn(array $integrante) => $this->linha($integrante, $colunas, $vinculos[self::digitos($integrante['cpf'])] ?? null),
            $this->integrantes($raiz),
        );
    }

    /**
     * Avaliadores ativos das fases de seleção, cada agente uma vez, com o nome das comissões em que está.
     * @return list<array{nome: string, cpf: string, categoria: string}>
     */
    public function integrantes(Opportunity $raiz): array
    {
        return $this->integrantesPorRaiz[(int) $raiz->id] ??= $this->montaIntegrantes($raiz);
    }

    /** Prestação de informações e execução vêm depois do resultado e não compõem a comissão. */
    private static function isFaseDeSelecao(Opportunity $fase): bool
    {
        return !$fase->isReportingPhase && !$fase->isExecutionPhase;
    }

    private function montaIntegrantes(Opportunity $raiz): array
    {
        $configuracoes = array_values(array_filter(array_map(
            fn(Opportunity $fase) => $fase->evaluationMethodConfiguration,
            array_filter($raiz->allPhases ?? [], fn(Opportunity $fase) => self::isFaseDeSelecao($fase)),
        )));

        if ($configuracoes === []) {
            return [];
        }

        $relacoes = App::i()->repo(EvaluationMethodConfigurationAgentRelation::class)->findBy(
            ['owner' => $configuracoes, 'status' => EvaluationMethodConfigurationAgentRelation::STATUS_ACTIVE],
            ['id' => 'ASC'],
        );

        $porAgente = [];

        foreach ($relacoes as $relacao) {
            $agente = $relacao->agent;
            $porAgente[$agente->id] ??= ['agente' => $agente, 'comissoes' => []];
            $porAgente[$agente->id]['comissoes'][] = (string) $relacao->group;
        }

        // getMetadata: o getter mágico esconde do gestor o metadado privado do avaliador.
        return array_values(array_map(fn(array $item) => [
            'nome' => trim((string) $item['agente']->getMetadata('nomeCompleto')) ?: (string) $item['agente']->name,
            'cpf' => self::cpfFormatado((string) $item['agente']->getMetadata('cpf')),
            'categoria' => implode(', ', array_unique(array_filter($item['comissoes']))),
        ], $porAgente));
    }

    private function linha(array $integrante, array $colunas, ?string $vinculo): array
    {
        $linha = [];

        foreach ($colunas as $coluna) {
            $linha[$coluna] = match (true) {
                in_array($coluna, self::COLUNAS_DE_NOME, true) => $integrante['nome'],
                in_array($coluna, self::COLUNAS_DE_CPF, true) => $integrante['cpf'],
                in_array($coluna, self::COLUNAS_DE_CATEGORIA, true) => $integrante['categoria'],
                $coluna === self::COLUNA_DE_VINCULO => $vinculo,
                default => null,
            };
        }

        return $linha;
    }

    /** @return array<string, string> vínculo por CPF só com dígitos */
    private function vinculosPorCpf(array $linhas, array $colunas): array
    {
        $colunaDoCpf = current(array_intersect(self::COLUNAS_DE_CPF, $colunas));
        $vinculos = [];

        foreach ($linhas as $linha) {
            $vinculo = is_array($linha) ? ($linha[self::COLUNA_DE_VINCULO] ?? null) : null;
            $cpf = $colunaDoCpf === false || !is_array($linha) ? '' : self::digitos((string) ($linha[$colunaDoCpf] ?? ''));

            if ($cpf !== '' && is_string($vinculo) && $vinculo !== '') {
                $vinculos[$cpf] = $vinculo;
            }
        }

        return $vinculos;
    }

    private static function cpfFormatado(string $cpf): string
    {
        $digitos = self::digitos($cpf);

        return strlen($digitos) === self::DIGITOS_DO_CPF
            ? vsprintf('%s.%s.%s-%s', [substr($digitos, 0, 3), substr($digitos, 3, 3), substr($digitos, 6, 3), substr($digitos, 9)])
            : $cpf;
    }

    private static function digitos(string $texto): string
    {
        return preg_replace('/\D/', '', $texto);
    }
}
