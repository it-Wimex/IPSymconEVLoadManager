<?php

/**
 * Belegung, aktives Laden, Ladevorgaenge und Heatmap aus geloggten Ja/Nein-Werten (ohne Symcon-Abhaengigkeiten).
 * Eingabe: geloggte Werte aufsteigend sortiert, je ['TimeStamp' => int, 'Value' => bool|int],
 * dazu der Zustand unmittelbar vor dem Zeitraum.
 */
final class EVStats
{
    public const LADEN_KW = 0.1;   // ab dieser Leistung gilt ein belegter Ladepunkt als aktiv ladend (gleicher Wert in EVSource)

    /**
     * Lädt-Zustand aus Belegt und Leistung, für Daten ohne eigenen Lädt-Wert (Nachberechnung, ältere Datensammler).
     * Aktiv geladen = belegt und Leistung ab LADEN_KW. Werte zum selben Zeitpunkt gelten gemeinsam.
     * @return array nur die Wechsel, aufsteigend [['TimeStamp' => t, 'Value' => bool], …]
     */
    public static function ChargingFrom(array $belegt, bool $b0, array $power, float $p0): array
    {
        $at = [];
        foreach ($belegt as $r) {
            $at[(int) $r['TimeStamp']]['b'] = (bool) $r['Value'];
        }
        foreach ($power as $r) {
            $at[(int) $r['TimeStamp']]['p'] = (float) $r['Value'];
        }
        ksort($at);
        $b = $b0;
        $p = $p0;
        $on = $b && $p >= self::LADEN_KW;
        $out = [];
        foreach ($at as $t => $x) {
            $b = $x['b'] ?? $b;
            $p = $x['p'] ?? $p;
            $now = $b && $p >= self::LADEN_KW;
            if ($now !== $on) {
                $out[] = ['TimeStamp' => $t, 'Value' => $now];
                $on = $now;
            }
        }
        return $out;
    }

    /**
     * Ja/Nein aus einer Messreihe: Wert ab $thr. Für "am Budget" aus der Leistung (Nachberechnung).
     * @return array nur die Wechsel, aufsteigend [['TimeStamp' => t, 'Value' => bool], …]
     */
    public static function Above(array $values, float $v0, float $thr): array
    {
        $on = $v0 >= $thr;
        $out = [];
        foreach ($values as $r) {
            $now = (float) $r['Value'] >= $thr;
            if ($now !== $on) {
                $out[] = ['TimeStamp' => (int) $r['TimeStamp'], 'Value' => $now];
                $on = $now;
            }
        }
        return $out;
    }

    /**
     * Intervalle zusammenfassen, deren Lücke höchstens $gap Sekunden ist. Das Lastmanagement regelt knapp
     * unter dem Budget; ohne das zerfiele eine lange Spitze in viele kurze.
     */
    public static function Merge(array $intervals, int $gap): array
    {
        $out = [];
        foreach ($intervals as $iv) {
            $n = count($out);
            if ($n && $iv[0] - $out[$n - 1][1] <= $gap) {
                $out[$n - 1][1] = max($out[$n - 1][1], $iv[1]);
            } else {
                $out[] = $iv;
            }
        }
        return $out;
    }

    /** Sekunden der Intervalle innerhalb [$from, $to) */
    public static function SecondsIn(array $intervals, int $from, int $to): int
    {
        $sum = 0;
        foreach ($intervals as $iv) {
            $sum += max(0, min($iv[1], $to) - max($iv[0], $from));
        }
        return $sum;
    }

    /**
     * Belegt-Intervalle innerhalb [$from, $to). Ein Intervall, das vor $from beginnt, wird abgeschnitten.
     * @return array [[start, ende, beganInZeitraum(bool)], …]
     */
    public static function Intervals(array $logged, bool $initial, int $from, int $to): array
    {
        $out = [];
        $on = $initial;
        $since = $from;
        $began = false;   // das laufende Intervall begann vor $from
        foreach ($logged as $r) {
            $t = (int) $r['TimeStamp'];
            $v = (bool) $r['Value'];
            if ($t < $from) {
                $on = $v;
                continue;
            }
            if ($t >= $to) {
                break;
            }
            if ($v && !$on) {
                $on = true;
                $since = $t;
                $began = true;
            } elseif (!$v && $on) {
                if ($t > $since) {
                    $out[] = [$since, $t, $began];
                }
                $on = false;
            }
        }
        if ($on && $to > $since) {
            $out[] = [$since, $to, $began];
        }
        return $out;
    }

