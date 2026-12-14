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
