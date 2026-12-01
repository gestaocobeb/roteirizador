<?php

namespace App\Models;

use App\Core\Model;

/**
 * Vol.Mes (GC) do Kick off importado do Excel: linhas por revenda e mês.
 * A soma do volume da revenda no mês é o Vol.Mes (substitui o digitado).
 */
class KickOffVolumeModel extends Model
{
    protected string $table = 'kickoff_volumes';

    /**
     * Linhas importadas do mês: revenda => lista (descricao, volume), na ordem do arquivo.
     *
     * @param string[] $revendas
     */
    public function linhas(array $revendas, string $mes): array
    {
        if ($revendas === []) {
            return [];
        }

        [$marcadores, $parametros] = self::marcadores($revendas);
        $parametros['mes'] = $mes;

        $stmt = $this->db->prepare(
            'SELECT v.revenda, v.descricao, v.volume, v.criado_em, u.nome AS usuario_nome
             FROM kickoff_volumes v
             JOIN usuarios u ON u.id = v.usuarios_id
             WHERE v.mes = :mes AND v.revenda IN (' . $marcadores . ')
             ORDER BY v.revenda, v.id'
        );
        $stmt->execute($parametros);

        $linhas = [];
        foreach ($stmt->fetchAll() as $linha) {
            $linhas[$linha['revenda']][] = $linha;
        }

        return $linhas;
    }

    /**
     * Totais do mês: revenda => [volume, linhas, criado_em, usuario_nome] (só revendas com importação).
     */
    public static function totais(array $linhasPorRevenda): array
    {
        $totais = [];
        foreach ($linhasPorRevenda as $revenda => $linhas) {
            $totais[$revenda] = [
                'volume' => round(array_sum(array_map(fn ($l) => (float) $l['volume'], $linhas)), 2),
                'linhas' => count($linhas),
                'criado_em' => $linhas[0]['criado_em'] ?? null,
                'usuario_nome' => $linhas[0]['usuario_nome'] ?? null,
            ];
        }

        return $totais;
    }

    /**
     * Substitui, numa só transação, as linhas do mês de cada revenda do arquivo.
     *
     * @param array<string, array[]> $porRevenda revenda => [['descricao' => ?string, 'volume' => float], ...]
     */
    public function importar(array $porRevenda, string $mes, int $usuarioId): void
    {
        $apagar = $this->db->prepare('DELETE FROM kickoff_volumes WHERE revenda = :revenda AND mes = :mes');
        $incluir = $this->db->prepare(
            'INSERT INTO kickoff_volumes (revenda, mes, descricao, volume, usuarios_id)
             VALUES (:revenda, :mes, :descricao, :volume, :usuario)'
        );

        $this->db->beginTransaction();

        try {
            foreach ($porRevenda as $revenda => $linhas) {
                $apagar->execute(['revenda' => $revenda, 'mes' => $mes]);
                foreach ($linhas as $l) {
                    $incluir->execute([
                        'revenda' => $revenda,
                        'mes' => $mes,
                        'descricao' => $l['descricao'],
                        'volume' => $l['volume'],
                        'usuario' => $usuarioId,
                    ]);
                }
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Remove a importação do mês da revenda (o Vol.Mes volta a ser digitado). Devolve as linhas removidas.
     */
    public function remover(string $revenda, string $mes): int
    {
        $stmt = $this->db->prepare('DELETE FROM kickoff_volumes WHERE revenda = :revenda AND mes = :mes');
        $stmt->execute(['revenda' => $revenda, 'mes' => $mes]);

        return $stmt->rowCount();
    }

    /**
     * "28230" / "28230.5" (Excel) / "28.230" / "28.230,50" => float; inválido => null.
     */
    public static function volume(string $texto): ?float
    {
        $texto = str_replace(' ', '', trim($texto));

        if (str_contains($texto, ',')) {
            // Brasileiro: ponto de milhar, vírgula decimal.
            $texto = str_replace(',', '.', str_replace('.', '', $texto));
        } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $texto)) {
            $texto = str_replace('.', '', $texto);
        }

        return preg_match('/^\d+(\.\d+)?$/', $texto) ? round((float) $texto, 2) : null;
    }

    /**
     * @return array{0: string, 1: array<string, string>}
     */
    private static function marcadores(array $revendas): array
    {
        $marcadores = [];
        $parametros = [];
        foreach (array_values($revendas) as $i => $revenda) {
            $marcadores[] = ':r' . $i;
            $parametros['r' . $i] = $revenda;
        }

        return [implode(', ', $marcadores), $parametros];
    }
}
