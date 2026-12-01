<?php

namespace App\Helpers;

use DateTimeImmutable;
use RuntimeException;

/**
 * VDI Confere: quanto o cliente bivisita compra e quanto disso vem da visita do VDE e da do VDI.
 *
 * Entradas (nada é gravado no banco):
 * - Rotina 0105070402 do Promax (PY050094): dias de visita do VDE e do VDI de cada cliente.
 * - Histórico de notas 03.02.37: pedidos do período, com a data de captura.
 *
 * Regras:
 * 1. Dias de visita = dias do VDE + dias do VDI (SEG a SAB; "DOM/" é o Promax sem visita).
 *    Bivisita = 2 ou mais dias diferentes.
 * 2. Pedido = notas com status "A" juntadas pelo Nr. Pedido (valor somado).
 * 3. Visita do pedido pela entrega (Emissão da nota): a entrega é no dia útil seguinte à visita
 *    (SEG → TER, TER → QUA, QUA → QUI, QUI → SEX, SEX → SEG). Na ordem:
 *    a) entrega no dia certo de uma visita do cliente;
 *    b) buffer: entregue 1 dia útil depois do certo (ex.: visita SEG entregue na QUA);
 *    c) atraso maior: o dia da captura é um dia de visita do cliente;
 *    d) fora da regra: visita mais recente até o dia da captura.
 * 4. Compra média por semana = valor do período ÷ semanas do período.
 * 5. % VDE / % VDI = parte do valor que veio dos dias de visita do VDE / do VDI
 *    (dia visitado pelos dois conta à parte, em "VDE+VDI").
 */
class VdiConfere
{
    public const DIAS = ['SEG' => 1, 'TER' => 2, 'QUA' => 3, 'QUI' => 4, 'SEX' => 5, 'SAB' => 6];
    public const NOMES_DIAS = [1 => 'SEG', 2 => 'TER', 3 => 'QUA', 4 => 'QUI', 5 => 'SEX', 6 => 'SAB', 7 => 'DOM'];

    public const MAIS_VDE = 'mais_vde';
    public const MAIS_VDI = 'mais_vdi';
    public const IGUAL = 'igual';
    public const SEM_COMPRA = 'sem_compra';

    /** Dia da entrega => dia da visita que a gerou (entrega no dia útil seguinte à visita). */
    public const VISITA_POR_ENTREGA = [2 => 1, 3 => 2, 4 => 3, 5 => 4, 1 => 5];

    /** Dia útil anterior (SEG volta para SEX; SAB e DOM também). */
    private const DIA_UTIL_ANTERIOR = [1 => 5, 2 => 1, 3 => 2, 4 => 3, 5 => 4, 6 => 5, 7 => 5];

    /** Como o pedido foi ligado à visita. */
    public const NO_DIA = 'no_dia';
    public const BUFFER = 'buffer';
    public const ATRASADO = 'atrasado';
    public const FORA = 'fora';

    public const ENCAIXES = [
        self::NO_DIA => 'Entregue no dia',
        self::BUFFER => 'Buffer (+1 dia útil)',
        self::ATRASADO => 'Atraso maior',
        self::FORA => 'Fora da regra',
    ];

    /** Onde o cliente compra mais (em R$). */
    public const GRUPOS = [
        self::MAIS_VDE => 'Compra mais no VDE',
        self::MAIS_VDI => 'Compra mais no VDI',
        self::IGUAL => 'Empate / só dia VDE+VDI',
        self::SEM_COMPRA => 'Sem compra',
    ];

    /** Status da nota no 03.02.37 que conta como venda (C = cancelada, D/E = denegada/outros). */
    private const STATUS_VALIDO = 'A';

    /** @var array<int, array> código => dados do cliente bivisita */
    private array $clientes = [];

    private int $clientesLidos = 0;
    private int $clientesComVisita = 0;

    /** @var array<int, array<string, array>> código => nº do pedido => [data, origem, valor] */
    private array $pedidos = [];

    /** Pedidos dos clientes bivisita por forma de ligação à visita (no dia, buffer...). */
    private array $encaixes = [self::NO_DIA => 0, self::BUFFER => 0, self::ATRASADO => 0, self::FORA => 0];

    private ?string $primeiraData = null;
    private ?string $ultimaData = null;
    private int $notasLidas = 0;

