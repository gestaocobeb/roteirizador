<?php

namespace App\Models;

use App\Core\Model;

/**
 * Frota do Kick off (cadastro único por revenda): placa, tipo, volume que carrega
 * e disponibilidade. Disponíveis: caminhões somam a Cap FF; vans e motos, a Cap Van / Moto.
 */
class KickOffVeiculoModel extends Model
{
    protected string $table = 'kickoff_veiculos';

    public const TIPOS = [
        'caminhao' => 'Caminhão',
        'van' => 'Van',
        'moto' => 'Moto',
    ];

    /** Campo do Kick off que cada tipo soma. */
    public const CAMPO_DO_TIPO = [
        'caminhao' => 'cap_ff',
        'van' => 'cap_van',
        'moto' => 'cap_van',
    ];

    /**
     * Veículos das revendas: sigla => lista (tipo, placa), revenda sem frota => [].
     *
     * @param string[] $revendas
     */
    public function dasRevendas(array $revendas): array
    {
        $frota = array_fill_keys($revendas, []);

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
            "SELECT id, revenda, placa, tipo, volume, disponivel, observacao
             FROM kickoff_veiculos
             WHERE revenda IN (" . implode(', ', $marcadores) . ")
             ORDER BY FIELD(tipo, 'caminhao', 'van', 'moto'), placa"
        );
        $stmt->execute($parametros);

        foreach ($stmt->fetchAll() as $veiculo) {
            $frota[$veiculo['revenda']][] = $veiculo;
        }

