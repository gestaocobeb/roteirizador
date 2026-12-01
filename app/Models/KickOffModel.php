<?php

namespace App\Models;

use App\Core\Model;
use App\Helpers\Calendario;

/**
 * Kick off por revenda e mês (substitui a planilha "Kick off"): dias de entrega, volume do mês
 * e capacidades digitados na tela. Vol. médio diário, Cap TT, % e TT são calculados.
 */
class KickOffModel extends Model
{
    protected string $table = 'kickoff_revendas';

    /** Campos digitados: rótulo, máximo e se aceita casas decimais. */
    public const CAMPOS = [
        'dias_entrega' => ['rotulo' => 'Dias Entrega', 'max' => 31, 'decimal' => false],
        'volume_mes' => ['rotulo' => 'Vol.Mes (GC)', 'max' => 9999999999, 'decimal' => true],
        'cap_ff' => ['rotulo' => 'Cap FF', 'max' => 65535, 'decimal' => false],
        'cap_van' => ['rotulo' => 'Cap Van / Moto', 'max' => 65535, 'decimal' => false],
        'pct_noturna_recarga' => ['rotulo' => '% Not + Rec', 'max' => 999, 'decimal' => true],
        'cap_noturna_recarga' => ['rotulo' => 'Cap Not + Rec', 'max' => 65535, 'decimal' => false],
        'viagem_ff' => ['rotulo' => '1° Viagem FF', 'max' => 65535, 'decimal' => false],
        'van' => ['rotulo' => 'Van', 'max' => 65535, 'decimal' => false],
        'moto' => ['rotulo' => 'Moto', 'max' => 65535, 'decimal' => false],
        'recarga' => ['rotulo' => 'Recarga', 'max' => 65535, 'decimal' => false],
        'noturna' => ['rotulo' => 'Noturna', 'max' => 65535, 'decimal' => false],
        'caminhoes' => ['rotulo' => 'TT Caminhões', 'max' => 65535, 'decimal' => false],
    ];

    /**
     * Linhas das revendas pedidas no mês (sigla => dados), com os calculados.
     * Revenda ainda sem dados no mês vem com os campos vazios.
     *
     * @param string[] $revendas
     * @param string   $mes      Y-m-01
     */
    public function dasRevendas(array $revendas, string $mes): array
    {
        $linhas = [];
        foreach ($revendas as $revenda) {
            $linhas[$revenda] = array_fill_keys(array_keys(self::CAMPOS), null) + ['atualizado_em' => null, 'usuario_nome' => null];
        }

        if ($revendas === []) {
            return [];
        }

        [$marcadores, $parametros] = self::marcadores($revendas);
        $parametros['mes'] = $mes;

        $stmt = $this->db->prepare(
            'SELECT k.revenda, k.' . implode(', k.', array_keys(self::CAMPOS)) . ', k.atualizado_em, u.nome AS usuario_nome
             FROM kickoff_revendas k
             JOIN usuarios u ON u.id = k.usuarios_id
             WHERE k.mes = :mes AND k.revenda IN (' . $marcadores . ')'
        );
        $stmt->execute($parametros);

        foreach ($stmt->fetchAll() as $linha) {
            $revenda = $linha['revenda'];
            unset($linha['revenda']);
            $linhas[$revenda] = $linha;
        }

        // Dias Entrega em branco = padrão: dias úteis do mês (seg. a sex., sem feriados nacionais).
        $diasUteis = Calendario::diasUteis($mes);
        foreach ($linhas as &$linha) {
            if ($linha['dias_entrega'] === null) {
                $linha['dias_entrega'] = $diasUteis;
            }
        }
        unset($linha);

        return array_map([self::class, 'calcular'], $linhas);
    }

    /**
     * Meses (Y-m-01) com Kick off salvo para alguma das revendas, do mais recente ao mais antigo.
     *
     * @param string[] $revendas
     */
    public function mesesSalvos(array $revendas): array
    {
        if ($revendas === []) {
            return [];
        }

        [$marcadores, $parametros] = self::marcadores($revendas);

        $stmt = $this->db->prepare(
            'SELECT DISTINCT mes FROM kickoff_revendas WHERE revenda IN (' . $marcadores . ') ORDER BY mes DESC'
        );
        $stmt->execute($parametros);

        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * Marcadores nomeados para "IN (...)" (prepares nativos: um marcador por valor).
     *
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

    /**
     * Calculados da planilha: Vol.Medio Diario = Vol.Mes / Dias; Cap TT = FF + Van + Not/Rec;
     * % = Cap TT / Vol.Medio Diario - 1; TT = 1ª viagem FF + Van + Moto + Recarga + Noturna.
     */
    public static function calcular(array $l): array
    {
        $num = fn (string $campo) => $l[$campo] === null ? null : (float) $l[$campo];
        $soma = function (array $campos) use ($num): ?float {
            $valores = array_filter(array_map($num, $campos), fn ($v) => $v !== null);
            return $valores === [] ? null : array_sum($valores);
        };

        $dias = $num('dias_entrega');
        $volume = $num('volume_mes');
        $l['volume_medio_diario'] = $dias && $volume !== null ? $volume / $dias : null;

        // Com o % do mês, a Cap Not + Rec é calculada (sem o %, vale a digitada).
        $l['cap_noturna_recarga'] = self::capNoturnaRecarga($l);

        $l['cap_tt'] = $soma(['cap_ff', 'cap_van', 'cap_noturna_recarga']);
        $l['percentual'] = $l['volume_medio_diario'] && $l['cap_tt'] !== null ? $l['cap_tt'] / $l['volume_medio_diario'] - 1 : null;
        $l['tt'] = $soma(['viagem_ff', 'van', 'moto', 'recarga', 'noturna']);

        return $l;
    }

    /**
     * Cap Not + Rec = % Not + Rec × (Cap FF + Cap Van / Moto × 3), arredondada.
     * Sem o %, devolve a Cap Not + Rec digitada; sem Cap FF e Cap Van / Moto, null.
     */
    public static function capNoturnaRecarga(array $l): int|float|null
    {
        $pct = $l['pct_noturna_recarga'] ?? null;

        if ($pct === null || $pct === '') {
            return $l['cap_noturna_recarga'] ?? null;
        }

        if (($l['cap_ff'] ?? null) === null && ($l['cap_van'] ?? null) === null) {
            return null;
        }

        $base = (float) ($l['cap_ff'] ?? 0) + (float) ($l['cap_van'] ?? 0) * 3;

        return (int) round($base * (float) $pct / 100);
    }

    /**
     * Grava os campos digitados da revenda no mês (null = vazio).
     *
     * @param string                        $mes     Y-m-01
     * @param array<string, int|float|null> $valores campo => valor, só os de CAMPOS
     */
    public function salvar(string $revenda, string $mes, array $valores, int $usuarioId): void
    {
        $campos = array_keys(self::CAMPOS);

        $stmt = $this->db->prepare(
            'INSERT INTO kickoff_revendas (revenda, mes, ' . implode(', ', $campos) . ', usuarios_id)
             VALUES (:revenda, :mes, :' . implode(', :', $campos) . ', :usuario)
             ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(fn ($c) => "{$c} = VALUES({$c})", $campos)) . ',
                 usuarios_id = VALUES(usuarios_id)'
        );

        $parametros = ['revenda' => $revenda, 'mes' => $mes, 'usuario' => $usuarioId];
        foreach ($campos as $campo) {
            $parametros[$campo] = $valores[$campo] ?? null;
        }
        $stmt->execute($parametros);
    }
}
