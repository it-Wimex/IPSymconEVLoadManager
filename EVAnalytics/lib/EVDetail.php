<?php

/**
 * Teile der Auswertung, die die Kachel erst bei Bedarf abfragt (ohne Symcon-Abhängigkeiten):
 *   Hours     Energie je Uhrzeit
 *   Duration  Lastdauerlinie
 *   Sessions  Liste der Ladevorgänge mit Verteilungen (auch für den CSV-Export)
 *   Point     Details eines Ladepunkts (Kalender, Energie, Ladevorgänge)
 *
 * Zusätzlich zu den Methoden aus EVReport braucht der Reader:
 *   HourlyEnergy(int $varE, int $from, int $to): array  [Stundenbeginn => kWh]
 */
final class EVDetail
{
    public const SES_KWH = [5, 10, 20, 40];          // Grenzen der Energie-Verteilung (kWh)
    public const SES_DUR = [1, 2, 4, 8, 12];         // Grenzen der Standzeit-Verteilung (h)
    public const FOLLOW = 31 * 86400;                // so weit nach dem Zeitraum wird das Ende eines Ladevorgangs gesucht

    private static function period(string $type, int $off, int $now): array
    {
        $P = EVPeriod::Build($type, $off, EVPeriod::Day0($now));
        return [$P, min($P['end'], $now)];
    }

    private static function scopedPoints(array $meta, array $sc): array
    {
        return array_values(array_filter(EVReport::Points($meta), function ($p) use ($sc) {
            return EVReport::inScope($p, $sc);
        }));
    }

    // ------------------------------------------------------------------ Energie je Uhrzeit

    /** Energie je Stunde des Tages (0–23), gruppiert wie das Energie-Diagramm; nur Zeit mit Details */
    public static function Hours(array $meta, $reader, string $type, int $off, string $scopeStr, int $now): array
    {
        [$P, $end] = self::period($type, $off, $now);
        $sc = EVReport::ParseScope($meta, $scopeStr);
        $by = [];
        $total = 0.0;
        $days = [];
        foreach (self::scopedPoints($meta, $sc) as $p) {
            $a = max($P['start'], (int) $p['detailSince']);
            if ($p['detailSince'] <= 0 || $end <= $a || empty($p['varE'])) {
                continue;
            }
            $g = $sc['level'] === 'all' ? $p['siteName'] : ($sc['level'] === 'site' ? $p['saeuleName'] : $p['name']);
            if (!isset($by[$g])) {
                $by[$g] = array_fill(0, 24, 0.0);
            }
            for ($d = EVPeriod::Day0($a); $d < $end; $d = EVPeriod::AddDays($d, 1)) {
                $days[$d] = true;
            }
            foreach ($reader->HourlyEnergy((int) $p['varE'], $a, $end) as $t => $kwh) {
                if ($kwh > 0) {
                    $by[$g][(int) date('G', (int) $t)] += $kwh;
                    $total += $kwh;
                }
            }
        }
        foreach ($by as &$row) {
            $row = array_map(function ($v) {
                return round($v, 3);
            }, $row);
        }
        unset($row);
        return ['key' => self::key($type, $off, $scopeStr), 'by' => $by, 'kwh' => round($total, 3), 'days' => count($days)];
    }

    // ------------------------------------------------------------------ Lastdauerlinie

