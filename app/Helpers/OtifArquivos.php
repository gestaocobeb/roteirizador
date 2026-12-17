<?php

namespace App\Helpers;

/**
 * Relatórios da aba OTIF, guardados em storage/otif (fora do public/):
 * - pedidos: consulta-pedidos*.csv exportados do Promax (somados pelo painel);
 * - RMD: data*.xlsx / rmd*.xlsx exportados do Rate My Delivery.
 * O cálculo do OTIF é feito no navegador (public/assets/js/otif.js); aqui só se
 * lista, entrega e recebe os arquivos.
 */
class OtifArquivos
{
    /** Nome aceito para cada tipo de relatório (sem caminho). */
    private const PADRAO_PEDIDOS = '/^consulta-pedidos[\w.\-() ]*\.csv$/i';
    private const PADRAO_RMD = '/^(data|rmd)[\w.\-() ]*\.xlsx$/i';

    /** Muda quando o formato da base compacta muda (força refazer o cache). */
    private const VERSAO_BASE = 1;

    /** Colunas que o painel exige em cada relatório (OBRIG do otif.js). */
    private const OBRIGATORIAS = ['Cód. unidade venda', 'Data entrega', 'Número pedido', 'Tipo pedido', 'Situação pedido',
        'Cód. cliente', 'Idade', 'Tipo buffer', 'Data entrada', 'Itinerário', 'Cód. produto'];

    /** Colunas do consulta-pedidos lidas pelo painel; as demais ficam fora da base. */
    private const COLUNAS_BASE = ['Cód. unidade venda', 'Desc. unidade venda', 'Data entrega', 'Número pedido', 'Tipo pedido',
        'Situação pedido', 'Situação atend. pedido', 'Situação atend. item', 'Cód. cliente', 'Nome cliente', 'Nome fantasia',
        'Desc. município', 'Cód. vendedor', 'Nome vendedor', 'Cód. setor', 'Desc. tipo movimento', 'Idade', 'Tipo buffer',
        'Data entrada', 'Itinerário', 'Cód. produto', 'Desc. produto', 'Valor líquido item', 'Volume hectolitro',
        'Motivo cancelamento', 'Detalhes do Cancelamento', 'Motivo devol./cancel. NF'];

    /** Colunas acrescentadas na base: relatório de onde veio o pedido e data da exportação dele. */
    private const COLUNA_RELATORIO = 'Relatório OTIF';
    private const COLUNA_EXPORTACAO = 'Data exportação OTIF';

    public static function pasta(): string
    {
        $pasta = dirname(__DIR__, 2) . '/storage/otif';

        if (!is_dir($pasta)) {
            mkdir($pasta, 0775, true);
        }

        return $pasta;
    }

    /**
     * Relatórios de um tipo ('pedidos' ou 'rmd'), do mais recente para o mais antigo.
     *
     * @return array<int, array{nome: string, tamanho: int, alterado: string}>
     */
    public static function listar(string $tipo): array
    {
        $padrao = $tipo === 'rmd' ? self::PADRAO_RMD : self::PADRAO_PEDIDOS;
        $lista = [];

        foreach (scandir(self::pasta()) ?: [] as $nome) {
            $caminho = self::pasta() . '/' . $nome;
            if (is_file($caminho) && preg_match($padrao, $nome)) {
                $lista[] = ['nome' => $nome, 'tamanho' => filesize($caminho), 'alterado' => date('Y-m-d\TH:i:s', filemtime($caminho))];
            }
        }

        usort($lista, fn ($a, $b) => strcmp($b['alterado'], $a['alterado']));

        return $lista;
    }

    /**
     * Caminho de um relatório da pasta, ou null se o nome não for de um relatório existente
     * (impede caminhos como ../ e arquivos de outro tipo).
     */
    public static function caminho(string $nome): ?string
    {
        $nome = basename($nome);

        if (!preg_match(self::PADRAO_PEDIDOS, $nome) && !preg_match(self::PADRAO_RMD, $nome)) {
            return null;
        }

        $caminho = self::pasta() . '/' . $nome;

        return is_file($caminho) ? $caminho : null;
    }

    public static function ehRmd(string $nome): bool
    {
        return (bool) preg_match(self::PADRAO_RMD, basename($nome));
    }

    /**
     * Envia o relatório ao navegador. Com $unidades (códigos "Cód. unidade venda"),
     * o CSV de pedidos sai só com as linhas dessas unidades (usuário de uma revenda só).
     *
     * @param int[]|null $unidades null = arquivo inteiro
     */
    public static function enviar(string $caminho, ?array $unidades): void
    {
        header('Cache-Control: no-store');

        if ($unidades === null) {
            header('Content-Type: ' . (self::ehRmd($caminho) ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'text/csv; charset=utf-8'));
            header('Content-Length: ' . filesize($caminho));
            readfile($caminho);
            return;
        }

        header('Content-Type: text/csv; charset=utf-8');
        $permitidas = array_flip(array_map('strval', $unidades));
        $entrada = fopen($caminho, 'rb');
        $saida = fopen('php://output', 'wb');

        // 1ª linha = cabeçalho; a unidade é a 1ª coluna ("Cód. unidade venda").
        $registro = '';
        $primeira = true;
        while (($linha = fgets($entrada)) !== false) {
            $registro .= $linha;
            // Campo entre aspas com quebra de linha: junta até fechar as aspas.
            if (substr_count($registro, '"') % 2 === 1) {
                continue;
            }
            if ($primeira) {
                $primeira = false;
                fwrite($saida, $registro);
            } else {
                $unidade = trim(explode(';', $registro, 2)[0], " \"\r\n");
                if (isset($permitidas[$unidade])) {
                    fwrite($saida, $registro);
                }
            }
            $registro = '';
        }

        fclose($entrada);
        fclose($saida);
    }

