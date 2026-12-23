<?php

namespace App\Controllers;

use App\Core\Logger;
use App\Helpers\OtifArquivos;
use App\Helpers\Revenda;
use App\Models\OtifConfigModel;
use App\Models\OtifExpurgoModel;

/**
 * Aba OTIF (Logística): On Time, In Full e OTIF por visita e por SKU, rankings,
 * motivos, clusters de clientes e RMD, a partir do consulta-pedidos do Promax.
 * O painel roda no navegador (public/assets/js/otif.js) dentro de um iframe, para
 * não misturar o CSS dele com o Bootstrap do sistema. Este Controller entrega a
 * página, lista/entrega/recebe os relatórios (storage/otif) e guarda as metas e os
 * expurgos (cliente + dia fora do resultado, só o administrador grava).
 */
class OtifController extends BaseController
{
    private const CHAVE_METAS = 'metas';

    /** Tela da aba: menu do sistema + painel em iframe. */
    public function index(): void
    {
        $this->view('otif/index', []);
    }

    /** Página do painel (sem o layout do sistema), aberta dentro do iframe. */
    public function painel(): void
    {
        $configuracao = [
            'arquivos' => base_url('otif/arquivos'),
            'base' => base_url('otif/base'),
            'arquivo' => base_url('otif/arquivo'),
            'rmd' => base_url('otif/rmd'),
            'metas' => base_url('otif/metas'),
            'importar' => base_url('otif/importar'),
            'expurgos' => base_url('otif/expurgos'),
            'removerExpurgo' => base_url('otif/expurgos/remover'),
            'admin' => $this->perfil() === 'admin',
            // Revendas do usuário, com o "Cód. unidade venda" do consulta-pedidos.
            'revendas' => array_map(fn ($sigla) => [
                'sigla' => $sigla,
                'nome' => Revenda::nome($sigla),
                'unidade' => Revenda::REVENDAS[$sigla]['unidade_venda'],
            ], array_values($this->revendasPermitidas())),
            'csrf' => csrf_token(),
        ];

        // Página própria: o painel tem HTML e CSS próprios (ver comentário da classe).
        require dirname(__DIR__) . '/Views/otif/painel.php';
    }

