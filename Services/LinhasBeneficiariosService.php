<?php

namespace AldirBlanc\Services;

use MapasCulturais\i;

/** Linha da planilha de contemplados, conferida pelo que cada coluna do modelo declara. */
class LinhasBeneficiariosService
{
    public const FONTE_FICHA = 'ficha';
    public const FONTE_GESTOR = 'gestor';

    private const OBRIGATORIO = 'obrigatorio';
    private const OBRIGATORIEDADES = [self::OBRIGATORIO, 'condicional', 'opcional', 'nao_informado'];

    private const DOCUMENTOS = ['cpf', 'cnpj'];
    private const MONETARIO = 'monetario';
    private const LISTA = 'lista';
    private const LISTA_MULTIPLA = 'lista_multipla';
    private const TIPOS = [...self::DOCUMENTOS, self::MONETARIO, 'cep', self::LISTA, self::LISTA_MULTIPLA, 'texto', 'a_definir'];

    private const OPCAO_EXCLUSIVA = 'Não pertence';

    private const COLUNA_CNPJ = 'cnpj';
    private const COLUNA_TIPO_AGENTE = 'tipo_agente';
    private const AGENTES_COM_CNPJ = [
        'Microempreendedor individual - MEI',
        'Pessoa Jurídica com fins lucrativos (empresas)',
        'Pessoa Jurídica sem fins lucrativos (OSCs)',
    ];

    /** @param list<array> $colunas do modelo de planilha do edital */
    public function __construct(private readonly array $colunas)
    {
    }

    /**
     * Célula a célula, o que o gestor digitou vence a fonte do de/para.
     *
     * @param array<string, array<string, string>> $equivalencias por coluna, a opção de cada valor da fonte
     * @return array<string, array{valor: mixed, fonte: string}> valor final e de onde ele veio, por coluna
     */
    public function mesclar(array $daFonte, array $override, array $equivalencias = []): array
    {
        $linha = [];

        foreach ($this->colunas as $coluna) {
            $chave = $coluna['coluna'];
            // Célula que o gestor apagou fica apagada: a fonte não volta a preencher o que ele tirou.
            $isDoGestor = array_key_exists($chave, $override);

            $valor = $this->valor($coluna['tipo'], $isDoGestor ? $override[$chave] : $daFonte[$chave] ?? null);

            if (!$isDoGestor) {
                $valor = $this->comEquivalencia($valor, $equivalencias[$chave] ?? []);
            }

            $linha[$chave] = [
                'valor' => $valor,
                'fonte' => $isDoGestor ? self::FONTE_GESTOR : self::FONTE_FICHA,
            ];
        }

        return $linha;
    }

    /** @return array<string, string> motivo por coluna que ainda impede o envio; vazio significa pronta */
    public function pendencias(array $linhaMesclada): array
    {
        $pendencias = [];

        foreach ($this->colunas as $coluna) {
            $valor = $linhaMesclada[$coluna['coluna']]['valor'] ?? null;
            $motivo = $this->isCnpjFaltando($coluna, $valor, $linhaMesclada)
                ? i::__('CNPJ obrigatório para MEI e pessoa jurídica.')
                : $this->pendencia($coluna, $valor);

            if ($motivo !== null) {
                $pendencias[$coluna['coluna']] = $motivo;
            }
        }

        return $pendencias;
    }

    /** @return array<string, string|list<string>> a linha como o contrato a espera: valor cru, sem as colunas vazias */
    public function paraOEnvio(array $linhaMesclada): array
    {
        $envio = [];

        foreach ($this->colunas as $coluna) {
            $valor = $linhaMesclada[$coluna['coluna']]['valor'] ?? null;

            if (is_string($valor) || ($coluna['tipo'] === self::LISTA_MULTIPLA && is_array($valor))) {
                $envio[$coluna['coluna']] = $valor;
            }
        }

        return $envio;
    }

    private function comEquivalencia(mixed $valor, array $equivalencias): mixed
    {
        if (is_string($valor)) {
            return $equivalencias[$valor] ?? $valor;
        }

        return self::isListaDeTextos($valor)
            ? array_map(fn(string $item) => $equivalencias[$item] ?? $item, $valor)
            : $valor;
    }

    private function isCnpjFaltando(array $coluna, mixed $valor, array $linhaMesclada): bool
    {
        return $coluna['coluna'] === self::COLUNA_CNPJ
            && $valor === null
            && in_array($linhaMesclada[self::COLUNA_TIPO_AGENTE]['valor'] ?? null, self::AGENTES_COM_CNPJ, true);
    }

