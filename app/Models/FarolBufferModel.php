<?php

namespace App\Models;

/**
 * Pedidos do Cora (pedidos_roteirizacao) por situação, para o Farol.
 */
class FarolBufferModel extends ImportavelModel
{
    /** Situação do pedido (coluna K) que é buffer. */
    public const BUFFER = 'REPROGRAMADO';

    /** Situações que contam como roteirizado. */
    public const ROTEIRIZADO = ['ENVIADO_HUB_FATURAMENTO', 'AGUARDANDO_ROTEIRIZACAO'];

    protected string $table = 'farol_buffer';

    protected array $colunasImportacao = ['numero_pedido', 'cliente_codigo', 'nome_fantasia', 'tipo_pedido', 'situacao_pedido', 'tipo_buffer', 'setor_codigo', 'setor_descricao', 'volume_hl'];

    /**
     * Buffer reprogramado da revenda: uma linha por cliente, com os pedidos dele
     * (maior volume primeiro) e o volume total. Ordem: setor (sem setor no fim),
     * volume total (maior primeiro) e cliente.
     * O nome é sempre o fantasia: do Cadastro de clientes (01.20.11); na falta, o da última
     * importação do Cora (Crítica GOD); depois o do arquivo do Cora; por último a razão social.
     * O arquivo do Cora não traz o setor: vem do Cadastro de clientes (Promax 01.20.11,
     * código e descrição) e, se o cliente não estiver lá, da última importação do Cora (Crítica GOD).
     */
    public function reprogramados(string $revenda): array
    {
        $stmt = $this->db->prepare(
            'SELECT GROUP_CONCAT(b.numero_pedido ORDER BY b.volume_hl DESC, b.numero_pedido SEPARATOR \', \') AS numero_pedido,
                    COUNT(*) AS pedidos,
                    b.cliente_codigo,
                    COALESCE(NULLIF(MAX(c.nome_fantasia), \'\'), MAX(p.nome_fantasia), NULLIF(MAX(b.nome_fantasia), \'\'), NULLIF(MAX(c.razao_social), \'\')) AS nome_fantasia,
                    SUM(b.volume_hl) AS volume_hl,
                    MAX(COALESCE(b.setor_codigo, c.setor_codigo, p.setor_codigo)) AS setor_codigo,
                    MAX(CASE WHEN c.setor_codigo IS NOT NULL THEN c.setor_descricao ELSE p.setor_descricao END) AS setor_descricao
             FROM farol_buffer b
             LEFT JOIN clientes c ON c.revenda = b.revenda AND c.codigo = b.cliente_codigo
             LEFT JOIN (
                 SELECT cliente_codigo, MAX(setor_codigo) AS setor_codigo, MAX(setor_descricao) AS setor_descricao, MAX(NULLIF(nome_fantasia, \'\')) AS nome_fantasia
                 FROM pedidos_cora
                 WHERE revenda = :revenda_cora
                 GROUP BY cliente_codigo
             ) p ON p.cliente_codigo = b.cliente_codigo
             WHERE b.revenda = :revenda AND b.situacao_pedido = :buffer
             GROUP BY b.cliente_codigo
             ORDER BY MAX(COALESCE(b.setor_codigo, c.setor_codigo, p.setor_codigo)) IS NULL,
                      MAX(COALESCE(b.setor_codigo, c.setor_codigo, p.setor_codigo)), SUM(b.volume_hl) DESC, b.cliente_codigo'
        );
        $stmt->execute(['revenda' => $revenda, 'revenda_cora' => $revenda, 'buffer' => self::BUFFER]);

        return $stmt->fetchAll();
    }

    /**
     * Clientes de um mapa (códigos da coluna Clientes do 03.11.49.02), na ordem do mapa:
     * nome, setor e volume (HL) roteirizado do Cora (ENVIADO_HUB_FATURAMENTO + AGUARDANDO_ROTEIRIZACAO).
     * O nome (fantasia) e o setor vêm do Cadastro de clientes (01.20.11) e, na falta, da última
     * importação da Crítica / farol_buffer (mesma ordem de reprogramados()). Cliente sem pedido no Cora vem com volume 0.
     *
     * @param int[] $codigos
     */
    public function clientesDoMapa(string $revenda, array $codigos): array
    {
        if ($codigos === []) {
            return [];
        }

        $marcadores = [];
        $parametros = [
            'revenda' => $revenda,
            'revenda_buffer' => $revenda,
            'revenda_cora' => $revenda,
            's1' => self::ROTEIRIZADO[0],
            's2' => self::ROTEIRIZADO[1],
        ];
        foreach (array_values($codigos) as $i => $codigo) {
            $marcadores[] = ':c' . $i;
            $parametros['c' . $i] = (int) $codigo;
        }

        // Base: os próprios códigos do mapa, para não perder cliente sem pedido no Cora.
        // (Prepares nativos: cada marcador só pode aparecer uma vez no SQL.)
        $base = implode(' UNION ALL ', array_map(fn ($m) => "SELECT CAST({$m} AS UNSIGNED) AS codigo", $marcadores));

        $stmt = $this->db->prepare(
            "SELECT m.codigo AS cliente_codigo,
                    COALESCE(NULLIF(c.nome_fantasia, ''), p.nome_fantasia, NULLIF(b.nome_fantasia, ''), NULLIF(c.razao_social, '')) AS nome_fantasia,
                    COALESCE(c.setor_codigo, p.setor_codigo) AS setor_codigo,
                    CASE WHEN c.setor_codigo IS NOT NULL THEN c.setor_descricao ELSE p.setor_descricao END AS setor_descricao,
                    COALESCE(b.volume_hl, 0) AS volume_hl,
                    COALESCE(b.pedidos, 0) AS pedidos
             FROM ({$base}) m
             LEFT JOIN clientes c ON c.revenda = :revenda AND c.codigo = m.codigo
             LEFT JOIN (
                 SELECT cliente_codigo, MAX(nome_fantasia) AS nome_fantasia, SUM(volume_hl) AS volume_hl, COUNT(*) AS pedidos
                 FROM farol_buffer
                 WHERE revenda = :revenda_buffer AND situacao_pedido IN (:s1, :s2)
                 GROUP BY cliente_codigo
             ) b ON b.cliente_codigo = m.codigo
             LEFT JOIN (
                 SELECT cliente_codigo, MAX(setor_codigo) AS setor_codigo, MAX(setor_descricao) AS setor_descricao, MAX(NULLIF(nome_fantasia, '')) AS nome_fantasia
                 FROM pedidos_cora
                 WHERE revenda = :revenda_cora
                 GROUP BY cliente_codigo
             ) p ON p.cliente_codigo = m.codigo"
        );
        $stmt->execute($parametros);

        // Devolve na ordem do mapa.
        $porCodigo = [];
        foreach ($stmt->fetchAll() as $linha) {
            $porCodigo[(int) $linha['cliente_codigo']] = $linha;
        }

        return array_values(array_filter(array_map(fn ($codigo) => $porCodigo[(int) $codigo] ?? null, $codigos)));
    }

    /**
     * Volume (HL) roteirizado da revenda (ENVIADO_HUB_FATURAMENTO + AGUARDANDO_ROTEIRIZACAO),
     * ou null se o arquivo do Cora ainda não foi importado.
     */
    public function volumeRoteirizado(string $revenda): ?float
    {
        if (!$this->importado($revenda)) {
            return null;
        }

        $stmt = $this->db->prepare(
            'SELECT COALESCE(SUM(volume_hl), 0) FROM farol_buffer
             WHERE revenda = :revenda AND situacao_pedido IN (:s1, :s2)'
        );
        $stmt->execute(['revenda' => $revenda, 's1' => self::ROTEIRIZADO[0], 's2' => self::ROTEIRIZADO[1]]);

        return (float) $stmt->fetchColumn();
    }

    /**
     * A revenda já teve o arquivo novo do Cora importado (mesmo sem reprogramados)?
     * Registros do layout antigo (sem situação) não contam.
     */
    public function importado(string $revenda): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM farol_buffer WHERE revenda = :revenda AND situacao_pedido IS NOT NULL LIMIT 1');
        $stmt->execute(['revenda' => $revenda]);

        return (bool) $stmt->fetchColumn();
    }
}
