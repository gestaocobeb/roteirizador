<?php

namespace App\Controllers;

use App\Core\Logger;
use App\Helpers\Farol;
use App\Helpers\Importador;
use App\Models\FarolBufferModel;
use App\Models\FarolMapaModel;
use App\Models\FarolRevendaModel;

/**
 * Aba Farol: painel do dia por revenda (substitui a PLANILHA FAROL).
 * Mapas (03.11.49.02) e pedidos do Cora (volumes vendido, roteirizado e buffer)
 * chegam pela importação; as observações são digitadas aqui.
 */
class FarolController extends BaseController
{
    public function index(): void
    {
        $mapas = new FarolMapaModel();
        $buffer = new FarolBufferModel();
        $digitados = new FarolRevendaModel();

        // Clientes de um ou mais mapas (recarga) pedidos na tela:
        // ?revenda=PM&mapas[]=399464&mapas[]=399465&outros=399470 399471
        $mapasPedidos = Farol::numerosDeMapas(array_merge(
            (array) ($this->input('mapas', []) ?: []),
            [(string) $this->input('outros', '')]
        ));
        $revendaPedida = strtoupper((string) $this->input('revenda', ''));

        $farois = [];
        foreach ($this->revendasPermitidas() as $revenda) {
            $roteirizado = $buffer->volumeRoteirizado($revenda);
            $reprogramados = $roteirizado !== null ? $buffer->reprogramados($revenda) : [];

            $dados = $digitados->daRevenda($revenda);
            $farol = Farol::calcular($mapas->daRevenda($revenda), $reprogramados, $roteirizado);

            $farois[$revenda] = Farol::aplicarAjustes($farol, $dados) + [
                'digitados' => $dados,
                'buffer' => $reprogramados,
                'buffer_importado' => $roteirizado !== null,
                'buffer_tipos' => $roteirizado !== null ? $buffer->bufferPorTipo($revenda) : [],
                'produtos_sem_tipo' => $roteirizado !== null ? $buffer->produtosSemTipo($revenda) : [],
                'lista_mapa' => $mapasPedidos && $revendaPedida === $revenda
                    ? $this->listaDosMapas($revenda, $farol['grupos'], $mapasPedidos)
                    : null,
            ];
        }

        $this->view('farol/index', [
            'farois' => $farois,
            'resumo' => Farol::resumo($farois),
            'tipos' => Farol::TIPOS,
            'tiposImportacao' => array_intersect_key(Importador::TIPOS, array_flip(['farol_mapas', 'farol_buffer', 'tipos_produto'])),
            'podeImportarTodas' => count($this->revendasPermitidas()) > 1,
        ]);
    }

    /**
     * Baixa o buffer reprogramado da revenda em CSV para Excel (";" e UTF-8 com BOM),
     * igual à tela: uma linha por cliente, com o volume total, por setor, volume e cliente.
     */
    public function exportarBuffer(string $revenda): void
    {
        $revenda = strtoupper($revenda);

        if (!$this->podeAcessarRevenda($revenda)) {
            $this->voltar('farol', 'danger', 'Revenda não encontrada.');
        }

        $pedidos = (new FarolBufferModel())->reprogramados($revenda);

        // Uma linha por cliente: pedidos duplicados juntados e volume total do cliente.
        $linhas = [['Cliente', 'Nome fantasia', 'Cód. setor', 'Desc. setor', 'Pedidos', 'Volume total (HL)']];
        foreach ($pedidos as $p) {
            $linhas[] = [
                (string) $p['cliente_codigo'],
                self::celula($p['nome_fantasia'] ?? ''),
                (string) ($p['setor_codigo'] ?? ''),
                self::celula($p['setor_descricao'] ?? ''),
                self::celula($p['numero_pedido']),
                self::numeroExcel($p['volume_hl']),
            ];
        }
        $linhas[] = ['Total', '', '', '', '', self::numeroExcel(array_sum(array_column($pedidos, 'volume_hl')))];

        $this->baixarCsv($linhas, 'buffer-reprogramado-' . strtolower($revenda) . '-' . date('Y-m-d') . '.csv');
    }

    /**
     * Baixa em CSV para Excel os clientes de um ou mais mapas (recarga), igual à tela.
     * $mapas: números separados por "-" (ex.: 399464-399465).
     */
    public function exportarMapa(string $revenda, string $mapas): void
    {
        $revenda = strtoupper($revenda);

        if (!$this->podeAcessarRevenda($revenda)) {
            $this->voltar('farol', 'danger', 'Revenda não encontrada.');
        }

        $farol = Farol::calcular((new FarolMapaModel())->daRevenda($revenda), [], null);
        $lista = $this->listaDosMapas($revenda, $farol['grupos'], Farol::numerosDeMapas([$mapas]));
        if (!$lista['mapas']) {
            $this->voltar('farol', 'danger', "Mapa(s) não encontrado(s) no 03.11.49.02 de {$revenda}.");
        }

        $linhas = [['Mapa', 'Placa', 'Cliente', 'Nome fantasia', 'Cód. setor', 'Desc. setor', 'Volume total (HL)', 'Também nos mapas']];
        foreach ($lista['clientes'] as $c) {
            $linhas[] = [
                $c['mapa'],
                $c['placa'],
                (string) $c['cliente_codigo'],
                self::celula($c['nome_fantasia'] ?? ''),
                (string) ($c['setor_codigo'] ?? ''),
                self::celula($c['setor_descricao'] ?? ''),
                self::numeroExcel($c['volume_hl']),
                implode(', ', $c['outros_mapas']),
            ];
        }
        $linhas[] = ['Total', '', '', '', '', '', self::numeroExcel($lista['volume_hl']), ''];

        $this->baixarCsv($linhas, 'mapas-' . implode('-', array_column($lista['mapas'], 'numero')) . '-' . strtolower($revenda) . '.csv');
    }