    /**
     * Lê a rotina 0105070402 e guarda os clientes bivisita.
     */
    public function lerVisitas(string $caminho, string $extensao): void
    {
        [$colunas, $linhas] = $this->abrir($caminho, $extensao, [
            'codigo' => 'cod pdv',
            'nome' => 'nome fantasia',
            'razao' => 'razao social',
            'status' => 'status do pdv',
            'setor_vde' => 'setor vde',
            'dia_vde' => 'dia de visita do vde',
            'setor_vdi' => 'setor vdi',
            'dia_vdi' => 'dia de visita do vdi',
        ], ['codigo', 'dia_vde', 'dia_vdi'], 'da rotina 0105070402');

        foreach ($linhas as $linha) {
            $codigo = (int) preg_replace('/\D/', '', $linha[$colunas['codigo']] ?? '');
            if ($codigo <= 0) {
                continue;
            }
            $this->clientesLidos++;

            $vde = self::dias($linha[$colunas['dia_vde']] ?? '');
            $vdi = self::dias($linha[$colunas['dia_vdi']] ?? '');
            if ($vde || $vdi) {
                $this->clientesComVisita++;
            }

            // Dia => quem visita (VDE, VDI ou os dois).
            $visitas = [];
            foreach ($vde as $d) {
                $visitas[$d][] = 'VDE';
            }
            foreach ($vdi as $d) {
                $visitas[$d][] = 'VDI';
            }
            if (count($visitas) < 2) {
                continue;
            }
            ksort($visitas);

            $texto = fn (string $chave) => isset($colunas[$chave]) ? trim((string) ($linha[$colunas[$chave]] ?? '')) : '';
            $this->clientes[$codigo] = [
                'codigo' => $codigo,
                'nome' => $texto('nome') ?: $texto('razao'),
                'status' => $texto('status'),
                'setor_vde' => $texto('setor_vde'),
                'setor_vdi' => $texto('setor_vdi'),
                'visitas' => array_map(fn ($quem) => implode('+', $quem), $visitas),
            ];
        }
    }

    /**
     * Lê o 03.02.37 e junta as notas válidas por pedido, só dos clientes bivisita.
     */
    public function lerNotas(string $caminho, string $extensao): void
    {
        if ($this->clientes === []) {
            return;
        }

        [$colunas, $linhas] = $this->abrir($caminho, $extensao, [
            'cliente' => 'cliente',
            'status' => 'status',
            'pedido' => 'nr pedido',
            'nota' => 'nota',
            'captura' => 'data captura pedido',
            'operacao' => 'dt operacao',
            'emissao' => 'emissao',
            'origem' => 'origem do pedido',
            'total' => 'total',
        ], ['cliente', 'status', 'total'], 'do 03.02.37');

        if (!isset($colunas['captura']) && !isset($colunas['operacao'])) {
            throw new RuntimeException('O 03.02.37 não tem a coluna "Data Captura Pedido" nem "Dt. Operacao".');
        }

        foreach ($linhas as $linha) {
            $codigo = (int) preg_replace('/\D/', '', $linha[$colunas['cliente']] ?? '');
            if (!isset($this->clientes[$codigo]) || strtoupper(trim($linha[$colunas['status']] ?? '')) !== self::STATUS_VALIDO) {
                continue;
            }

            $data = self::data($linha[$colunas['captura'] ?? -1] ?? '') ?? self::data($linha[$colunas['operacao'] ?? -1] ?? '');
            $entrega = self::data($linha[$colunas['emissao'] ?? -1] ?? '');
            if ($data === null && $entrega === null) {
                continue;
            }
            $data ??= $entrega;
            $this->notasLidas++;

            $pedido = trim($linha[$colunas['pedido'] ?? -1] ?? '') ?: ('nota-' . trim($linha[$colunas['nota'] ?? -1] ?? ''));
            $valor = self::numero($linha[$colunas['total']] ?? '');

            if (!isset($this->pedidos[$codigo][$pedido])) {
                $this->pedidos[$codigo][$pedido] = [
                    'data' => $data,
                    'entrega' => $entrega,
                    'origem' => trim($linha[$colunas['origem'] ?? -1] ?? ''),
                    'valor' => 0.0,
                ];
            }
            $this->pedidos[$codigo][$pedido]['valor'] += $valor;

            if ($this->primeiraData === null || $data < $this->primeiraData) {
                $this->primeiraData = $data;
            }
            if ($this->ultimaData === null || $data > $this->ultimaData) {
                $this->ultimaData = $data;
            }
        }
    }

