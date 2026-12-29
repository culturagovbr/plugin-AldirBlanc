<?php

namespace AldirBlanc\Services;

/** Tabela do formulário, com as duas formas que o PAR publica lidas do mesmo jeito. */
final class FormularioTabela
{
    private const MIN_LINHAS_PADRAO = 1;
    private const SO_MULTIPLICACAO = 'só a multiplicação de duas colunas';
    private const FORMULA_EM_TEXTO = '/^\s*(\w+)\s*\*\s*(\w+)\s*$/';

    public readonly array $colunas;

    /**
     * @param list<array> $colunas
     * @param array<string, array> $rodape célula do rodapé por id de coluna
     * @param list<array<string, mixed>> $linhasFixas valor das células fixadas, por linha do formulário
     */
    private function __construct(
        array $colunas,
        public readonly int $minLinhas,
        public readonly ?int $maxLinhas,
        public readonly array $rodape = [],
        public readonly array $linhasFixas = [],
        public readonly bool $permiteNovasLinhas = true,
    ) {
        $ids = array_column($colunas, 'id');
        $this->colunas = array_map(fn(array $coluna) => self::comOperandosConferidos($coluna, $ids), $colunas);
    }

    /** Motivo de a tabela não poder ser calculada aqui, ou null quando o cálculo e o rodapé são reconhecidos. */
    public function motivoDoCalculoNaoSuportado(): ?string
    {
        foreach ($this->colunas as $coluna) {
            if ($coluna['formula']['erro'] ?? null) {
                return "coluna calculada não suportada: {$coluna['nome']} ({$coluna['formula']['erro']})";
            }
        }

        $ids = array_column($this->colunas, 'id');

        foreach ($this->rodape as $id => $celula) {
            if (!in_array($id, $ids, true) || !self::isCelulaDeRodapeConhecida($celula)) {
                return "rodapé da tabela não suportado: {$id}";
            }
        }

        return null;
    }

    /** Tabela da questão, `tabela` ou `Tabela Dinâmica`. */
    public static function daQuestao(array $questao): self
    {
        $config = $questao['config'] ?? [];

        return isset($config['tabela']) ? self::simples($config['tabela']) : self::dinamica($config);
    }

    private static function simples(array $tabela): self
    {
        return new self(
            array_map(self::colunaSimples(...), $tabela['colunas'] ?? []),
            (int) ($tabela['minLinhas'] ?? self::MIN_LINHAS_PADRAO),
            isset($tabela['maxLinhas']) ? (int) $tabela['maxLinhas'] : null,
            $tabela['linhaRodape']['celulas'] ?? [],
            self::celulasFixadas($tabela['linhas'] ?? []),
            ($tabela['permitirNovasLinhas'] ?? true) !== false,
        );
    }

    private static function celulasFixadas(array $linhas): array
    {
        return array_map(
            fn(array $linha) => array_map(
                fn(array $celula) => $celula['valor'] ?? null,
                array_filter($linha['celulas'] ?? [], fn(mixed $celula) => is_array($celula) && !empty($celula['fixado'])),
            ),
            array_values(array_filter($linhas, is_array(...))),
        );
    }

    private static function dinamica(array $config): self
    {
        return new self(
            array_map(self::colunaDinamica(...), $config['columns'] ?? []),
            (int) ($config['minRows'] ?? self::MIN_LINHAS_PADRAO),
            isset($config['maxRows']) ? (int) $config['maxRows'] : null,
        );
    }

    private static function colunaSimples(array $coluna): array
    {
        return [
            'id' => $coluna['id'],
            'nome' => $coluna['nome'] ?? $coluna['id'],
            'tipo' => $coluna['tipo'] ?? '',
            'obrigatoria' => !empty($coluna['obrigatoria']),
            'somenteLeitura' => !empty($coluna['somenteLeitura']),
            'opcoes' => $coluna['opcoes'] ?? [],
            'limiteCaracteres' => $coluna['maxCaracteres'] ?? null,
            'minimo' => $coluna['valorMinimo'] ?? null,
            'maximo' => $coluna['valorMaximo'] ?? null,
            'mascara' => $coluna['mascara'] ?? null,
            'formula' => ($coluna['tipo'] ?? '') === 'formula' ? self::formulaSimples($coluna['formula'] ?? null) : null,
        ];
    }

    private static function formulaSimples(mixed $formula): array
    {
        $operandos = array_column(is_array($formula) ? $formula['operandos'] ?? [] : [], 'coluna');

        if (($formula['tipo'] ?? null) !== 'multiplicacao' || count($operandos) !== 2) {
            return ['operandos' => [], 'erro' => self::SO_MULTIPLICACAO];
        }

        return ['operandos' => $operandos, 'erro' => null];
    }

    /** Na dinâmica, `max` conta caracteres na coluna de texto e valor nas numéricas. */
    private static function colunaDinamica(array $coluna): array
    {
        return [
            'id' => $coluna['key'],
            'nome' => $coluna['label'] ?? $coluna['key'],
            'tipo' => $coluna['type'] ?? '',
            'obrigatoria' => !empty($coluna['required']),
            'somenteLeitura' => !empty($coluna['readOnly']),
            'opcoes' => $coluna['dropdownOptions']['values'] ?? [],
            'limiteCaracteres' => $coluna['max'] ?? null,
            'minimo' => $coluna['min'] ?? null,
            'maximo' => $coluna['max'] ?? null,
            'mascara' => $coluna['mask'] ?? null,
            'formula' => isset($coluna['formula']) ? self::formulaEmTexto($coluna['formula']) : null,
        ];
    }

    private static function formulaEmTexto(mixed $formula): array
    {
        if (!is_string($formula) || !preg_match(self::FORMULA_EM_TEXTO, $formula, $operandos)) {
            return ['operandos' => [], 'erro' => self::SO_MULTIPLICACAO];
        }

        return ['operandos' => [$operandos[1], $operandos[2]], 'erro' => null];
    }

    private static function comOperandosConferidos(array $coluna, array $ids): array
    {
        $formula = $coluna['formula'];

        if ($formula === null || $formula['erro'] !== null) {
            return $coluna;
        }

        $outras = array_diff($ids, [$coluna['id']]);
        if (array_diff($formula['operandos'], $outras) !== []) {
            $coluna['formula']['erro'] = 'operando que não é coluna da tabela';
        }

        return $coluna;
    }

    private static function isCelulaDeRodapeConhecida(mixed $celula): bool
    {
        $tipo = $celula['tipo'] ?? null;

        return $tipo === 'texto' || ($tipo === 'valor' && ($celula['agregacao'] ?? null) === 'soma');
    }
}