    /**
     * Clientes dos mapas do 03.11.49.02 (coluna Clientes), juntos e na ordem pedida,
     * com nome, setor e volume do Cora. Cliente em mais de um dos mapas entra uma
     * vez só no total (o volume do Cora é do cliente, não do mapa).
     *
     * @param string[] $numeros
     */
    private function listaDosMapas(string $revenda, array $grupos, array $numeros): array
    {
        $buffer = new FarolBufferModel();
        $lista = [
            'numeros' => $numeros,
            'mapas' => [],
            'nao_encontrados' => [],
            'sem_clientes' => [],
            'clientes' => [],
            'quantidade_clientes' => 0,
            'volume_hl' => 0.0,
        ];

        $volumePorCliente = [];
        foreach ($numeros as $numero) {
            $achado = Farol::localizarMapa($grupos, $numero);
            if (!$achado) {
                $lista['nao_encontrados'][] = $numero;
                continue;
            }

            $codigos = Farol::separarClientes($achado['mapa']['clientes'] ?? '');
            if ($codigos === []) {
                $lista['sem_clientes'][] = $numero;
                continue;
            }

            $placa = (string) $achado['mapa']['placa'];
            $lista['mapas'][] = ['numero' => $numero, 'placa' => $placa, 'tipo' => $achado['tipo']];

            $outros = Farol::outrosMapasDosClientes($grupos, $achado['mapa']);
            foreach ($buffer->clientesDoMapa($revenda, $codigos) as $cliente) {
                $codigo = (int) $cliente['cliente_codigo'];
                $cliente['mapa'] = $numero;
                $cliente['placa'] = $placa;
                $cliente['outros_mapas'] = $outros[$codigo] ?? [];
                $lista['clientes'][] = $cliente;
                $volumePorCliente[$codigo] = (float) $cliente['volume_hl'];
            }
        }

        $lista['quantidade_clientes'] = count($volumePorCliente);
        $lista['volume_hl'] = array_sum($volumePorCliente);

        return $lista;
    }

    /** Texto iniciado por = + - @ seria interpretado como fórmula pelo Excel. */
    private static function celula($valor): string
    {
        return preg_match('/^[=+\-@]/', (string) $valor) ? "'" . $valor : (string) $valor;
    }

    private static function numeroExcel($valor): string
    {
        return number_format((float) $valor, 2, ',', '');
    }

    /**
     * Envia as linhas como CSV para Excel (";" e UTF-8 com BOM).
     */
    private function baixarCsv(array $linhas, string $arquivo): void
    {
        $saida = fopen('php://temp', 'r+');
        fwrite($saida, "\xEF\xBB\xBF");
        foreach ($linhas as $linha) {
            fputcsv($saida, $linha, ';', '"', '');
        }
        rewind($saida);
        $csv = stream_get_contents($saida);
        fclose($saida);

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $arquivo . '"');
        header('Content-Length: ' . strlen($csv));
        echo $csv;
        exit;
    }

    /**
     * Grava as observações de Spot e recarga e o ajuste das quantidades de mapas
     * FF, Spot e recarga (campo vazio = quantidade do 03.11.49.02).
     */
    public function salvar(): void
    {
        $revenda = (string) $this->input('revenda', '');

        if (!$this->podeAcessarRevenda($revenda)) {
            $this->voltar('farol', 'danger', 'Selecione uma revenda válida.');
        }

        $texto = fn (string $campo) => mb_substr(trim((string) $this->input($campo, '')), 0, 150) ?: null;

        $ajustes = [];
        foreach (['ff' => 'mapas_ff', 'spot' => 'mapas_spot', 'recarga' => 'recargas'] as $chave => $campo) {
            $valor = trim((string) $this->input($campo, ''));
            if ($valor !== '' && (!ctype_digit($valor) || (int) $valor > 999)) {
                $this->voltar('farol', 'danger', 'Informe as quantidades de mapas como números inteiros (0 a 999) ou deixe em branco.');
            }
            $ajustes[$chave] = $valor === '' ? null : (int) $valor;
        }

        // Quantidade trocada exige o motivo (fica registrado no card).
        $temAjuste = array_filter($ajustes, fn ($v) => $v !== null) !== [];
        $justificativa = mb_substr(trim((string) $this->input('ajuste_justificativa', '')), 0, 255) ?: null;
        if ($temAjuste && $justificativa === null) {
            $this->voltar('farol', 'danger', "Informe a justificativa do ajuste das quantidades de mapas de {$revenda}.");
        }

        // Os ajustes valem para a entrega dos mapas importados agora.
        $dataEntrega = Farol::calcular((new FarolMapaModel())->daRevenda($revenda), [], null)['data_entrega'];

        (new FarolRevendaModel())->salvar(
            $revenda,
            $texto('observacao_spot'),
            $texto('observacao_recarga'),
            $ajustes,
            $dataEntrega,
            $temAjuste ? $justificativa : null,
            (int) $this->usuario()['id']
        );

        Logger::info("Farol {$revenda}: dados salvos por " . $this->usuario()['email']
            . ' (ajustes FF/Spot/Recarga: ' . implode('/', array_map(fn ($v) => $v ?? 'arquivo', $ajustes)) . ($temAjuste ? '; justificativa: ' . $justificativa : '') . ')');

        $this->voltar('farol', 'success', "Dados do Farol de {$revenda} salvos.");
    }
}
