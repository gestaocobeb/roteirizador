<?php

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Session;
use App\Helpers\Revenda;
use App\Helpers\VdiConfere;

/**
 * Aba VDI Confere (Logística): compra média do cliente bivisita e % da compra no VDE e no VDI,
 * separada por revenda (os relatórios do Promax não trazem a revenda: ela é escolhida no envio).
 * Lê a rotina 0105070402 (dias de visita do VDE e do VDI) e o 03.02.37 (notas do período).
 * Nada é gravado no banco: a última análise de cada revenda fica na sessão do usuário.
 */
class VdiConfereController extends BaseController
{
    /** Extensões aceitas (o Promax grava .inf) e MIME real esperado. */
    private const EXTENSOES = ['csv', 'inf', 'txt', 'xlsx'];
    private const MIMES = [
        'text/plain', 'text/csv', 'application/csv', 'text/x-csv', 'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream',
    ];

    /** Chave da sessão com a última análise de cada revenda (revenda => resultado). */
    private const SESSAO = 'vdi_confere';

    public function index(): void
    {
        $permitidas = $this->revendasPermitidas();
        $analises = array_intersect_key((array) Session::get(self::SESSAO, []), array_flip($permitidas));

        // Revenda em exibição: ?revenda=, ou a do menu, ou a primeira analisada.
        $pedida = (string) $this->input('revenda', '');
        $revenda = isset($analises[$pedida]) ? $pedida
            : (isset($analises[(string) $this->revendaSelecionada()]) ? (string) $this->revendaSelecionada() : (array_key_first($analises) ?? null));

        $this->view('vdi-confere/index', [
            'resultado' => $revenda !== null ? $analises[$revenda] : null,
            'revendaResultado' => $revenda,
            'analises' => $analises,
            'revendas' => $permitidas,
            'revendaForm' => Revenda::valida($this->revendaSelecionada()) ? $this->revendaSelecionada() : ($permitidas[0] ?? null),
            'grupos' => VdiConfere::GRUPOS,
        ]);
    }

    public function analisar(): void
    {
        set_time_limit(600);
        ini_set('memory_limit', '1024M');

        $revenda = (string) $this->input('revenda', '');
        if (!$this->podeAcessarRevenda($revenda)) {
            $this->voltar('vdi-confere', 'danger', 'Escolha a revenda dos relatórios.');
        }

        $visitas = $this->arquivoValido('visitas', 'a rotina 0105070402 (dias de visita)');
        $notas = $this->arquivoValido('notas', 'o 03.02.37 (notas do período)');

        try {
            $check = new VdiConfere();
            $check->lerVisitas($visitas['caminho'], $visitas['extensao']);
            $check->lerNotas($notas['caminho'], $notas['extensao']);
            $resultado = $check->analisar();
        } catch (\RuntimeException $e) {
            $this->voltar('vdi-confere', 'danger', "{$revenda}: " . $e->getMessage());
        } catch (\Throwable $e) {
            Logger::error("VDI Confere {$revenda}: falha na análise: " . $e->getMessage());
            $this->voltar('vdi-confere', 'danger', "{$revenda}: não foi possível processar os arquivos. Confira se são os relatórios corretos.");
        }

        // O navegador envia só os clientes bivisita: os totais da rotina vêm contados por ele.
        foreach (['clientes_lidos', 'clientes_com_visita'] as $campo) {
            $valor = (string) $this->input($campo, '');
            if (ctype_digit($valor)) {
                $resultado[$campo] = max((int) $valor, $resultado[$campo]);
            }
        }

        if ($resultado['clientes_bivisita'] === 0) {
            $this->voltar('vdi-confere', 'warning', "{$revenda}: nenhum cliente bivisita na rotina 0105070402 ({$resultado['clientes_lidos']} clientes lidos). Confira se os arquivos são da revenda {$revenda}.");
        }

        Logger::info(sprintf(
            'VDI Confere %s por %s: %d clientes bivisita, %d pedidos.',
            $revenda,
            $this->usuario()['email'] ?? '?',
            $resultado['clientes_bivisita'],
            $resultado['pedidos']
        ));

        // Guarda a análise da revenda (as das outras revendas continuam).
        $resultado['analisado_em'] = date('Y-m-d H:i:s');
        $analises = (array) Session::get(self::SESSAO, []);
        $analises[$revenda] = $resultado;
        ksort($analises);
        Session::set(self::SESSAO, $analises);

        $this->voltar('vdi-confere?revenda=' . $revenda, 'success', "VDI Confere de {$revenda} ({$resultado['clientes_bivisita']} clientes bivisita).");
    }

    /**
     * Limpa a análise guardada de uma revenda.
     */
    public function limpar(): void
    {
        $revenda = (string) $this->input('revenda', '');
        $analises = (array) Session::get(self::SESSAO, []);
        unset($analises[$revenda]);
        Session::set(self::SESSAO, $analises);

        $this->voltar('vdi-confere', 'success', "Análise de {$revenda} removida.");
    }

    /**
     * @return array{caminho: string, extensao: string}
     */
    private function arquivoValido(string $campo, string $descricao): array
    {
        $arquivo = $_FILES[$campo] ?? null;

        if (!$arquivo || $arquivo['error'] === UPLOAD_ERR_NO_FILE) {
            $this->voltar('vdi-confere', 'danger', "Envie {$descricao}.");
        }

        $nome = basename((string) $arquivo['name']);
        if ($arquivo['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($arquivo['tmp_name'])) {
            $this->voltar('vdi-confere', 'danger', "Não foi possível receber o arquivo {$nome}. Se for maior que o limite do servidor (upload_max_filesize), exporte em .xlsx ou um período menor.");
        }

        $extensao = strtolower(pathinfo($nome, PATHINFO_EXTENSION));
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($arquivo['tmp_name']);
        if (!in_array($extensao, self::EXTENSOES, true) || !in_array($mime, self::MIMES, true)) {
            Logger::warning("VDI Confere: upload recusado {$nome} com MIME {$mime}");
            $this->voltar('vdi-confere', 'danger', "O arquivo {$nome} não é um relatório válido (.csv, .inf ou .xlsx).");
        }

        return ['caminho' => $arquivo['tmp_name'], 'extensao' => $extensao === 'xlsx' ? 'xlsx' : 'csv'];
    }
}