    /**
     * Lastdauerlinie: Leistung je Minute (Woche, Monat) bzw. Höchstwert je 5 Minuten (Jahr, 12 Monate), absteigend sortiert.
     * Alle Standorte: gleichzeitige Summe aller Standorte, ohne Budget.
     * 'pts' = [[Stunden, kW], …] höchstens 300 Punkte; Stunden = so lange lag mindestens diese Leistung an.
     */
    public static function Duration(array $meta, $reader, string $type, int $off, string $scopeStr, int $now): array
    {
        [$P, $end] = self::period($type, $off, $now);
        $sc = EVReport::ParseScope($meta, $scopeStr);
        $step = $P['unit'] === 'Tag' ? 60 : 300;
        $vars = [];
        $limitKw = null;
        if ($sc['level'] === 'all') {
            foreach ($meta as $s) {
                if (!empty($s['varP']) && !empty($s['detailSince'])) {
                    $vars[] = [(int) $s['varP'], (int) $s['detailSince']];
                }
            }
        } else {
            $site = $meta[$sc['site']];
            $sa = $sc['level'] === 'saeule' ? EVReport::saeuleOf($meta, $sc['site'], $sc['saeule']) : null;
            $v = (int) ($sa ? ($sa['varP'] ?? 0) : ($site['varP'] ?? 0));
            if ($v > 0 && !empty($site['detailSince'])) {
                $vars[] = [$v, (int) $site['detailSince']];
            }
            $limitKw = $sa ? ($sa['limitKw'] ?? null) : ($site['budgetKw'] ?? null);
        }
        $from = PHP_INT_MAX;
        foreach ($vars as $v) {
            $from = min($from, max($P['start'], $v[1]));
        }
        $out = ['key' => self::key($type, $off, $scopeStr), 'step' => $step, 'limitKw' => $limitKw === null ? null : (float) $limitKw,
            'hours' => 0, 'pts' => [], 'max' => null, 'hCharge' => 0, 'hLimit' => null, 'hHalf' => null, 'avgCharge' => null];
        if (!$vars || $from >= $end) {
            return $out;
        }
        $n = (int) ceil(($end - $from) / $step);
        $tot = array_fill(0, $n, 0.0);
        foreach ($vars as [$var, $since]) {
            $a = max($from, $since);
            $cur = (float) ($reader->ValueBefore($var, $a) ?? 0.0);
            $rows = $reader->Values($var, $a, $end);
            $k = 0;
            $cnt = count($rows);
            $i0 = intdiv($a - $from, $step);
            for ($i = $i0; $i < $n; $i++) {
                $lim = $from + ($i + 1) * $step;
                while ($k < $cnt && (int) $rows[$k]['TimeStamp'] <= $lim - $step) {   // Wechsel genau zum Beginn gilt ab da
                    $cur = (float) $rows[$k]['Value'];
                    $k++;
                }
                $mx = $cur;
                while ($k < $cnt && (int) $rows[$k]['TimeStamp'] < $lim) {
                    $cur = (float) $rows[$k]['Value'];
                    $mx = max($mx, $cur);
                    $k++;
                }
                $tot[$i] += $mx;
            }
        }
        rsort($tot);
        $h = $step / 3600;
        $charge = 0;
        $sumCharge = 0.0;
        $atLim = 0;
        $half = 0;
        foreach ($tot as $v) {
            if ($v >= EVStats::LADEN_KW) {
                $charge++;
                $sumCharge += $v;
            }
            if ($limitKw && $v >= EVReport::LIMIT_HIT * $limitKw) {
                $atLim++;
            }
            if ($limitKw && $v >= 0.5 * $limitKw) {
                $half++;
            }
        }
        // Punkte dicht über die Ladezeit (dort ändert sich die Kurve), danach nur noch das Ende bei 0
        $kEnd = min($n, max(2, (int) ceil($charge * 1.15) + 1));
        $m = min(300, $kEnd);
        $pts = [];
        for ($j = 0; $j < $m; $j++) {
            $i = $m > 1 ? (int) round($j * ($kEnd - 1) / ($m - 1)) : 0;
            $pts[] = [round(($i + 1) * $h, 3), round($tot[$i], 2)];
        }
        if ($kEnd < $n) {
            $pts[] = [round($n * $h, 3), round($tot[$n - 1], 2)];
        }
        return array_merge($out, ['hours' => round($n * $h, 2), 'pts' => $pts, 'max' => round($tot[0], 2), 'hCharge' => round($charge * $h, 2),
            'hLimit' => $limitKw ? round($atLim * $h, 2) : null, 'hHalf' => $limitKw ? round($half * $h, 2) : null,
            'avgCharge' => $charge ? round($sumCharge / $charge, 2) : null]);
    }

    // ------------------------------------------------------------------ Ladevorgänge

