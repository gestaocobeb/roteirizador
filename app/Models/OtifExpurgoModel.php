<?php

namespace App\Models;

use App\Core\Model;

/**
 * Expurgos do OTIF: cliente + Data entrega (por revenda) que o administrador tirou do
 * resultado do painel. A exclusão é feita no navegador (public/assets/js/otif.js).
 */
class OtifExpurgoModel extends Model
{
    protected string $table = 'otif_expurgos';

    /**
     * Expurgos das revendas informadas, do mais recente para o mais antigo.
     *
     * @param string[] $revendas
     */
    public function dasRevendas(array $revendas): array
    {
        if ($revendas === []) {
            return [];
        }

        $marcadores = [];
        $parametros = [];
        foreach (array_values($revendas) as $i => $revenda) {
            $marcadores[] = ':r' . $i;
            $parametros['r' . $i] = $revenda;
        }

        $stmt = $this->db->prepare(
            'SELECT e.id, e.revenda, e.cliente_codigo, e.data_entrega, e.motivo, e.criado_em, u.nome AS usuario_nome
             FROM otif_expurgos e
             JOIN usuarios u ON u.id = e.usuarios_id
             WHERE e.revenda IN (' . implode(', ', $marcadores) . ')
             ORDER BY e.data_entrega DESC, e.revenda, e.cliente_codigo'
        );
        $stmt->execute($parametros);

        return $stmt->fetchAll();
    }

    /** Grava o expurgo; se o cliente já estava expurgado nesse dia, só troca o motivo. */
    public function salvar(string $revenda, int $cliente, string $data, string $motivo, int $usuarioId): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO otif_expurgos (revenda, cliente_codigo, data_entrega, motivo, usuarios_id)
             VALUES (:revenda, :cliente, :data, :motivo, :usuario)
             ON DUPLICATE KEY UPDATE motivo = VALUES(motivo), usuarios_id = VALUES(usuarios_id)'
        );
        $stmt->execute(['revenda' => $revenda, 'cliente' => $cliente, 'data' => $data, 'motivo' => $motivo, 'usuario' => $usuarioId]);
    }

    public function remover(int $id): bool
    {
        $stmt = $this->db->prepare('DELETE FROM otif_expurgos WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
    }
}