    /**
     * Base compacta: todos os consulta-pedidos somados num CSV só, gravado em gzip em
     * storage/cache e refeito apenas quando a lista de relatórios muda. Evita que o
     * navegador baixe e leia centenas de MB a cada abertura da aba.
     * Mesma regra do painel (otif.js): relatórios do mais recente para o mais antigo,
     * e o pedido que já veio de um relatório mais novo é ignorado nos mais antigos.
     * Sai só com as colunas usadas pelo painel, mais o relatório de origem e a data
     * da exportação (usada na regra de "vencido" do In Full).
     *
     * @param int[]|null $unidades null = todas as unidades
     * @return string caminho do .csv.gz
     * @throws \RuntimeException relatório sem as colunas obrigatórias
     */
    public static function base(?array $unidades): string
    {
        $relatorios = self::listar('pedidos');
        foreach ($relatorios as $i => &$r) {
            $r['ordem'] = self::ordem($r['nome'], $r['alterado']);
            $r['posicao'] = $i;
        }
        unset($r);
        // Igual ao painel: mais recente primeiro; empate mantém a ordem da listagem.
        usort($relatorios, fn ($a, $b) => strcmp($b['ordem'], $a['ordem']) ?: $a['posicao'] <=> $b['posicao']);

        // Nome = versão da lista de relatórios + unidades do usuário (uma base por recorte de revenda).
        $versao = md5(json_encode([self::VERSAO_BASE, $relatorios]));
        $recorte = $unidades === null ? 'todas' : implode('-', $unidades);
        $pastaCache = dirname(__DIR__, 2) . '/storage/cache';
        $destino = "{$pastaCache}/otif-base-{$versao}-{$recorte}.csv.gz";

        if (is_file($destino)) {
            return $destino;
        }

        set_time_limit(900);
        $permitidas = $unidades === null ? null : array_flip(array_map('strval', $unidades));
        $temporario = "{$destino}." . getmypid() . '.tmp';
        $saida = gzopen($temporario, 'wb6');
        gzwrite($saida, self::linhaCsv([...self::COLUNAS_BASE, self::COLUNA_RELATORIO, self::COLUNA_EXPORTACAO]));

        $donos = [];   // pedidos (unidade|número) que já vieram de um relatório mais novo
        try {
            foreach ($relatorios as $relatorio) {
                $deste = self::copiarParaBase($relatorio, $saida, $donos, $permitidas);
                $donos += $deste;
            }
        } catch (\Throwable $e) {
            gzclose($saida);
            @unlink($temporario);
            throw $e;
        }
        gzclose($saida);

        // Bases de uma lista de relatórios anterior não servem mais (as de outros recortes ficam).
        foreach (glob("{$pastaCache}/otif-base-*.csv.gz") ?: [] as $antiga) {
            if (!str_starts_with(basename($antiga), "otif-base-{$versao}-")) {
                @unlink($antiga);
            }
        }
        rename($temporario, $destino);

        return $destino;
    }

    /**
     * Copia as linhas de um relatório para a base e devolve os pedidos que vieram dele.
     *
     * @param array<string, true> $donos
     * @param array<string, int>|null $permitidas
     * @return array<string, true>
     */
    private static function copiarParaBase(array $relatorio, $saida, array $donos, ?array $permitidas): array
    {
        $entrada = fopen(self::pasta() . '/' . $relatorio['nome'], 'rb');
        $primeira = preg_replace('/^\xEF\xBB\xBF/', '', rtrim((string) fgets($entrada), "\r\n"));
        if (!mb_check_encoding($primeira, 'UTF-8')) {
            $primeira = mb_convert_encoding($primeira, 'UTF-8', 'Windows-1252');
        }
        $cabecalho = self::campos($primeira);

        $indice = [];
        foreach ($cabecalho as $i => $nome) {
            $indice[trim($nome)] ??= $i;
        }
        $faltando = array_diff(self::OBRIGATORIAS, array_keys($indice));
        if ($faltando) {
            fclose($entrada);
            throw new \RuntimeException("colunas ausentes em {$relatorio['nome']}: " . implode(', ', $faltando));
        }

        $colunas = array_map(fn ($nome) => $indice[$nome] ?? null, self::COLUNAS_BASE);
        $iUnidade = $indice['Cód. unidade venda'];
        $iNumero = $indice['Número pedido'];
        $extras = [$relatorio['nome'], substr($relatorio['ordem'], 0, 10)];
        $deste = [];

        while (($linha = fgets($entrada)) !== false) {
            $linha = rtrim($linha, "\r\n");
            if (trim($linha) === '') {
                continue;
            }
            if (!mb_check_encoding($linha, 'UTF-8')) {
                $linha = mb_convert_encoding($linha, 'UTF-8', 'Windows-1252');
            }

            $campos = self::campos($linha);
            $unidade = trim($campos[$iUnidade] ?? '');
            $numero = trim($campos[$iNumero] ?? '');
            if ($unidade === '' || $numero === '' || ($permitidas !== null && !isset($permitidas[$unidade]))) {
                continue;
            }

            $pedido = $unidade . '|' . $numero;
            if (isset($donos[$pedido])) {
                continue;
            }
            $deste[$pedido] = true;

            $valores = [];
            foreach ($colunas as $i) {
                $valores[] = $i === null ? '' : trim($campos[$i] ?? '');
            }
            gzwrite($saida, self::linhaCsv([...$valores, ...$extras]));
        }

        fclose($entrada);

        return $deste;
    }