        return $frota;
    }

    /**
     * Totais de uma frota: Cap FF / Cap Van / Moto (só disponíveis) e quantidades por tipo.
     */
    public static function totais(array $veiculos): array
    {
        $totais = ['cap_ff' => 0, 'cap_van' => 0, 'tipos' => []];
        foreach (self::TIPOS as $tipo => $rotulo) {
            $totais['tipos'][$tipo] = ['disponiveis' => 0, 'indisponiveis' => 0, 'volume' => 0];
        }

        foreach ($veiculos as $v) {
            $t = &$totais['tipos'][$v['tipo']];
            if ((int) $v['disponivel'] === 1) {
                $t['disponiveis']++;
                $t['volume'] += (int) $v['volume'];
                $totais[self::CAMPO_DO_TIPO[$v['tipo']]] += (int) $v['volume'];
            } else {
                $t['indisponiveis']++;
            }
            unset($t);
        }

        return $totais;
    }

    /**
     * Valida e normaliza um veículo digitado ou importado.
     * Placa sem hífen e maiúscula; tipo pelo início do texto ("Caminhão", "caminhao", "VAN"...);
     * disponível vazio = sim.
     *
     * @return array|string Parâmetros do banco, ou a mensagem de erro
     */
    public static function validar(array $v): array|string
    {
        $placa = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($v['placa'] ?? '')));
        $tipo = self::tipo((string) ($v['tipo'] ?? ''));
        $volume = self::inteiro((string) ($v['volume'] ?? ''));
        $disponivel = self::simNao($v['disponivel'] ?? '');

        if (!preg_match('/^[A-Z]{3}\d[A-Z0-9]\d{2}$/', $placa)) {
            return 'placa "' . ($placa ?: 'em branco') . '" inválida (use ABC1234 ou ABC1D23)';
        }
        if ($tipo === null) {
            return "tipo da placa {$placa} inválido (use Caminhão, Van ou Moto)";
        }
        if ($volume === null || $volume > 65535) {
            return "volume da placa {$placa} inválido (número inteiro de 0 a 65535)";
        }
        if ($disponivel === null) {
            return "disponível da placa {$placa} inválido (use Sim ou Não)";
        }

        return [
            'placa' => $placa,
            'tipo' => $tipo,
            'volume' => $volume,
            'disponivel' => $disponivel,
            'observacao' => mb_substr(trim((string) ($v['observacao'] ?? '')), 0, 100) ?: null,
        ];
    }

    /** "Caminhão" / "CAMINHAO" / "van" / "Moto" => chave de TIPOS, ou null. */
    private static function tipo(string $texto): ?string
    {
        if (isset(self::TIPOS[$texto])) {
            return $texto;
        }

        $texto = strtolower(strtr(trim($texto), ['ã' => 'a', 'Ã' => 'a', 'á' => 'a', 'Á' => 'a']));

        return match (true) {
            str_starts_with($texto, 'cam') => 'caminhao',
            str_starts_with($texto, 'van') => 'van',
            str_starts_with($texto, 'moto') => 'moto',
            default => null,
        };
    }

    /** "90" / "90.0" (Excel) / "1.230" / "1230,0" => int; inválido => null. */
    private static function inteiro(string $texto): ?int
    {
        $texto = str_replace(' ', '', trim($texto));

        // Milhar primeiro: "1.000" é mil, não 1,000.
        if (preg_match('/^\d{1,3}(\.\d{3})+$/', $texto)) {
            return (int) str_replace('.', '', $texto);
        }
        if (preg_match('/^\d+([.,]0+)?$/', $texto)) {
            return (int) $texto;
        }

        return null;
    }

    /** Sim/Não, S/N, 1/0, X, vazio (= sim), checkbox => 1/0; inválido => null. */
    private static function simNao(mixed $valor): ?int
    {
        if (is_bool($valor)) {
            return $valor ? 1 : 0;
        }

        $texto = strtolower(strtr(trim((string) $valor), ['ã' => 'a', 'Ã' => 'a']));

        return match ($texto) {
            '', '1', 's', 'sim', 'x', 'disponivel', 'disponível', 'true', 'verdadeiro' => 1,
            '0', 'n', 'nao', 'não', 'indisponivel', 'indisponível', 'false', 'falso' => 0,
            default => null,
        };
    }

    /**
     * Importa a frota de uma ou mais revendas numa só transação (erro em uma = nada gravado):
     * placa já cadastrada na revenda é atualizada, placa nova é incluída.
     * $substituir = exclui, só nas revendas do arquivo, as placas que não estão nele.
     *
     * @param array<string, array[]> $porRevenda revenda => veículos validados (validar())
     * @return array<string, array{incluidos: int, atualizados: int, excluidos: int}>
     */
    public function importar(array $porRevenda, bool $substituir, int $usuarioId): array
    {
        $existentes = [];
        $consulta = $this->db->prepare('SELECT placa FROM kickoff_veiculos WHERE revenda = :revenda');
        foreach (array_keys($porRevenda) as $revenda) {
            $consulta->execute(['revenda' => $revenda]);
            $existentes[$revenda] = array_flip($consulta->fetchAll(\PDO::FETCH_COLUMN));
        }

        $gravar = $this->db->prepare(
            'INSERT INTO kickoff_veiculos (revenda, placa, tipo, volume, disponivel, observacao, usuarios_id)
             VALUES (:revenda, :placa, :tipo, :volume, :disponivel, :observacao, :usuario)
             ON DUPLICATE KEY UPDATE tipo = VALUES(tipo), volume = VALUES(volume),
                 disponivel = VALUES(disponivel), observacao = VALUES(observacao), usuarios_id = VALUES(usuarios_id)'
        );
        $excluir = $this->db->prepare('DELETE FROM kickoff_veiculos WHERE revenda = :revenda AND placa = :placa');

        $resultado = [];
        $this->db->beginTransaction();

        try {
            foreach ($porRevenda as $revenda => $veiculos) {
                $doArquivo = array_flip(array_column($veiculos, 'placa'));

                foreach ($veiculos as $v) {
                    $gravar->execute($v + ['revenda' => $revenda, 'usuario' => $usuarioId]);
                }

                $excluidos = 0;
                if ($substituir) {
                    foreach (array_keys(array_diff_key($existentes[$revenda], $doArquivo)) as $placa) {
                        $excluir->execute(['revenda' => $revenda, 'placa' => (string) $placa]);
                        $excluidos++;
                    }
                }

                $atualizados = count(array_intersect_key($doArquivo, $existentes[$revenda]));
                $resultado[$revenda] = ['incluidos' => count($doArquivo) - $atualizados, 'atualizados' => $atualizados, 'excluidos' => $excluidos];
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        ksort($resultado);

        return $resultado;
    }

    /**
     * Grava a frota da revenda numa transação: atualiza e exclui os existentes
     * (só os da própria revenda) e inclui os novos.
     *
     * @param array<int, array> $alterados id => [placa, tipo, volume, disponivel, observacao]
     * @param int[]             $excluidos ids
     * @param array[]           $novos     [placa, tipo, volume, disponivel, observacao]
     */
    public function salvarFrota(string $revenda, array $alterados, array $excluidos, array $novos, int $usuarioId): void
    {
        $this->db->beginTransaction();

        try {
            $excluir = $this->db->prepare('DELETE FROM kickoff_veiculos WHERE id = :id AND revenda = :revenda');
            foreach ($excluidos as $id) {
                $excluir->execute(['id' => $id, 'revenda' => $revenda]);
            }

            $atualizar = $this->db->prepare(
                'UPDATE kickoff_veiculos
                 SET placa = :placa, tipo = :tipo, volume = :volume, disponivel = :disponivel,
                     observacao = :observacao, usuarios_id = :usuario
                 WHERE id = :id AND revenda = :revenda'
            );
            foreach ($alterados as $id => $v) {
                $atualizar->execute($v + ['id' => $id, 'revenda' => $revenda, 'usuario' => $usuarioId]);
            }

            $incluir = $this->db->prepare(
                'INSERT INTO kickoff_veiculos (revenda, placa, tipo, volume, disponivel, observacao, usuarios_id)
                 VALUES (:revenda, :placa, :tipo, :volume, :disponivel, :observacao, :usuario)'
            );
            foreach ($novos as $v) {
                $incluir->execute($v + ['revenda' => $revenda, 'usuario' => $usuarioId]);
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