    /**
     * Ladevorgänge (Anstecken bis Abstecken), die im Zeitraum beginnen, neueste zuerst. Energie: Zählerzuwachs je Stunde,
     * auf die Vorgänge des Ladepunkts nach ihrer Ladezeit in dieser Stunde verteilt. Gedrosselt: Zeit am Budget des
     * Standorts oder am Limit der Säule, während der Ladepunkt aktiv geladen hat.
     * @param string|null $pointId nur dieser Ladepunkt (Auswahl wird dann ignoriert)
     */
    public static function Sessions(array $meta, $reader, string $type, int $off, string $scopeStr, int $now, ?string $pointId = null, int $limit = 200): array
    {
        [$P, $end] = self::period($type, $off, $now);
        $sc = EVReport::ParseScope($meta, $scopeStr);
        $pts = $pointId === null ? self::scopedPoints($meta, $sc) : array_values(array_filter(EVReport::Points($meta), function ($p) use ($pointId) {
            return (string) $p['id'] === $pointId;
        }));
        $limCache = [];
        $limOf = function (int $varX, int $since, int $a, int $b) use ($reader, &$limCache) {
            $k = $varX . '|' . $a . '|' . $b;
            if (!array_key_exists($k, $limCache)) {
                $limCache[$k] = EVReport::limitIntervals($reader, $varX, $since, $a, $b);
            }
            return $limCache[$k];
        };
        $all = [];
        $hasLoad = false;
        $hasLimit = false;
        foreach ($pts as $p) {
            $a = max($P['start'], (int) $p['detailSince']);
            if ($p['detailSince'] <= 0 || $end <= $a || empty($p['varB'])) {
                continue;
            }
            $qEnd = min($now, $P['end'] + self::FOLLOW);
            $iv = EVStats::Intervals($reader->Logged((int) $p['varB'], $a, $qEnd), $reader->StateBefore((int) $p['varB'], $a), $a, $qEnd);
            $ivL = empty($p['varL']) ? null
                : EVStats::Intervals($reader->Logged((int) $p['varL'], $a, $qEnd), $reader->StateBefore((int) $p['varL'], $a), $a, $qEnd);
            $hasLoad = $hasLoad || $ivL !== null;
            // Zeiten am Limit: Säule (mit Limit) und Standort (mit Budget)
            $site = $meta[$p['site']];
            $sa = EVReport::saeuleOf($meta, $p['site'], $p['saeule']);
            $l1 = !empty($sa['limitKw']) ? $limOf((int) ($sa['varX'] ?? 0), (int) $site['detailSince'], $a, $qEnd) : null;
            $l2 = !empty($site['budgetKw']) ? $limOf((int) ($site['varX'] ?? 0), (int) $site['detailSince'], $a, $qEnd) : null;
            $lim = $l1 === null && $l2 === null ? null : EVStats::Union($l1 ?? [], $l2 ?? []);
            $hasLimit = $hasLimit || $lim !== null;

            // Energie je Stunde auf die Belegt-Intervalle verteilen (auch solche, die vor dem Zeitraum begannen)
            $hourly = empty($p['varE']) ? [] : $reader->HourlyEnergy((int) $p['varE'], $a - 3600, $qEnd);
            $kwh = array_fill(0, count($iv), 0.0);
            foreach ($hourly as $t => $e) {
                $t = (int) $t;
                if ($e <= 0) {
                    continue;
                }
                $w = [];
                foreach ($iv as $i => $x) {
                    $span = [[max($x[0], $t), min($x[1], $t + 3600)]];
                    if ($span[0][1] <= $span[0][0]) {
                        continue;
                    }
                    $w[$i] = $ivL === null ? $span[0][1] - $span[0][0] : EVStats::Seconds(EVStats::Intersect($span, $ivL));
                }
                if (!array_sum($w)) {
                    // Zuwachs ohne Ladezeit in der Stunde (Zählerstand kommt eine Minute später): Vorgang, der gerade endete
                    $w = [];
                    foreach ($iv as $i => $x) {
                        $ov = min($x[1] + 300, $t + 3600) - max($x[0], $t - 300);
                        if ($ov > 0) {
                            $w[$i] = $ov;
                        }
                    }
                }
                $sw = array_sum($w);
                foreach ($w as $i => $v) {
                    if ($sw > 0) {
                        $kwh[$i] += $e * $v / $sw;
                    }
                }
            }
            foreach ($iv as $i => $x) {
                if (!$x[2] || $x[0] >= $end || $x[0] < $a) {
                    continue;   // begann vor dem Zeitraum bzw. danach
                }
                $open = $x[1] >= $qEnd && $qEnd >= $now;
                $span = [[$x[0], $x[1]]];
                $load = $ivL === null ? null : EVStats::Seconds(EVStats::Intersect($span, $ivL));
                $all[] = [
                    'pt' => (string) $p['id'], 'site' => $p['site'], 'siteName' => $p['siteName'], 'saeuleName' => $p['saeuleName'], 'name' => (string) $p['name'],
                    's' => $x[0], 'e' => $open ? null : $x[1], 'kwh' => empty($p['varE']) ? null : round($kwh[$i], 2),
                    'load' => $load, 'idle' => $load === null ? null : max(0, $x[1] - $x[0] - $load),
                    'thr' => $lim === null || $ivL === null ? null : EVStats::Seconds(EVStats::Intersect(EVStats::Intersect($span, $ivL), $lim))
                ];
            }
        }
        usort($all, function ($x, $y) {
            return $y['s'] <=> $x['s'];
        });
        // Verteilungen über alle Vorgänge (nicht nur die angezeigten)
        $arrive = array_fill(0, 24, 0);
        $en = array_fill(0, count(self::SES_KWH) + 1, 0);
        $du = array_fill(0, count(self::SES_DUR) + 1, 0);
        $thrN = 0;
        foreach ($all as $x) {
            $arrive[(int) date('G', $x['s'])]++;
            if ($x['e'] === null) {
                continue;
            }
            if ($x['kwh'] !== null) {
                $en[self::bin($x['kwh'], self::SES_KWH)]++;
            }
            $du[self::bin(($x['e'] - $x['s']) / 3600, self::SES_DUR)]++;
            if (($x['thr'] ?? 0) >= 60) {
                $thrN++;
            }
        }
        return ['key' => self::key($type, $off, $scopeStr) . ($pointId === null ? '' : '|' . $pointId), 'level' => $sc['level'],
            'total' => count($all), 'list' => array_slice($all, 0, $limit), 'hasLoad' => $hasLoad, 'hasLimit' => $hasLimit, 'throttled' => $thrN,
            'dist' => ['arrive' => $arrive, 'kwh' => $en, 'dur' => $du, 'kwhBins' => self::SES_KWH, 'durBins' => self::SES_DUR]];
    }

