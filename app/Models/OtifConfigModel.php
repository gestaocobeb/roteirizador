<?php

namespace App\Models;

use App\Core\Model;

/**
 * Configuração da aba OTIF guardada como JSON: metas por unidade e régua dos clusters
 * (chave 'metas'). O formato do JSON é o do painel (public/assets/js/otif.js).
 */
class OtifConfigModel extends Model
{
    protected string $table = 'otif_configuracoes';

    public function ler(string $chave): ?string
    {
        $stmt = $this->db->prepare('SELECT valor FROM otif_configuracoes WHERE chave = :chave');
        $stmt->execute(['chave' => $chave]);
        $valor = $stmt->fetchColumn();

        return $valor === false ? null : (string) $valor;
    }

    public function gravar(string $chave, string $valor, int $usuarioId): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO otif_configuracoes (chave, valor, usuarios_id) VALUES (:chave, :valor, :usuario)
             ON DUPLICATE KEY UPDATE valor = VALUES(valor), usuarios_id = VALUES(usuarios_id)'
        );
        $stmt->execute(['chave' => $chave, 'valor' => $valor, 'usuario' => $usuarioId]);
    }
}