    /**
     * Por cliente: compra média por semana e quanto da compra (em R$) veio da visita do VDE e da do VDI.
     * Dia visitado pelos dois (VDE+VDI) fica numa coluna própria.
     */
    public function analisar(): array
    {
        $semanas = $this->semanasDoPeriodo();
        $linhas = [];
        $contagem = array_fill_keys(array_keys(self::GRUPOS), 0);

        foreach ($this->clientes as $codigo => $cliente) {
            $dias = array_keys($cliente['visitas']);
            $valor = ['VDE' => 0.0, 'VDI' => 0.0, 'VDE+VDI' => 0.0];
            $pedidosPor = ['VDE' => 0, 'VDI' => 0, 'VDE+VDI' => 0];
            $buffer = 0;

            foreach ($this->pedidos[$codigo] ?? [] as $pedido) {
                [$d, $encaixe] = self::visitaDoPedido($dias, $pedido['data'], $pedido['entrega']);
                $this->encaixes[$encaixe]++;
                $buffer += $encaixe === self::BUFFER ? 1 : 0;
                $quem = $cliente['visitas'][$d];
                $valor[$quem] += $pedido['valor'];
                $pedidosPor[$quem]++;
            }

            $totalValor = array_sum($valor);
            $totalPedidos = array_sum($pedidosPor);
            $pct = fn (string $quem) => $totalValor > 0 ? $valor[$quem] / $totalValor * 100 : 0.0;

            if ($totalPedidos === 0) {
                $grupo = self::SEM_COMPRA;
            } elseif ($valor['VDE'] > $valor['VDI']) {
                $grupo = self::MAIS_VDE;
            } elseif ($valor['VDI'] > $valor['VDE']) {
                $grupo = self::MAIS_VDI;
            } else {
                $grupo = self::IGUAL;
            }
            $contagem[$grupo]++;

            $diasDe = fn (string $quem) => implode('/', array_map(
                fn ($d) => self::NOMES_DIAS[$d],
                array_keys(array_filter($cliente['visitas'], fn ($q) => str_contains($q, $quem)))
            ));

            $linhas[] = $cliente + [
                'dias_vde' => $diasDe('VDE'),
                'dias_vdi' => $diasDe('VDI'),
                'total_pedidos' => $totalPedidos,
                'total_valor' => $totalValor,
                'media_semana' => $semanas > 0 ? $totalValor / $semanas : 0.0,
                'pedidos_semana' => $semanas > 0 ? $totalPedidos / $semanas : 0.0,
                'ticket_medio' => $totalPedidos > 0 ? $totalValor / $totalPedidos : 0.0,
                'pct_vde' => $pct('VDE'),
                'pct_vdi' => $pct('VDI'),
                'pct_ambos' => $pct('VDE+VDI'),
                'valor_vde' => $valor['VDE'],
                'valor_vdi' => $valor['VDI'],
                'valor_ambos' => $valor['VDE+VDI'],
                'pedidos_vde' => $pedidosPor['VDE'],
                'pedidos_vdi' => $pedidosPor['VDI'],
                'pedidos_ambos' => $pedidosPor['VDE+VDI'],
                'buffer' => $buffer,
                'grupo' => $grupo,
            ];
        }

        // Quem mais compra primeiro.
        usort($linhas, fn ($a, $b) => [$b['media_semana'], $a['codigo']] <=> [$a['media_semana'], $b['codigo']]);

        return [
            'linhas' => $linhas,
            'contagem' => $contagem,
            'tem_ambos' => array_sum(array_column($linhas, 'pedidos_ambos')) > 0,
            'clientes_lidos' => $this->clientesLidos,
            'clientes_com_visita' => $this->clientesComVisita,
            'clientes_bivisita' => count($this->clientes),
            'notas_lidas' => $this->notasLidas,
            'pedidos' => array_sum(array_map('count', $this->pedidos)),
            'encaixes' => $this->encaixes,
            'periodo' => [$this->primeiraData, $this->ultimaData],
            'semanas' => $semanas,
        ];
    }

