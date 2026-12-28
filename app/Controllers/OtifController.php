<?php

namespace App\Controllers;

use App\Core\Logger;
use App\Helpers\Importador;
use App\Helpers\OtifArquivos;
use App\Helpers\PlanilhaLeitor;
use App\Helpers\Revenda;
use App\Helpers\XlsxEscritor;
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
            'expurgosLote' => base_url('otif/expurgos/lote'),
            'expurgosModelo' => base_url('otif/expurgos/modelo'),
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

    /** Colunas do modelo de expurgos em lote (a importação aceita também sem cabeçalho, nesta ordem). */
    private const COLUNAS_EXPURGO = ['Revenda', 'Cód. cliente', 'Data entrega', 'Motivo'];

    /** Limite de linhas por planilha de expurgos. */
    private const LIMITE_LOTE = 5000;

    /**
     * Expurgos em lote (só administrador): planilha .xlsx/.csv com Revenda, Cód. cliente,
     * Data entrega e Motivo. Qualquer linha com erro recusa a planilha inteira.
     * Campo "motivo" do formulário vale para as linhas sem motivo.
     */
    public function importarExpurgos(): void
    {
        set_time_limit(120);

        $arquivo = $this->arquivosEnviados('planilha', ['xlsx', 'xlsm', 'csv'], null)[0] ?? null;
        if (!$arquivo) {
            $this->json(['erro' => 'Escolha a planilha de expurgos (.xlsx ou .csv).'], 422);
        }

        $motivoPadrao = trim((string) $this->input('motivo', ''));

        try {
            [$expurgos, $erros] = $this->lerPlanilhaExpurgos($arquivo['caminho'], $arquivo['extensao'], $motivoPadrao);
        } catch (\Throwable $e) {
            Logger::error('OTIF: falha ao ler planilha de expurgos: ' . $e->getMessage());
            $this->json(['erro' => 'Não foi possível ler a planilha. Use o modelo de "Baixar modelo".'], 422);
        }

        if ($erros) {
            $lista = implode('; ', array_slice($erros, 0, 5)) . (count($erros) > 5 ? '; e mais ' . (count($erros) - 5) . ' erro(s)' : '');
            $this->json(['erro' => "Nada foi gravado. Corrija a planilha: {$lista}."], 422);
        }
        if (!$expurgos) {
            $this->json(['erro' => 'Nenhum expurgo encontrado na planilha.'], 422);
        }

        $total = (new OtifExpurgoModel())->salvarLote($expurgos, (int) $this->usuario()['id']);
        Logger::info('OTIF: ' . count($expurgos) . ' expurgo(s) em lote (' . $total['incluidos'] . ' incluído(s), ' . $total['atualizados'] . ' atualizado(s)) por usuário ' . $this->usuario()['id']);

        $this->json(['ok' => true] + $total);
    }

    /** Modelo .xlsx da planilha de expurgos em lote. */
    public function modeloExpurgos(): void
    {
        $cabecalho = array_map(fn ($c) => ['v' => $c, 's' => XlsxEscritor::CABECALHO], self::COLUNAS_EXPURGO);
        $conteudo = XlsxEscritor::gerar('Expurgos', [$cabecalho], [10, 14, 14, 50]);

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="modelo-expurgos-otif.xlsx"');
        header('Content-Length: ' . strlen($conteudo));
        echo $conteudo;
        exit;
    }

    /**
     * Lê a planilha de expurgos. Revenda aceita sigla (PM), nome (Pará de Minas) ou
     * "Cód. unidade venda" (772003); vazia vale só para quem tem uma revenda.
     * Data em dd/mm/aaaa, aaaa-mm-dd ou data do Excel.
     *
     * @return array{0: array<int, array{revenda: string, cliente: int, data: string, motivo: string}>, 1: string[]}
     */
    private function lerPlanilhaExpurgos(string $caminho, string $extensao, string $motivoPadrao): array
    {
        $permitidas = $this->revendasPermitidas();
        $siglas = [];
        foreach (Revenda::REVENDAS as $sigla => $dados) {
            $siglas[Importador::normalizar($sigla)] = $sigla;
            $siglas[Importador::normalizar($dados['nome'])] = $sigla;
            $siglas[(string) $dados['unidade_venda']] = $sigla;
        }

        $mapa = null;
        $expurgos = [];
        $erros = [];
        $numero = 0;

        foreach (PlanilhaLeitor::linhas($caminho, $extensao) as $linha) {
            $numero++;
            $linha = array_map(fn ($c) => trim((string) $c), $linha);
            if (implode('', $linha) === '') {
                continue;
            }

            if ($mapa === null) {
                $achado = [];
                foreach ($linha as $i => $celula) {
                    $nome = Importador::normalizar($celula);
                    $campo = match (true) {
                        str_starts_with($nome, 'revenda'), str_starts_with($nome, 'unidade') => 'revenda',
                        str_contains($nome, 'cliente') => 'cliente',
                        str_starts_with($nome, 'data') => 'data',
                        str_starts_with($nome, 'motivo'), str_starts_with($nome, 'observ') => 'motivo',
                        default => null,
                    };
                    if ($campo !== null && !isset($achado[$campo])) {
                        $achado[$campo] = $i;
                    }
                }
                if (isset($achado['cliente'], $achado['data'])) {
                    $mapa = $achado;
                    continue;
                }
                // Sem cabeçalho: ordem do modelo.
                $mapa = ['revenda' => 0, 'cliente' => 1, 'data' => 2, 'motivo' => 3];
            }

            if (count($expurgos) >= self::LIMITE_LOTE) {
                $erros[] = 'a planilha passa de ' . self::LIMITE_LOTE . ' linhas; divida em mais arquivos';
                break;
            }

            $textoRevenda = isset($mapa['revenda']) ? ($linha[$mapa['revenda']] ?? '') : '';
            $textoCliente = $linha[$mapa['cliente']] ?? '';
            $textoData = $linha[$mapa['data']] ?? '';
            $motivo = isset($mapa['motivo']) ? ($linha[$mapa['motivo']] ?? '') : '';
            $motivo = $motivo !== '' ? $motivo : $motivoPadrao;

            if ($textoRevenda === '') {
                $revenda = count($permitidas) === 1 ? reset($permitidas) : null;
                if ($revenda === null) {
                    $erros[] = "linha {$numero}: informe a revenda";
                    continue;
                }
            } else {
                $revenda = $siglas[Importador::normalizar($textoRevenda)] ?? null;
                if ($revenda === null) {
                    $erros[] = "linha {$numero}: revenda \"{$textoRevenda}\" não existe (use " . implode(', ', array_keys(Revenda::REVENDAS)) . ')';
                    continue;
                }
            }
            if (!in_array($revenda, $permitidas, true)) {
                $erros[] = "linha {$numero}: sem permissão para a revenda {$revenda}";
                continue;
            }

            $cliente = Importador::codigo($textoCliente);
            if ($cliente === null || $cliente > 999999999) {
                $erros[] = "linha {$numero}: código do cliente \"{$textoCliente}\" inválido";
                continue;
            }

            $data = Importador::data($textoData);
            if ($data === null) {
                $erros[] = "linha {$numero}: data de entrega \"{$textoData}\" inválida (use dd/mm/aaaa)";
                continue;
            }

            if (mb_strlen($motivo) < 3 || mb_strlen($motivo) > 255) {
                $erros[] = "linha {$numero}: informe o motivo (de 3 a 255 caracteres)";
                continue;
            }

            $expurgos["{$revenda}|{$cliente}|{$data}"] = ['revenda' => $revenda, 'cliente' => $cliente, 'data' => $data, 'motivo' => $motivo];
        }

        return [array_values($expurgos), $erros];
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