    /**
     * Envia a base compacta já em gzip (o navegador descompacta sozinho). Com ETag, o
     * navegador reaproveita a cópia que já tem enquanto os relatórios não mudam.
     */
    public static function enviarBase(string $caminho): void
    {
        $etag = '"' . basename($caminho, '.csv.gz') . '"';
        header('Cache-Control: private, no-cache');
        header('ETag: ' . $etag);

        if (trim($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
            http_response_code(304);
            return;
        }

        ini_set('zlib.output_compression', '0');
        header('Content-Type: text/csv; charset=utf-8');
        header('Vary: Accept-Encoding');

        if (str_contains($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '', 'gzip')) {
            header('Content-Encoding: gzip');
            header('Content-Length: ' . filesize($caminho));
            readfile($caminho);
            return;
        }

        readgzfile($caminho);
    }

    /** Data/hora da exportação, igual a ordemArquivo() do otif.js (nome ..._ddmmaaaa-hhmmss.csv ou data do arquivo). */
    private static function ordem(string $nome, string $alterado): string
    {
        if (preg_match('/_(\d{2})(\d{2})(\d{4})-(\d{6})\d*\.csv$/i', $nome, $m)) {
            return "{$m[3]}-{$m[2]}-{$m[1]} " . substr($m[4], 0, 2) . ':' . substr($m[4], 2, 2) . ':' . substr($m[4], 4, 2);
        }

        return str_replace('T', ' ', $alterado);
    }

    /** Campos de uma linha do CSV do Promax (";" e aspas), como o splitLinha() do otif.js. */
    private static function campos(string $linha): array
    {
        return str_contains($linha, '"') ? str_getcsv($linha, ';', '"', '') : explode(';', $linha);
    }

    /** Linha do CSV da base: aspas só quando o valor tem ";" ou aspas. */
    private static function linhaCsv(array $valores): string
    {
        foreach ($valores as &$valor) {
            if (strpbrk($valor, ';"') !== false) {
                $valor = '"' . str_replace('"', '""', $valor) . '"';
            }
        }
        unset($valor);

        return implode(';', $valores) . "\n";
    }

    /**
     * Grava o relatório enviado pela tela (corpo da requisição) na pasta.
     * Confere extensão e conteúdo: CSV com o cabeçalho do Promax ou .xlsx (zip).
     *
     * @return string nome gravado
     * @throws \RuntimeException arquivo recusado
     */
    public static function salvar(string $nomeOriginal, string $origem): string
    {
        $nome = preg_replace('/[^\w.\-() ]/u', '', basename($nomeOriginal)) ?? '';
        $extensao = strtolower(pathinfo($nome, PATHINFO_EXTENSION));

        if ($extensao === 'xlsx') {
            if (!preg_match('/^(data|rmd)/i', $nome)) {
                $nome = 'rmd_' . $nome;
            }
        } elseif ($extensao === 'csv') {
            if (!preg_match('/^consulta-pedidos/i', $nome)) {
                $nome = 'consulta-pedidos_' . $nome;
            }
        } else {
            throw new \RuntimeException('Envie o .csv do Promax (consulta-pedidos) ou o .xlsx do RMD.');
        }

        $temporario = tempnam(sys_get_temp_dir(), 'otif');
        $in = fopen($origem, 'rb');
        $out = fopen($temporario, 'wb');
        $bytes = stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);

        $inicio = (string) file_get_contents($temporario, false, null, 0, 400);
        $valido = $extensao === 'xlsx'
            ? str_starts_with($inicio, "PK\x03\x04")
            : str_contains($inicio, 'unidade venda') && str_contains($inicio, ';');

        if (!$bytes || !$valido) {
            unlink($temporario);
            throw new \RuntimeException("O arquivo {$nome} não parece ser o relatório esperado.");
        }

        if (!rename($temporario, self::pasta() . '/' . $nome)) {
            unlink($temporario);
            throw new \RuntimeException("Não foi possível gravar {$nome}.");
        }

        return $nome;
    }
}
