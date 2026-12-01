<?php

namespace App\Helpers;

/**
 * Dias úteis e feriados nacionais (Lei 662/1949, Lei 6.802/1980 e Lei 14.759/2023).
 * Carnaval e Corpus Christi são ponto facultativo, não feriado nacional: contam como úteis.
 */
class Calendario
{
    /** Feriados nacionais de data fixa (mês-dia). */
    private const FIXOS = [
        '01-01' => 'Confraternização Universal',
        '04-21' => 'Tiradentes',
        '05-01' => 'Dia do Trabalho',
        '09-07' => 'Independência do Brasil',
        '10-12' => 'Nossa Senhora Aparecida',
        '11-02' => 'Finados',
        '11-15' => 'Proclamação da República',
        '11-20' => 'Dia Nacional de Zumbi e da Consciência Negra',
        '12-25' => 'Natal',
    ];

    /**
     * Feriados nacionais do ano: 'Y-m-d' => nome.
     */
    public static function feriados(int $ano): array
    {
        $feriados = [];
        foreach (self::FIXOS as $mesDia => $nome) {
            // Consciência Negra é feriado nacional a partir de 2024 (Lei 14.759/2023).
            if ($mesDia === '11-20' && $ano < 2024) {
                continue;
            }
            $feriados["{$ano}-{$mesDia}"] = $nome;
        }

        $sextaSanta = self::pascoa($ano)->modify('-2 days');
        $feriados[$sextaSanta->format('Y-m-d')] = 'Sexta-feira Santa';

        ksort($feriados);

        return $feriados;
    }

    /**
     * Dias úteis do mês (segunda a sexta, menos feriados nacionais).
     *
     * @param string $mes Y-m-01
     */
    public static function diasUteis(string $mes): int
    {
        $inicio = new \DateTimeImmutable($mes);
        $ano = (int) $inicio->format('Y');
        $feriados = self::feriados($ano);
        $ultimoDia = (int) $inicio->format('t');

        $dias = 0;
        for ($d = 0; $d < $ultimoDia; $d++) {
            $dia = $inicio->modify("+{$d} days");
            if ((int) $dia->format('N') <= 5 && !isset($feriados[$dia->format('Y-m-d')])) {
                $dias++;
            }
        }

        return $dias;
    }

    /**
     * Feriados nacionais em dia de semana no mês: 'Y-m-d' => nome.
     *
     * @param string $mes Y-m-01
     */
    public static function feriadosUteisDoMes(string $mes): array
    {
        $prefixo = substr($mes, 0, 7);

        return array_filter(
            self::feriados((int) substr($mes, 0, 4)),
            fn ($nome, $data) => str_starts_with($data, $prefixo) && (int) date('N', strtotime($data)) <= 5,
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * Domingo de Páscoa (algoritmo de Meeus/Jones/Butcher; não depende da extensão calendar).
     */
    private static function pascoa(int $ano): \DateTimeImmutable
    {
        $a = $ano % 19;
        $b = intdiv($ano, 100);
        $c = $ano % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $mes = intdiv($h + $l - 7 * $m + 114, 31);
        $dia = (($h + $l - 7 * $m + 114) % 31) + 1;

        return new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $ano, $mes, $dia));
    }
}