    /** Zeitpunkte, an denen ein Ladevorgang begann (nein → ja) innerhalb [$from, $to) */
    public static function Starts(array $intervals): array
    {
        $s = [];
        foreach ($intervals as $iv) {
            if ($iv[2]) {
                $s[] = $iv[0];
            }
        }
        return $s;
    }

    public static function Seconds(array $intervals): int
    {
        $sum = 0;
        foreach ($intervals as $iv) {
            $sum += $iv[1] - $iv[0];
        }
        return $sum;
    }

    /**
     * Belegte Sekunden je Wochentag (0 = Mo) und Stunde (0–23), lokale Zeit.
     * @return array [7][24] Sekunden
     */
    public static function HourSeconds(array $intervals): array
    {
        $g = array_fill(0, 7, array_fill(0, 24, 0));
        foreach ($intervals as $iv) {
            $a = $iv[0];
            $b = $iv[1];
            while ($a < $b) {
                $h = (int) date('G', $a);
                $next = mktime($h + 1, 0, 0, (int) date('n', $a), (int) date('j', $a), (int) date('Y', $a));
                if ($next <= $a) {          // Sicherheitsnetz bei Zeitumstellung
                    $next = $a + 3600;
                }
                $end = min($b, $next);
                $g[(int) date('N', $a) - 1][$h] += $end - $a;
                $a = $end;
            }
        }
        return $g;
    }

    /**
     * Belegte Sekunden je Wochentag (0 = Mo) und Abschnitt des Tages ($slot Sekunden, Standard 5 Minuten), lokale Uhrzeit.
     * @return array [7][86400 / $slot] Sekunden
     */
    public static function SlotSeconds(array $intervals, int $slot = 300): array
    {
        $n = intdiv(86400, $slot);
        $g = array_fill(0, 7, array_fill(0, $n, 0));
        foreach ($intervals as $iv) {
            $a = $iv[0];
            $b = $iv[1];
            while ($a < $b) {
                $mo = (int) date('n', $a);
                $dd = (int) date('j', $a);
                $yy = (int) date('Y', $a);
                $i = min($n - 1, intdiv((int) date('G', $a) * 3600 + (int) date('i', $a) * 60 + (int) date('s', $a), $slot));
                $next = mktime(0, 0, ($i + 1) * $slot, $mo, $dd, $yy);   // Wanduhrzeit, auch an Tagen mit Zeitumstellung
                if ($next <= $a) {
                    $next = $a + $slot;
                }
                $end = min($b, $next);
                $g[(int) date('N', $a) - 1][$i] += $end - $a;
                $a = $end;
            }
        }
        return $g;
    }

    /**
     * Sekunden je Kalendertag und Stunde, lokale Zeit.
     * @return array [Tagesbeginn => [24] Sekunden]
     */
    public static function DayHourSeconds(array $intervals): array
    {
        $g = [];
        foreach ($intervals as $iv) {
            $a = $iv[0];
            $b = $iv[1];
            while ($a < $b) {
                $h = (int) date('G', $a);
                $next = mktime($h + 1, 0, 0, (int) date('n', $a), (int) date('j', $a), (int) date('Y', $a));
                if ($next <= $a) {
                    $next = $a + 3600;
                }
                $end = min($b, $next);
                $d = EVPeriod::Day0($a);
                if (!isset($g[$d])) {
                    $g[$d] = array_fill(0, 24, 0);
                }
                $g[$d][$h] += $end - $a;
                $a = $end;
            }
        }
        return $g;
    }