    /**
     * Todos os consulta-pedidos somados numa base compacta (só as colunas do painel, em gzip),
     * refeita apenas quando um relatório entra ou sai da pasta. Usuário de uma revenda
     * recebe só as linhas das unidades dele.
     */
    public function base(): void
    {
        // A montagem pode levar alguns segundos: não segura a sessão das outras abas.
        session_write_close();

        try {
            $caminho = OtifArquivos::base($this->unidadesRestritas());
        } catch (\RuntimeException $e) {
            $this->json(['erro' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Logger::error('OTIF: falha ao montar a base dos relatórios: ' . $e->getMessage());
            $this->json(['erro' => 'Não foi possível ler os relatórios.'], 500);
        }

        OtifArquivos::enviarBase($caminho);
        exit;
    }

    public function arquivos(): void
    {
        $this->json(OtifArquivos::listar('pedidos'));
    }

    /** RMD não tem como ser separado por revenda aqui: só para quem vê todas. */
    public function rmd(): void
    {
        $this->json($this->unidadesRestritas() === null ? OtifArquivos::listar('rmd') : []);
    }

    public function arquivo(): void
    {
        $caminho = OtifArquivos::caminho((string) $this->input('nome', ''));
        $restritas = $this->unidadesRestritas();

        if ($caminho === null || ($restritas !== null && OtifArquivos::ehRmd($caminho))) {
            $this->json(['erro' => 'arquivo não encontrado'], 404);
        }

        set_time_limit(600);
        OtifArquivos::enviar($caminho, $restritas);
        exit;
    }

    public function metas(): void
    {
        $json = (new OtifConfigModel())->ler(self::CHAVE_METAS);

        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        // Sem metas gravadas ainda: usa as do painel antigo (storage/otif/metas-inicial.json), se houver.
        $inicial = OtifArquivos::pasta() . '/metas-inicial.json';
        echo $json ?? (is_file($inicial) ? (string) file_get_contents($inicial) : '{}');
        exit;
    }

    public function salvarMetas(): void
    {
        $corpo = (string) file_get_contents('php://input');
        $dados = json_decode($corpo, true);

        if (!is_array($dados) || !isset($dados['padrao']) || strlen($corpo) > 200000) {
            $this->json(['erro' => 'conteúdo inválido'], 422);
        }

        (new OtifConfigModel())->gravar(self::CHAVE_METAS, json_encode($dados, JSON_UNESCAPED_UNICODE), (int) $this->usuario()['id']);
        $this->json(['ok' => true]);
    }

    /** Expurgos das revendas do usuário, com o "Cód. unidade venda" de cada um. */
    public function expurgos(): void
    {
        $lista = (new OtifExpurgoModel())->dasRevendas($this->revendasPermitidas());
        foreach ($lista as &$expurgo) {
            $expurgo['unidade'] = Revenda::REVENDAS[$expurgo['revenda']]['unidade_venda'] ?? null;
        }
        unset($expurgo);

        $this->json($lista);
    }

    /** Grava um expurgo (só administrador; rota com AdminMiddleware). Corpo JSON. */
    public function salvarExpurgo(): void
    {
        $dados = json_decode((string) file_get_contents('php://input'), true);
        $dados = is_array($dados) ? $dados : [];

        $revenda = strtoupper(trim((string) ($dados['revenda'] ?? '')));
        $cliente = trim((string) ($dados['cliente'] ?? ''));
        $data = trim((string) ($dados['data'] ?? ''));
        $motivo = trim((string) ($dados['motivo'] ?? ''));
        $dia = \DateTime::createFromFormat('!Y-m-d', $data);

        if (!$this->podeAcessarRevenda($revenda)) {
            $this->json(['erro' => 'Escolha a revenda.'], 422);
        }
        if (!preg_match('/^\d{1,9}$/', $cliente) || (int) $cliente === 0) {
            $this->json(['erro' => 'Informe o código do cliente (só números).'], 422);
        }
        if (!$dia || $dia->format('Y-m-d') !== $data) {
            $this->json(['erro' => 'Informe a data de entrega.'], 422);
        }
        if (mb_strlen($motivo) < 3 || mb_strlen($motivo) > 255) {
            $this->json(['erro' => 'Informe o motivo do expurgo (de 3 a 255 caracteres).'], 422);
        }

        (new OtifExpurgoModel())->salvar($revenda, (int) $cliente, $data, $motivo, (int) $this->usuario()['id']);
        Logger::info("OTIF: expurgo {$revenda} cliente {$cliente} em {$data} por usuário " . $this->usuario()['id']);
        $this->json(['ok' => true]);
    }

    /** Remove um expurgo (só administrador). Corpo JSON {id}. */
    public function removerExpurgo(): void
    {
        $dados = json_decode((string) file_get_contents('php://input'), true);
        $id = (int) (is_array($dados) ? ($dados['id'] ?? 0) : 0);

        if ($id <= 0 || !(new OtifExpurgoModel())->remover($id)) {
            $this->json(['erro' => 'Expurgo não encontrado.'], 404);
        }

        Logger::info("OTIF: expurgo {$id} removido por usuário " . $this->usuario()['id']);
        $this->json(['ok' => true]);
    }

    /** Recebe o relatório enviado pela aba "Importar planilha" do painel (corpo = arquivo). */
    public function importar(): void
    {
        set_time_limit(600);

        if ($this->unidadesRestritas() !== null) {
            $this->json(['erro' => 'Importação do OTIF só para quem vê todas as revendas.'], 403);
        }

        try {
            $nome = OtifArquivos::salvar((string) $this->input('nome', ''), 'php://input');
        } catch (\RuntimeException $e) {
            $this->json(['erro' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Logger::error('OTIF: falha ao importar relatório: ' . $e->getMessage());
            $this->json(['erro' => 'Não foi possível gravar o relatório.'], 500);
        }

        Logger::info("OTIF: relatório {$nome} importado por usuário " . $this->usuario()['id']);
        $this->json(['nome' => $nome]);
    }

    /**
     * Códigos de unidade ("Cód. unidade venda") que o usuário pode ver, ou null quando vê todas.
     *
     * @return int[]|null
     */
    private function unidadesRestritas(): ?array
    {
        $permitidas = $this->revendasPermitidas();

        if (count($permitidas) === count(Revenda::siglas())) {
            return null;
        }

        return array_map(fn ($sigla) => Revenda::REVENDAS[$sigla]['unidade_venda'], $permitidas);
    }
}