    private static function bin(float $v, array $edges): int
    {
        foreach ($edges as $i => $e) {
            if ($v < $e) {
                return $i;
            }
        }
        return count($edges);
    }

    // ------------------------------------------------------------------ Details eines Ladepunkts

    public static function Point(array $meta, $reader, string $type, int $off, string $scopeStr, int $now, string $pointId): ?array
    {
        [$P, $end] = self::period($type, $off, $now);
        $p = null;
        foreach (EVReport::Points($meta) as $x) {
            if ((string) $x['id'] === $pointId) {
                $p = $x;
            }
        }
        if ($p === null) {
            return null;
        }
        $energy = [];
        $days = EVReport::energyDays($reader, $p, $P['start'], $end);
        foreach ($P['buckets'] as $b) {
            $k = 0.0;
            $any = false;
            foreach ($days as $d => $v) {
                if ($d >= $b['s'] && $d < $b['e']) {
                    $k += $v;
                    $any = true;
                }
            }
            $energy[] = ['x' => $b['x'], 't' => $b['t'], 's' => $b['s'], 'kwh' => round($k, 3), 'future' => $b['s'] > $now, 'nodata' => !$any];
        }
        [$iv, $from, $to] = EVReport::intervals($reader, $p, $P['start'], $end);
        $perPt = [];
        if ($to > $from) {
            $perPt[] = ['iv' => $iv, 'ivL' => empty($p['varL']) ? null : EVReport::intervals($reader, $p, $P['start'], $end, 'varL')[0], 'from' => $from, 'to' => $to];
        }
        return ['key' => self::key($type, $off, $scopeStr) . '|' . $pointId, 'id' => $pointId,
            'label' => $p['siteName'] . ' · ' . $p['saeuleName'] . ' · ' . $p['name'], 'unit' => $P['unit'],
            'energy' => $energy, 'cal' => EVReport::Calendar($perPt, $P, $end),
            'ses' => self::Sessions($meta, $reader, $type, $off, $scopeStr, $now, $pointId)];
    }

    /** Kennung, an der die Kachel erkennt, zu welcher Ansicht eine Antwort gehört */
    public static function key(string $type, int $off, string $scopeStr): string
    {
        return $type . '|' . $off . '|' . $scopeStr;
    }
}