    /** Schnittmenge zweier aufsteigender Intervall-Listen, Ergebnis [[start, ende], …] */
    public static function Intersect(array $x, array $y): array
    {
        $out = [];
        $i = 0;
        $j = 0;
        while ($i < count($x) && $j < count($y)) {
            $a = max($x[$i][0], $y[$j][0]);
            $b = min($x[$i][1], $y[$j][1]);
            if ($b > $a) {
                $out[] = [$a, $b];
            }
            if ($x[$i][1] < $y[$j][1]) {
                $i++;
            } else {
                $j++;
            }
        }
        return $out;
    }

    /** Vereinigung aufsteigend sortiert und zusammengefasst, [[start, ende], …] */
    public static function Union(array ...$lists): array
    {
        $all = [];
        foreach ($lists as $l) {
            foreach ($l as $iv) {
                $all[] = [$iv[0], $iv[1]];
            }
        }
        usort($all, function ($a, $b) {
            return $a[0] <=> $b[0];
        });
        return self::Merge($all, 0);
    }

    /**
     * Gleichzeitigkeit: Sekunden, in denen genau k Ladepunkte gleichzeitig belegt waren (k = 0 … Anzahl),
     * rund um die Uhr und in den Geschäftszeiten (Mo–Fr, $hFrom bis $hTo Uhr), innerhalb [$from, $to).
     * @param array $lists je Ladepunkt seine Intervalle
     * @return array ['all' => [k => Sekunden], 'biz' => [k => Sekunden]]
     */
    public static function Concurrency(array $lists, int $from, int $to, int $hFrom, int $hTo): array
    {
        $n = count($lists);
        $all = array_fill(0, $n + 1, 0);
        $biz = array_fill(0, $n + 1, 0);
        if ($to <= $from) {
            return ['all' => $all, 'biz' => $biz];
        }
        $ev = [$from => 0, $to => 0];
        foreach ($lists as $l) {
            foreach ($l as $iv) {
                $a = max($from, $iv[0]);
                $b = min($to, $iv[1]);
                if ($b > $a) {
                    $ev[$a] = ($ev[$a] ?? 0) + 1;
                    $ev[$b] = ($ev[$b] ?? 0) - 1;
                }
            }
        }
        ksort($ev);
        $k = 0;
        $prev = null;
        foreach ($ev as $t => $d) {
            if ($prev !== null && $t > $prev) {
                $kk = max(0, min($n, $k));
                $all[$kk] += $t - $prev;
                $biz[$kk] += self::BizWindowSeconds($prev, $t, $hFrom, $hTo);
            }
            $k += $d;
            $prev = $t;
        }
        return ['all' => $all, 'biz' => $biz];
    }

    /** Belegte Sekunden innerhalb der Geschäftszeiten (Mo–Fr, $hFrom bis $hTo Uhr) */
    public static function BizSeconds(array $hourSeconds, int $hFrom, int $hTo): int
    {
        $sum = 0;
        for ($w = 0; $w < 5; $w++) {
            for ($h = $hFrom; $h < $hTo; $h++) {
                $sum += $hourSeconds[$w][$h];
            }
        }
        return $sum;
    }

    /** Anzahl Tage je Wochentag in [$from, $to) */
    public static function WeekdayCounts(int $from, int $to): array
    {
        $c = array_fill(0, 7, 0);
        for ($d = EVPeriod::Day0($from); $d < $to; $d = EVPeriod::AddDays($d, 1)) {
            $c[EVPeriod::Weekday($d)]++;
        }
        return $c;
    }

    /** Sekunden der Geschäftszeit eines Ladepunkts in [$from, $to) */
    public static function BizWindowSeconds(int $from, int $to, int $hFrom, int $hTo): int
    {
        $sum = 0;
        for ($d = EVPeriod::Day0($from); $d < $to; $d = EVPeriod::AddDays($d, 1)) {
            if (EVPeriod::Weekday($d) > 4) {
                continue;
            }
            $a = max($from, mktime($hFrom, 0, 0, (int) date('n', $d), (int) date('j', $d), (int) date('Y', $d)));
            $b = min($to, mktime($hTo, 0, 0, (int) date('n', $d), (int) date('j', $d), (int) date('Y', $d)));
            if ($b > $a) {
                $sum += $b - $a;
            }
        }
        return $sum;
    }
}