    private function pendencia(array $coluna, mixed $valor): ?string
    {
        if (!in_array($coluna['tipo'], self::TIPOS, true) || !in_array($coluna['obrigatoriedade'], self::OBRIGATORIEDADES, true)) {
            return i::__('O CultBR declara esta coluna de uma forma que o sistema ainda não reconhece.');
        }

        if ($valor === null) {
            return $coluna['obrigatoriedade'] === self::OBRIGATORIO ? i::__('Preenchimento obrigatório.') : null;
        }

        if ($coluna['tipo'] === self::LISTA_MULTIPLA) {
            return $this->motivoDaListaMultipla($valor, $coluna['opcoes'] ?? []);
        }

        if (!is_string($valor)) {
            return i::__('A resposta da ficha traz mais de um valor. Informe um só.');
        }

        return match ($coluna['tipo']) {
            'cpf', 'cnpj', 'cep' => FormularioMascara::confere($coluna['tipo'], $valor)?->motivo,
            self::MONETARIO => $this->motivoDoMonetario($valor),
            self::LISTA => in_array($valor, $coluna['opcoes'] ?? [], true) ? null : i::__('O valor não é uma das opções do CultBR.'),
            default => null,
        };
    }

    private function motivoDaListaMultipla(mixed $valores, array $opcoes): ?string
    {
        return match (true) {
            !self::isListaDeTextos($valores) => i::__('A resposta não é uma lista de opções.'),
            array_diff($valores, $opcoes) !== [] => i::__('O valor não é uma das opções do CultBR.'),
            in_array(self::OPCAO_EXCLUSIVA, $valores, true) && count($valores) > 1 => i::__('"Não pertence" não pode vir junto de outra opção.'),
            default => null,
        };
    }

    private static function isListaDeTextos(mixed $valor): bool
    {
        return is_array($valor) && array_is_list($valor) && array_filter($valor, is_string(...)) === $valor;
    }

    private function motivoDoMonetario(string $valor): ?string
    {
        return match (true) {
            (bool) preg_match('/^\d+\.\d{2}$/', $valor) => null,
            (bool) preg_match('/^-\d+(\.\d{1,2})?$/', $valor) => i::__('O valor em reais não pode ser negativo.'),
            default => i::__('O valor não é um número.'),
        };
    }

    /** Vazio vira null, e o que não é um valor só segue como veio, para pender. */
    private function valor(string $tipo, mixed $bruto): mixed
    {
        if ($tipo === self::LISTA_MULTIPLA) {
            return $this->valores($bruto);
        }

        if ($tipo === self::LISTA && self::isValorUnicoEmLista($bruto)) {
            $bruto = $bruto[0];
        }

        if (is_array($bruto) || is_object($bruto)) {
            return (array) $bruto === [] ? null : $bruto;
        }

        $texto = is_bool($bruto) ? '' : trim((string) $bruto);

        if ($texto === '') {
            return null;
        }

        if (in_array($tipo, self::DOCUMENTOS, true)) {
            return FormularioMascara::semPontuacao($texto);
        }

        return $tipo === self::MONETARIO ? $this->monetario($bruto) ?? $texto : $texto;
    }

    /** Cada valor sem espaços nas pontas e sem os vazios; o que não é texto segue como veio, para pender. */
    private function valores(mixed $bruto): mixed
    {
        $lista = is_array($bruto) || is_object($bruto) ? (array) $bruto : [$bruto];

        if (array_filter($lista, fn(mixed $item) => !is_scalar($item) && $item !== null) !== []) {
            return $bruto;
        }

        $textos = array_values(array_filter(
            array_map(fn(mixed $item) => is_bool($item) ? '' : trim((string) $item), $lista),
            fn(string $item) => $item !== '',
        ));

        return $textos === [] ? null : $textos;
    }

    private static function isValorUnicoEmLista(mixed $bruto): bool
    {
        return is_array($bruto) && array_is_list($bruto) && count($bruto) === 1 && is_scalar($bruto[0]);
    }

    private function monetario(mixed $bruto): ?string
    {
        if (is_int($bruto) || is_float($bruto)) {
            return number_format($bruto, 2, '.', '');
        }

        $texto = trim(str_replace('R$', '', $bruto));

        // "15.000" é quinze mil, e is_numeric o leria como quinze.
        if (preg_match('/^\d{1,3}(\.\d{3})+(,\d{1,2})?$|^\d+,\d{1,2}$/', $texto)) {
            $texto = strtr($texto, ['.' => '', ',' => '.']);
        }

        return preg_match('/^\d+(\.\d{1,2})?$/', $texto) ? number_format((float) $texto, 2, '.', '') : null;
    }
}