    /**
     * Visita (dia 1..6) que gerou o pedido e como foi ligada (NO_DIA, BUFFER, ATRASADO, FORA).
     *
     * @param int[]       $dias     Dias de visita do cliente
     * @param string      $captura  Data de captura do pedido (Y-m-d)
     * @param string|null $entrega  Data da entrega = Emissão da nota (Y-m-d)
     * @return array{0: int, 1: string}
     */
    public static function visitaDoPedido(array $dias, string $captura, ?string $entrega): array
    {
        if ($entrega !== null) {
            $diaEntrega = self::diaSemana($entrega);

            // a) Entregue no dia útil seguinte à visita.
            $visita = self::VISITA_POR_ENTREGA[$diaEntrega] ?? null;
            if ($visita !== null && in_array($visita, $dias, true)) {
                return [$visita, self::NO_DIA];
            }

            // b) Buffer: entregue 1 dia útil depois do programado.
            $visita = self::VISITA_POR_ENTREGA[self::DIA_UTIL_ANTERIOR[$diaEntrega]] ?? null;
            if ($visita !== null && in_array($visita, $dias, true)) {
                return [$visita, self::BUFFER];
            }
        }

        // c) Atraso maior: capturado num dia de visita do cliente.
        $diaCaptura = self::diaSemana($captura);
        if (in_array($diaCaptura, $dias, true)) {
            return [$diaCaptura, $entrega !== null ? self::ATRASADO : self::NO_DIA];
        }

        // d) Fora da regra: visita mais recente até o dia da captura.
        $escolhido = $dias[0];
        $menor = 8;
        foreach ($dias as $d) {
            $distancia = ($diaCaptura - $d + 7) % 7;
            if ($distancia < $menor) {
                $menor = $distancia;
                $escolhido = $d;
            }
        }

        return [$escolhido, self::FORA];
    }

    /** 1 = segunda ... 7 = domingo. */
    private static function diaSemana(string $data): int
    {
        return (int) (new DateTimeImmutable($data))->format('N');
    }

    /** "QUA/SEX/" => [3, 5] (DOM e textos desconhecidos são ignorados). */
    public static function dias(string $texto): array
    {
        $dias = [];
        foreach (explode('/', strtoupper($texto)) as $parte) {
            $d = self::DIAS[trim($parte)] ?? null;
            if ($d) {
                $dias[$d] = $d;
            }
        }

        return array_values($dias);
    }

    private function semanasDoPeriodo(): int
    {
        if ($this->primeiraData === null) {
            return 0;
        }
        $dias = (new DateTimeImmutable($this->primeiraData))->diff(new DateTimeImmutable($this->ultimaData))->days;

        return max(1, (int) ceil(($dias + 1) / 7));
    }

    /** "29/05/2026" => "2026-05-29". */
    private static function data(string $valor): ?string
    {
        $valor = trim($valor);
        // Datas vazias do Promax ("01/01/0001", "00/00/0000") são descartadas.
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})#', $valor, $m)) {
            return (int) $m[3] >= 2000 && checkdate((int) $m[2], (int) $m[1], (int) $m[3]) ? "{$m[3]}-{$m[2]}-{$m[1]}" : null;
        }
        if (preg_match('#^(\d{4})-(\d{2})-(\d{2})#', $valor, $m)) {
            return (int) $m[1] >= 2000 ? "{$m[1]}-{$m[2]}-{$m[3]}" : null;
        }
        // Data como número de série do Excel (.xlsx).
        if (is_numeric($valor) && (float) $valor > 20000) {
            return (new DateTimeImmutable('1899-12-30'))->modify('+' . (int) $valor . ' days')->format('Y-m-d');
        }

        return null;
    }

    /** "1.318,00" => 1318.0; "191.69" => 191.69. */
    private static function numero(string $valor): float
    {
        $valor = trim($valor);
        if (str_contains($valor, ',')) {
            $valor = str_replace(['.', ','], ['', '.'], $valor);
        }

        return (float) $valor;
    }

    /**
     * Localiza o cabeçalho (nas primeiras linhas) e devolve [coluna => índice, gerador das linhas seguintes].
     */
    private function abrir(string $caminho, string $extensao, array $campos, array $obrigatorios, string $relatorio): array
    {
        $linhas = PlanilhaLeitor::linhas($caminho, $extensao);
        $colunas = null;

        foreach ($linhas as $i => $linha) {
            $normalizados = array_map(fn ($v) => Importador::normalizar((string) $v), $linha);
            $achadas = [];
            foreach ($campos as $campo => $cabecalho) {
                $indice = array_search($cabecalho, $normalizados, true);
                if ($indice !== false) {
                    $achadas[$campo] = $indice;
                }
            }
            if (array_diff($obrigatorios, array_keys($achadas)) === []) {
                $colunas = $achadas;
                break;
            }
            if ($i >= 30) {
                break;
            }
        }

        if ($colunas === null) {
            throw new RuntimeException("Cabeçalho {$relatorio} não encontrado. Confira se o arquivo é o relatório certo.");
        }

        // O gerador continua da linha seguinte ao cabeçalho.
        $linhas->next();

        return [$colunas, self::restante($linhas)];
    }

    private static function restante(\Generator $linhas): \Generator
    {
        while ($linhas->valid()) {
            yield $linhas->current();
            $linhas->next();
        }
    }
}
