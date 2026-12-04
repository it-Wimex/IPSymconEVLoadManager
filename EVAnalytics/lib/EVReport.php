<?php

/**
 * Baut die Daten fuer die Auswertungs-Kachel und den CSV-Export (ohne Symcon-Abhaengigkeiten).
 *
 * $meta  = Standorte wie im Attribut "Sites" der EV Auswertung:
 *   [ 'ADF' => [ 'name' => 'Arensdorf', 'sourceLabel' => 'EVLM', 'budgetKw' => 13.8|null,
 *                'histSince' => ts, 'detailSince' => ts, 'varP' => id,
 *                'saeulen' => [ [ 'id' => 'ADF-LS01', 'name' => 'Säule 1', 'limitKw' => 13.8|null, 'varP' => id,
 *                                 'points' => [ [ 'id' => 'ADF-LS01-1', 'name' => 'links', 'varE' => id, 'varB' => id, 'varP' => id,
 *                                                 'varL' => id (lädt aktiv, fehlt bei Altbestand) ] ] ] ] ] ]
 *
 * $reader = Objekt mit den Methoden (im Modul ueber AC_*, im Test mit erfundenen Daten):
 *   DailyEnergy(int $varE, int $from, int $to): array  [Tagesbeginn => kWh]
 *   DailyPeak(int $varP, int $from, int $to): array    [Tagesbeginn => ['kw' => Höchstwert, 'at' => Zeitpunkt]]
 *   Logged(int $varB, int $from, int $to): array       aufsteigend [['TimeStamp' => t, 'Value' => bool]]
 *   StateBefore(int $varB, int $ts): bool
 *   Values(int $var, int $from, int $to): array        aufsteigend, Werte unverändert (Lastverlauf)
 *   ValueBefore(int $var, int $ts)                     letzter Wert vor $ts oder null
 *
 * Standort und Säule haben zusätzlich 'varX' (Ja/Nein "am Budget" bzw. "am Säulen-Limit").
 */
final class EVReport
{
    public const LIMIT_HIT = 0.985;   // ab diesem Anteil am Limit gilt die Leistung als "am Budget"
    public const MERGE_GAP = 120;     // Lücken bis 2 Minuten am Limit zählen nicht als Ende der Spitze
    public const SES_GAP = 300;       // Belegt-Lücken bis 5 Minuten sind kein Abstecken (Alfen meldet beim Lade-Ende kurz "E")
    public const SERIES = 8;          // Zeilen mit eigener Farbe im Lastverlauf, weitere bleiben neutral (Name steht dabei)

    // ------------------------------------------------------------------ Auswahl

    /** Alle Ladepunkte flach, mit Standort- und Säulenbezug */
    public static function Points(array $meta): array
    {
        $out = [];
        foreach ($meta as $sk => $site) {
            foreach ($site['saeulen'] ?? [] as $sa) {
                foreach ($sa['points'] ?? [] as $p) {
                    $out[] = $p + [
                        'site' => (string) $sk, 'siteName' => (string) ($site['name'] ?? $sk),
                        'saeule' => (string) $sa['id'], 'saeuleName' => (string) ($sa['name'] ?? $sa['id']),
                        'histSince' => (int) ($site['histSince'] ?? 0), 'detailSince' => (int) ($site['detailSince'] ?? 0)
                    ];
                }
            }
        }
        return $out;
    }

    /** 'all' | 'site:ADF' | 'saeule:ADF:ADF-LS01'; Unbekanntes wird zu 'all' */
    public static function ParseScope(array $meta, string $s): array
    {
        $p = explode(':', $s, 3);
        if (($p[0] ?? '') === 'site' && isset($meta[$p[1] ?? ''])) {
            return ['level' => 'site', 'site' => $p[1]];
        }
        if (($p[0] ?? '') === 'saeule' && isset($meta[$p[1] ?? ''])) {
            foreach ($meta[$p[1]]['saeulen'] ?? [] as $sa) {
                if ($sa['id'] === ($p[2] ?? '')) {
                    return ['level' => 'saeule', 'site' => $p[1], 'saeule' => $p[2]];
                }
            }
        }
        return ['level' => 'all'];
    }

    public static function ScopeString(array $sc): string
    {
        return $sc['level'] === 'site' ? 'site:' . $sc['site'] : ($sc['level'] === 'saeule' ? 'saeule:' . $sc['site'] . ':' . $sc['saeule'] : 'all');
    }

    public static function ScopeOptions(array $meta): array
    {
        $o = [['group' => null, 'v' => 'all', 'l' => 'Alle Standorte']];
        foreach ($meta as $sk => $site) {
            $name = (string) ($site['name'] ?? $sk);
            $o[] = ['group' => $name, 'v' => 'site:' . $sk, 'l' => $name . ' gesamt'];
            foreach ($site['saeulen'] ?? [] as $sa) {
                $o[] = ['group' => $name, 'v' => 'saeule:' . $sk . ':' . $sa['id'], 'l' => $name . ' · ' . ($sa['name'] ?? $sa['id'])];
            }
        }
        return $o;
    }

    public static function inScope(array $p, array $sc): bool
    {
        return $sc['level'] === 'all' || ($p['site'] === $sc['site'] && ($sc['level'] === 'site' || $p['saeule'] === $sc['saeule']));
    }

    public static function saeuleOf(array $meta, string $site, string $id): ?array
    {
        foreach ($meta[$site]['saeulen'] ?? [] as $sa) {
            if ($sa['id'] === $id) {
                return $sa;
            }
        }
        return null;
    }

    // ------------------------------------------------------------------ Bausteine

    /** Energie je Tag eines Ladepunkts, nur Tage mit Daten */
    public static function energyDays($reader, array $p, int $from, int $to): array
    {
        $a = max($from, EVPeriod::Day0(max(1, $p['histSince'])));
        return $to > $a ? $reader->DailyEnergy((int) $p['varE'], $a, $to) : [];
    }

    /**
     * Belegt-Intervalle (bzw. Lädt-Intervalle mit $var = 'varL') eines Ladepunkts im Zeitraum,
     * begrenzt auf die Zeit mit eigenen Daten. Beide nutzen dasselbe Zeitfenster.
     */
    public static function intervals($reader, array $p, int $from, int $to, string $var = 'varB'): array
    {
        $a = max($from, $p['detailSince']);
        if ($p['detailSince'] <= 0 || $to <= $a || empty($p[$var])) {
            return [[], 0, 0];
        }
        if ($var === 'varB') {
            return [self::occupied($reader, (int) $p[$var], $a, $to), $a, $to];
        }
        $log = $reader->Logged((int) $p[$var], $a, $to);
        $iv = EVStats::Intervals($log, $reader->StateBefore((int) $p[$var], $a), $a, $to);
        return [$iv, $a, $to];
    }

    /**
     * Belegt-Intervalle in [$a, $to), kurze Lücken (SES_GAP) geschlossen: Ein Ladevorgang über Nacht, bei dem die Box
     * beim Lade-Ende kurz "frei" meldete, bleibt ein Vorgang. Gelesen wird ab $a - SES_GAP, damit auch eine Lücke kurz
     * vor dem Zeitraum erkannt wird; was davor begann, zählt wie bisher als "begann vor dem Zeitraum".
     */
    public static function occupied($reader, int $varB, int $a, int $to): array
    {
        $f = $a - self::SES_GAP;
        $iv = EVStats::Merge(EVStats::Intervals($reader->Logged($varB, $f, $to), $reader->StateBefore($varB, $f), $f, $to), self::SES_GAP);
        $out = [];
        foreach ($iv as $x) {
            if ($x[1] <= $a) {
                continue;
            }
            $out[] = $x[0] < $a ? [$a, $x[1], false] : $x;
        }
        return $out;
    }

    public static function bucketOf(array $buckets, int $ts): ?int
    {
        foreach ($buckets as $i => $b) {
            if ($ts >= $b['s'] && $ts < $b['e']) {
                return $i;
            }
        }
        return null;
    }

    /** Zeiten am Limit (zusammengefasst) im Zeitraum; null ohne Variable oder Limit */
    public static function limitIntervals($reader, int $varX, int $detailSince, int $from, int $to): ?array
    {
        if ($varX <= 0 || $detailSince <= 0) {
            return null;
        }
        $a = max($from, $detailSince);
        if ($to <= $a) {
            return [];
        }
        $iv = EVStats::Intervals($reader->Logged($varX, $a, $to), $reader->StateBefore($varX, $a), $a, $to);
        return EVStats::Merge($iv, self::MERGE_GAP);
    }

    // ------------------------------------------------------------------ Kachel

    public static function Build(array $meta, $reader, string $type, int $off, string $scopeStr, int $now, array $biz): array
    {
        $today0 = EVPeriod::Day0($now);
        $P = EVPeriod::Build($type, $off, $today0);
        $sc = self::ParseScope($meta, $scopeStr);
        $all = self::Points($meta);
        $pts = array_values(array_filter($all, function ($p) use ($sc) {
            return self::inScope($p, $sc);
        }));
        $histStart = PHP_INT_MAX;
        $setup = PHP_INT_MAX;
        foreach ($meta as $site) {
            if (!empty($site['histSince'])) {
                $histStart = min($histStart, (int) $site['histSince']);
            }
            if (!empty($site['detailSince'])) {
                $setup = min($setup, (int) $site['detailSince']);
            }
        }
        $histStart = $histStart === PHP_INT_MAX ? $now : $histStart;
        $setup = $setup === PHP_INT_MAX ? $now : $setup;
        $end = min($P['end'], $now);   // nichts aus der Zukunft abfragen

        $site = $sc['level'] !== 'all' ? $meta[$sc['site']] : null;
        $sa = $sc['level'] === 'saeule' ? self::saeuleOf($meta, $sc['site'], $sc['saeule']) : null;
        $limitKw = $sc['level'] === 'site' ? ($site['budgetKw'] ?? null) : ($sc['level'] === 'saeule' ? ($sa['limitKw'] ?? null) : null);
        $groupOf = function ($p) use ($sc) {
            return $sc['level'] === 'all' ? $p['siteName'] : ($sc['level'] === 'site' ? $p['saeuleName'] : $p['name']);
        };

        // ---- Energie, Belegung je Ladepunkt
        $energy = [];
        foreach ($P['buckets'] as $b) {
            $energy[] = ['x' => $b['x'], 't' => $b['t'], 's' => $b['s'], 'kwh' => 0.0, 'by' => [], 'ses' => 0,
                'future' => $b['s'] > $now, 'nodata' => true, 'detail' => false];
        }
        $acc = [];
        $heatSec = array_fill(0, 7, array_fill(0, 24, 0));
        $heatSecL = array_fill(0, 7, array_fill(0, 24, 0));
        $heatDays = array_fill(0, 7, 0);
        $hasLoad = false;
        $bizBusy = 0;
        $bizWin = 0;
        $bizLoad = 0;
        $bizWinL = 0;
        $detailDaySet = [];
        $perPt = [];   // je Ladepunkt mit Details: Belegt- und Lädt-Intervalle, Beobachtungszeit
        foreach ($pts as $k => $p) {
            $g = $groupOf($p);
            $a = ['kwh' => 0.0, 'kwhDetail' => 0.0, 'ses' => 0, 'busy' => 0, 'obs' => 0, 'load' => 0, 'lobs' => 0];
            foreach (self::energyDays($reader, $p, $P['start'], $end) as $day => $kwh) {
                $i = self::bucketOf($P['buckets'], (int) $day);
                if ($i === null) {
                    continue;
                }
                $energy[$i]['kwh'] += $kwh;
                $energy[$i]['by'][$g] = ($energy[$i]['by'][$g] ?? 0.0) + $kwh;
                $energy[$i]['nodata'] = false;
                $a['kwh'] += $kwh;
                if ($p['detailSince'] > 0 && $day >= EVPeriod::Day0($p['detailSince'])) {
                    $a['kwhDetail'] += $kwh;
                }
            }
            [$iv, $from, $to] = self::intervals($reader, $p, $P['start'], $end);
            if ($to > $from) {
                $a['obs'] = $to - $from;
                $a['busy'] = EVStats::Seconds($iv);
                $perPt[$k] = ['iv' => $iv, 'ivL' => null, 'from' => $from, 'to' => $to];
                foreach (EVStats::Starts($iv) as $st) {
                    $a['ses']++;
                    $i = self::bucketOf($P['buckets'], $st);
                    if ($i !== null) {
                        $energy[$i]['ses']++;
                    }
                }
                $hs = EVStats::HourSeconds($iv);
                foreach ($hs as $w => $row) {
                    foreach ($row as $h => $sec) {
                        $heatSec[$w][$h] += $sec;
                    }
                }
                $wc = EVStats::WeekdayCounts($from, $to);
                foreach ($wc as $w => $n) {
                    $heatDays[$w] += $n;   // Summe über Ladepunkte = Nenner der Heatmap
                }
                $bizBusy += EVStats::BizSeconds($hs, $biz['from'], $biz['to']);
                $win = EVStats::BizWindowSeconds($from, $to, $biz['from'], $biz['to']);
                $bizWin += $win;
                if (!empty($p['varL'])) {
                    [$ivL] = self::intervals($reader, $p, $P['start'], $end, 'varL');
                    $perPt[$k]['ivL'] = $ivL;
                    $hasLoad = true;
                    $a['load'] = EVStats::Seconds($ivL);
                    $a['lobs'] = $a['obs'];
                    $hsL = EVStats::HourSeconds($ivL);
                    foreach ($hsL as $w => $row) {
                        foreach ($row as $h => $sec) {
                            $heatSecL[$w][$h] += $sec;
                        }
                    }
                    $bizLoad += EVStats::BizSeconds($hsL, $biz['from'], $biz['to']);
                    $bizWinL += $win;
                }
                for ($d = EVPeriod::Day0($from); $d < $to; $d = EVPeriod::AddDays($d, 1)) {
                    $detailDaySet[$d] = true;
                    $i = self::bucketOf($P['buckets'], $d);
                    if ($i !== null) {
                        $energy[$i]['detail'] = true;
                    }
                }
            }
            $acc[$k] = $a;
        }
        foreach ($energy as &$e) {
            $e['kwh'] = round($e['kwh'], 3);
            foreach ($e['by'] as &$v) {
                $v = round($v, 3);
            }
            unset($v);
        }
        unset($e);

        // ---- Leistungsspitzen: Tageshöchstwert mit Uhrzeit, Dauer am Limit aus der Ja/Nein-Variable "am Budget"
        $peaks = [];
        $sitePeaks = null;
        $peakMax = null;
        $peakAt = null;
        $peakSite = null;
        $limitDays = 0;
        $limitSec = null;
        $peakDays = 0;
        foreach ($P['buckets'] as $b) {
            // Alle Standorte: 'pct' = höchste Auslastung des Budgets eines Standorts an diesem Tag, 'site' = welcher
            $peaks[] = ['x' => $b['x'], 't' => $b['t'], 's' => $b['s'], 'kw' => null, 'pct' => null, 'site' => null, 'at' => null, 'day' => null,
                'limitDays' => 0, 'limitSec' => null, 'days' => 0];
        }
        $limitBy = [];   // Zeiten am Limit für „zu welcher Uhrzeit“: je Standort (alle) bzw. die Auswahl
        if ($sc['level'] === 'all') {
            $sitePeaks = [];
            $bestRatio = -1.0;
            $siteIdx = -1;
            foreach ($meta as $sk => $s) {
                $siteIdx++;
                $sp = ['key' => (string) $sk, 'name' => (string) ($s['name'] ?? $sk), 'budget' => $s['budgetKw'] ?? null, 'peak' => null, 'at' => null,
                    'day' => null, 'limitDays' => 0, 'limitSec' => null, 'days' => 0];
                if (!empty($s['varP']) && !empty($s['detailSince'])) {
                    $a = max($P['start'], EVPeriod::Day0((int) $s['detailSince']));
                    foreach ($end > $a ? $reader->DailyPeak((int) $s['varP'], $a, $end) : [] as $day => $pk) {
                        $kw = (float) $pk['kw'];
                        if ($sp['peak'] === null || $kw > $sp['peak']) {
                            $sp['peak'] = $kw;
                            $sp['at'] = (int) $pk['at'];
                            $sp['day'] = (int) $day;
                        }
                        $sp['days']++;
                        $hit = $sp['budget'] && $kw >= self::LIMIT_HIT * $sp['budget'];
                        if ($hit) {
                            $sp['limitDays']++;
                        }
                        $i = self::bucketOf($P['buckets'], (int) $day);
                        if ($i === null) {
                            continue;
                        }
                        $b = &$peaks[$i];
                        $b['days']++;
                        $b['limitDays'] += $hit ? 1 : 0;
                        $ratio = $sp['budget'] ? $kw / $sp['budget'] : null;
                        if ($b['day'] === null || ($ratio !== null && ($b['pct'] === null || $ratio > $b['pct']))) {
                            $b['pct'] = $ratio === null ? null : round($ratio, 4);
                            $b['kw'] = round($kw, 2);
                            $b['site'] = $sp['name'];
                            $b['at'] = (int) $pk['at'];
                            $b['day'] = (int) $day;
                        }
                        unset($b);
                    }
                    $lim = self::limitIntervals($reader, $sp['budget'] ? (int) ($s['varX'] ?? 0) : 0, (int) $s['detailSince'], $P['start'], $end);
                    if ($lim !== null) {
                        $limitBy[] = ['label' => $sp['name'], 'slot' => $siteIdx, 'iv' => $lim];
                    }
                    if ($lim !== null && $sp['peak'] !== null) {
                        $sp['limitSec'] = EVStats::Seconds($lim);
                        foreach ($peaks as $i => &$b) {
                            if ($b['days']) {
                                $b['limitSec'] = ($b['limitSec'] ?? 0) + EVStats::SecondsIn($lim, $P['buckets'][$i]['s'], $P['buckets'][$i]['e']);
                            }
                        }
                        unset($b);
                    }
                }
                if ($sp['peak'] !== null) {
                    $sp['peak'] = round($sp['peak'], 2);
                    $ratio = $sp['budget'] ? $sp['peak'] / $sp['budget'] : 0.0;
                    if ($ratio > $bestRatio) {
                        $bestRatio = $ratio;
                        $peakMax = $sp['peak'];
                        $peakAt = $sp['at'];
                        $peakSite = $sp['name'];
                    }
                    $limitDays += $sp['limitDays'];
                    $peakDays += $sp['days'];
                    if ($sp['limitSec'] !== null) {
                        $limitSec = ($limitSec ?? 0) + $sp['limitSec'];
                    }
                }
                $sitePeaks[] = $sp;
            }
        } else {
            $varP = $sc['level'] === 'site' ? ($site['varP'] ?? 0) : ($sa['varP'] ?? 0);
            $varX = $sc['level'] === 'site' ? ($site['varX'] ?? 0) : ($sa['varX'] ?? 0);
            $a = max($P['start'], EVPeriod::Day0((int) ($site['detailSince'] ?? 0)));
            if ($varP && !empty($site['detailSince']) && $end > $a) {
                foreach ($reader->DailyPeak((int) $varP, $a, $end) as $day => $pk) {
                    $i = self::bucketOf($P['buckets'], (int) $day);
                    if ($i === null) {
                        continue;
                    }
                    $kw = (float) $pk['kw'];
                    if ($peaks[$i]['kw'] === null || $kw > $peaks[$i]['kw']) {
                        $peaks[$i]['kw'] = round($kw, 2);
                        $peaks[$i]['at'] = (int) $pk['at'];
                        $peaks[$i]['day'] = (int) $day;
                    }
                    $peaks[$i]['days']++;
                    $peakDays++;
                    if ($peakMax === null || $kw > $peakMax) {
                        $peakMax = $kw;
                        $peakAt = (int) $pk['at'];
                    }
                    if ($limitKw && $kw >= self::LIMIT_HIT * $limitKw) {
                        $peaks[$i]['limitDays']++;
                        $limitDays++;
                    }
                }
                $lim = self::limitIntervals($reader, $limitKw ? (int) $varX : 0, (int) $site['detailSince'], $P['start'], $end);
                if ($lim !== null) {
                    $limitBy[] = ['label' => $sc['level'] === 'site' ? (string) $site['name'] : (string) ($sa['name'] ?? ''), 'slot' => null, 'iv' => $lim];
                }
                if ($lim !== null && $peakDays) {
                    $limitSec = EVStats::Seconds($lim);
                    foreach ($peaks as $i => &$pk) {
                        if ($pk['days']) {
                            $pk['limitSec'] = EVStats::SecondsIn($lim, $P['buckets'][$i]['s'], $P['buckets'][$i]['e']);
                        }
                    }
                    unset($pk);
                }
            }
            $peakMax = $peakMax === null ? null : round($peakMax, 2);
        }

        // ---- Tabelle
        $sum = function (array $keys) use ($acc) {
            $o = ['kwh' => 0.0, 'kwhDetail' => 0.0, 'ses' => 0, 'busy' => 0, 'obs' => 0, 'load' => 0, 'lobs' => 0];
            foreach ($keys as $k) {
                foreach ($o as $f => $_) {
                    $o[$f] += $acc[$k][$f];
                }
            }
            return $o;
        };
        $row = function (string $label, string $sub, array $o, ?string $drill) {
            $has = $o['obs'] > 0;
            return [
                'label' => $label, 'sub' => $sub, 'kwh' => round($o['kwh'], 3),
                'ses' => $has ? $o['ses'] : null,
                'avgKwh' => $o['ses'] ? round($o['kwhDetail'] / $o['ses'], 3) : null,
                'avgDur' => $o['ses'] ? round($o['busy'] / 3600 / $o['ses'], 3) : null,
                'occ' => $has ? round($o['busy'] / $o['obs'], 4) : null,
                'load' => $o['lobs'] > 0 ? round($o['load'] / $o['lobs'], 4) : null,
                'drill' => $drill
            ];
        };
        $rows = [];
        if ($sc['level'] === 'all') {
            foreach ($meta as $sk => $s) {
                $keys = array_keys(array_filter($pts, function ($p) use ($sk) {
                    return $p['site'] === (string) $sk;
                }));
                $nS = count($s['saeulen'] ?? []);
                $sub = $nS . ($nS === 1 ? ' Säule · ' : ' Säulen · ') . count($keys) . ' Ladepunkte · ' . ($s['sourceLabel'] ?? '');
                $rows[] = $row((string) ($s['name'] ?? $sk), $sub, $sum($keys), 'site:' . $sk);
            }
        } else {
            foreach ($pts as $k => $p) {
                $label = $sc['level'] === 'site' ? $p['saeuleName'] . ' · ' . $p['name'] : $p['name'];
                $rows[] = $row($label, '', $sum([$k]), $sc['level'] === 'site' ? 'saeule:' . $p['site'] . ':' . $p['saeule'] : null)
                    + ['pt' => (string) $p['id'], 'saeule' => 'saeule:' . $p['site'] . ':' . $p['saeule']];
            }
        }
        $T = $sum(array_keys($pts));

        // ---- Vergleich
        $Q = EVPeriod::Previous($P, $today0);
        $prev = null;
        foreach ($pts as $p) {
            foreach (self::energyDays($reader, $p, $Q['start'], min($Q['end'], $now)) as $kwh) {
                $prev = ($prev ?? 0.0) + $kwh;
            }
        }

        // ---- Heatmap (belegt und aktiv geladen, gleicher Nenner)
        $grid = [];
        $gridL = [];
        for ($w = 0; $w < 7; $w++) {
            $r = [];
            $rl = [];
            for ($h = 0; $h < 24; $h++) {
                $r[] = $heatDays[$w] > 0 ? round($heatSec[$w][$h] / ($heatDays[$w] * 3600), 4) : null;
                $rl[] = $heatDays[$w] > 0 ? round($heatSecL[$w][$h] / ($heatDays[$w] * 3600), 4) : null;
            }
            $grid[] = $r;
            $gridL[] = $rl;
        }

        // ---- Tagesverlauf in 5-Minuten-Schritten (gleicher Nenner wie die Heatmap)
        $s5 = null;
        $s5L = null;
        foreach ($perPt as $x) {
            $g5 = EVStats::SlotSeconds($x['iv']);
            $s5 = $s5 === null ? $g5 : self::addGrid($s5, $g5);
            if ($x['ivL'] !== null) {
                $g5 = EVStats::SlotSeconds($x['ivL']);
                $s5L = $s5L === null ? $g5 : self::addGrid($s5L, $g5);
            }
        }
        $grid5 = null;
        $grid5L = null;
        if ($s5 !== null) {
            for ($w = 0; $w < 7; $w++) {
                foreach ($s5[$w] as $i => $sec) {
                    $grid5[$w][$i] = $heatDays[$w] > 0 ? round($sec / ($heatDays[$w] * 300), 3) : null;
                    if ($s5L !== null) {
                        $grid5L[$w][$i] = $heatDays[$w] > 0 ? round($s5L[$w][$i] / ($heatDays[$w] * 300), 3) : null;
                    }
                }
            }
        }

        // ---- Gleichzeitigkeit: je Standort (alle), Standort gesamt und je Säule (Standort) bzw. die Säule
        $simul = [];
        $groupsC = [];
        if ($sc['level'] === 'all') {
            foreach ($meta as $sk => $s) {
                $groupsC[] = [(string) ($s['name'] ?? $sk), function ($p) use ($sk) {
                    return $p['site'] === (string) $sk;
                }];
            }
        } else {
            $nSa = count($site['saeulen'] ?? []);
            if ($sc['level'] === 'site' || $nSa === 0) {
                $groupsC[] = [(string) $site['name'] . ($sc['level'] === 'site' && $nSa > 1 ? ' gesamt' : ''), function ($p) {
                    return true;
                }];
            }
            if ($sc['level'] === 'site' && $nSa > 1 || $sc['level'] === 'saeule') {
                foreach ($site['saeulen'] as $s2) {
                    if ($sc['level'] === 'saeule' && $s2['id'] !== $sc['saeule']) {
                        continue;
                    }
                    $groupsC[] = [(string) ($s2['name'] ?? $s2['id']), function ($p) use ($s2) {
                        return $p['saeule'] === (string) $s2['id'];
                    }];
                }
            }
        }
        foreach ($groupsC as [$label, $f]) {
            $lb = [];
            $ll = [];
            $from = PHP_INT_MAX;
            $to = 0;
            $allL = true;
            foreach ($perPt as $k => $x) {
                if (!$f($pts[$k])) {
                    continue;
                }
                $lb[] = $x['iv'];
                $allL = $allL && $x['ivL'] !== null;
                $ll[] = $x['ivL'] ?? [];
                $from = min($from, $x['from']);
                $to = max($to, $x['to']);
            }
            if (!$lb) {
                continue;
            }
            $cb = EVStats::Concurrency($lb, $from, $to, $biz['from'], $biz['to']);
            $cl = $allL ? EVStats::Concurrency($ll, $from, $to, $biz['from'], $biz['to']) : null;
            $simul[] = ['label' => $label, 'n' => count($lb), 'b' => $cb['all'], 'bb' => $cb['biz'],
                'l' => $cl ? $cl['all'] : null, 'lb' => $cl ? $cl['biz'] : null];
        }

        // ---- Zu welcher Uhrzeit das Limit erreicht wird: Sekunden je Stunde des Tages
        $limitHours = [];
        foreach ($limitBy as $x) {
            $h24 = array_fill(0, 24, 0);
            foreach (EVStats::HourSeconds($x['iv']) as $row) {
                foreach ($row as $h => $sec) {
                    $h24[$h] += $sec;
                }
            }
            $limitHours[] = ['label' => $x['label'], 'slot' => $x['slot'], 'h' => $h24];
        }

        $crumbs = [['l' => 'Alle Standorte', 'v' => 'all']];
        if ($site) {
            $crumbs[] = ['l' => (string) $site['name'], 'v' => 'site:' . $sc['site']];
        }
        if ($sa) {
            $crumbs[] = ['l' => (string) $sa['name'], 'v' => self::ScopeString($sc)];
        }
        $hasDetail = $T['obs'] > 0;

        return [
            'label' => $P['label'], 'partial' => $P['partial'], 'unit' => $P['unit'], 'type' => $P['type'], 'off' => $P['off'],
            'canPrev' => $P['start'] > EVPeriod::Day0($histStart), 'canNext' => $off < 0, 'biz' => $biz,
            'scope' => [
                'level' => $sc['level'], 'value' => self::ScopeString($sc), 'crumbs' => $crumbs,
                'limitKw' => $limitKw, 'limitLabel' => $sc['level'] === 'saeule' ? 'Säulen-Limit' : 'Budget',
                'points' => count($pts), 'note' => $site['note'] ?? null
            ],
            'kpi' => [
                'kwh' => round($T['kwh'], 3), 'prevKwh' => $prev === null ? null : round($prev, 3), 'cmpText' => EVPeriod::CompareText($P),
                'ses' => $hasDetail ? $T['ses'] : null,
                'avgKwh' => $T['ses'] ? round($T['kwhDetail'] / $T['ses'], 3) : null,
                'avgDur' => $T['ses'] ? round($T['busy'] / 3600 / $T['ses'], 3) : null,
                'occ' => $hasDetail ? round($T['busy'] / $T['obs'], 4) : null,
                'bizOcc' => $bizWin > 0 ? round($bizBusy / $bizWin, 4) : null,
                'load' => $T['lobs'] > 0 ? round($T['load'] / $T['lobs'], 4) : null,
                'bizLoad' => $bizWinL > 0 ? round($bizLoad / $bizWinL, 4) : null,
                'peak' => $peakMax, 'peakAt' => $peakAt, 'peakSite' => $peakSite, 'limitDays' => $limitDays, 'limitSec' => $limitSec,
                'detailDays' => $peakDays
            ],
            'energy' => $energy, 'peaks' => $peaks, 'sitePeaks' => $sitePeaks,
            'heat' => ['grid' => $grid, 'gridL' => $hasLoad ? $gridL : null, 'days' => count($detailDaySet),
                'grid5' => $grid5, 'gridL5' => $hasLoad ? $grid5L : null],
            'cal' => self::Calendar(array_values($perPt), $P, $end),
            'simul' => $simul, 'limitHours' => ['days' => count($detailDaySet), 'by' => $limitHours],
            'rows' => $rows, 'scopeOptions' => self::ScopeOptions($meta),
            'source' => ['histStart' => $histStart, 'setup' => $setup]
        ];
    }

    private static function addGrid(array $a, array $b): array
    {
        foreach ($b as $w => $row) {
            foreach ($row as $i => $v) {
                $a[$w][$i] += $v;
            }
        }
        return $a;
    }

    /**
     * Belegungskalender: je Tag des Zeitraums der Anteil belegt bzw. aktiv geladen (über alle Ladepunkte mit Details),
     * in der Wochen- und Monatsansicht zusätzlich je Stunde. null = an diesem Tag/zu dieser Stunde keine Daten.
     * @param array $perPt Liste ['iv' => Belegt-Intervalle, 'ivL' => Lädt-Intervalle|null, 'from', 'to']
     */
    public static function Calendar(array $perPt, array $P, int $end): array
    {
        $hours = $P['unit'] === 'Tag';
        $sb = [];
        $sl = [];
        $ob = [];
        $ol = [];
        $add = function (array &$acc, array $g) {
            foreach ($g as $d => $row) {
                if (!isset($acc[$d])) {
                    $acc[$d] = array_fill(0, 24, 0);
                }
                foreach ($row as $h => $v) {
                    $acc[$d][$h] += $v;
                }
            }
        };
        $hasL = false;
        foreach ($perPt as $x) {
            $obs = EVStats::DayHourSeconds([[$x['from'], $x['to']]]);
            $add($sb, EVStats::DayHourSeconds($x['iv']));
            $add($ob, $obs);
            if ($x['ivL'] !== null) {
                $hasL = true;
                $add($sl, EVStats::DayHourSeconds($x['ivL']));
                $add($ol, $obs);
            }
        }
        $share = function ($v, $o) {
            return $o > 0 ? round(min(1, $v / $o), 3) : null;
        };
        $days = [];
        for ($d = $P['start']; $d < $P['end'] && $d < $end; $d = EVPeriod::AddDays($d, 1)) {
            $o = isset($ob[$d]) ? array_sum($ob[$d]) : 0;
            $oL = isset($ol[$d]) ? array_sum($ol[$d]) : 0;
            $x = ['s' => $d, 'b' => $share(isset($sb[$d]) ? array_sum($sb[$d]) : 0, $o),
                'l' => $hasL ? $share(isset($sl[$d]) ? array_sum($sl[$d]) : 0, $oL) : null];
            if ($hours) {
                $x['h'] = [];
                $x['hl'] = $hasL ? [] : null;
                for ($h = 0; $h < 24; $h++) {
                    $x['h'][] = $share($sb[$d][$h] ?? 0, $ob[$d][$h] ?? 0);
                    if ($hasL) {
                        $x['hl'][] = $share($sl[$d][$h] ?? 0, $ol[$d][$h] ?? 0);
                    }
                }
            }
            $days[] = $x;
        }
        return ['hours' => $hours, 'load' => $hasL, 'days' => $days];
    }

    // ------------------------------------------------------------------ Lastverlauf eines Tages

    /**
     * Lastverlauf eines Tages. Oben die Summe (Höchstwert je Minute) mit Limit und Zeiten am Limit, darunter
     * eine Zeile je Ladepunkt (Standort oder Säule gewählt, gleiche Skala) bzw. je Standort (alle Standorte,
     * jeder mit eigenem Budget und eigenen Zeiten am Budget). Minuten zählen ab Tagesbeginn, Reihen kommen
     * als Wechselliste [[Minute, kW], …] mit 0,1 kW Auflösung. Dazu je Zeile der Status als Abschnitte
     * [[von, bis, 1|2]] (1 = angesteckt ohne Laden, 2 = lädt, frei fehlt); je Standort zählt der höchste Status
     * seiner Ladepunkte, „occ“ nennt dort je Minute die Anzahl ladend und nur angesteckt.
     */
    public static function Day(array $meta, $reader, string $scopeStr, int $day, int $now): ?array
    {
        $sc = self::ParseScope($meta, $scopeStr);
        $first = PHP_INT_MAX;
        foreach ($sc['level'] === 'all' ? array_keys($meta) : [$sc['site']] as $sk) {
            if (!empty($meta[$sk]['detailSince'])) {
                $first = min($first, EVPeriod::Day0((int) $meta[$sk]['detailSince']));
            }
        }
        if ($first === PHP_INT_MAX) {
            return null;
        }
        $today0 = EVPeriod::Day0($now);
        $d0 = min(max(EVPeriod::Day0($day), $first), $today0);
        $d1 = EVPeriod::AddDays($d0, 1);
        $end = min($d1, $now);
        $upto = max(0, (int) ceil(($end - $d0) / 60));   // Minuten mit Daten, heute nur bis jetzt

        // Stand am Ende jeder Minute (das Archiv speichert nur Änderungen)
        $minutes = function (int $var) use ($reader, $d0, $end, $upto) {
            $v = (float) ($reader->ValueBefore($var, $d0) ?? 0.0);
            $rows = $var > 0 ? $reader->Values($var, $d0, $end) : [];
            $n = count($rows);
            $k = 0;
            $out = [];
            for ($i = 0; $i < $upto; $i++) {
                $lim = $d0 + ($i + 1) * 60;
                while ($k < $n && (int) $rows[$k]['TimeStamp'] < $lim) {
                    $v = (float) $rows[$k]['Value'];
                    $k++;
                }
                $out[] = $v;
            }
            return $out;
        };
        // Ja/Nein-Variable als Stand am Ende jeder Minute
        $flags = function (int $var) use ($reader, $d0, $end, $upto) {
            if ($var <= 0) {
                return array_fill(0, $upto, false);
            }
            $v = $reader->StateBefore($var, $d0);
            $rows = $reader->Logged($var, $d0, $end);
            $n = count($rows);
            $k = 0;
            $out = [];
            for ($i = 0; $i < $upto; $i++) {
                $lim = $d0 + ($i + 1) * 60;
                while ($k < $n && (int) $rows[$k]['TimeStamp'] < $lim) {
                    $v = (bool) $rows[$k]['Value'];
                    $k++;
                }
                $out[] = $v;
            }
            return $out;
        };
        // Status je Minute: 0 frei, 1 angesteckt ohne Laden, 2 lädt (ohne „lädt aktiv“-Variable: belegt und ab 0,1 kW)
        $status = function (array $p, array $kw) use ($flags, $upto) {
            $b = $flags((int) ($p['varB'] ?? 0));
            $l = empty($p['varL']) ? null : $flags((int) $p['varL']);
            $out = [];
            for ($i = 0; $i < $upto; $i++) {
                $ch = $l === null ? ($b[$i] && ($kw[$i] ?? 0) >= EVStats::LADEN_KW) : $l[$i];
                $out[] = $ch ? 2 : ($b[$i] ? 1 : 0);
            }
            return $out;
        };
        $runs = function (array $st) {
            $o = [];
            $n = count($st);
            for ($i = 0; $i < $n;) {
                $j = $i;
                while ($j < $n && $st[$j] === $st[$i]) {
                    $j++;
                }
                if ($st[$i] > 0) {
                    $o[] = [$i, $j, $st[$i]];
                }
                $i = $j;
            }
            return $o;
        };
        // Zeiten am Limit wie in der Auswertung des Zeitraums: Minuten ab 98,5 %, Lücken bis 2 Minuten überbrückt
        $segsOf = function (array $m, ?float $limitKw) {
            if (!$limitKw) {
                return [[], null];
            }
            $iv = [];
            foreach ($m as $i => $v) {
                if ($v >= self::LIMIT_HIT * $limitKw) {
                    $iv[] = [$i * 60, ($i + 1) * 60];
                }
            }
            $segs = [];
            $min = 0;
            foreach (EVStats::Merge($iv, self::MERGE_GAP) as $x) {
                $segs[] = [intdiv($x[0], 60), intdiv($x[1], 60)];
                $min += intdiv($x[1] - $x[0], 60);
            }
            return [$segs, $min];
        };
        $enc = function (array $m) {
            $o = [];
            $last = null;
            foreach ($m as $i => $v) {
                $r = round($v, 1);
                if ($r !== $last) {
                    $o[] = [$i, $r];
                    $last = $r;
                }
            }
            return $o;
        };
        $kwh = function (array $points) use ($reader, $d0, $d1) {
            $sum = 0.0;
            foreach ($points as $p) {
                $sum += array_sum($reader->DailyEnergy((int) ($p['varE'] ?? 0), $d0, $d1));
            }
            return $sum;
        };

        // Zeilen; die Farbe hängt am Eintrag (Position), nicht an der Rangfolge
        $lanes = [];
        if ($sc['level'] === 'all') {
            $idx = 0;
            foreach ($meta as $sk => $site) {
                $slot = $idx++;
                if (empty($site['detailSince'])) {
                    continue;
                }
                $pts = [];
                foreach ($site['saeulen'] ?? [] as $s2) {
                    foreach ($s2['points'] ?? [] as $p) {
                        $pts[] = $p;
                    }
                }
                $m = $minutes((int) ($site['varP'] ?? 0));
                $lim = isset($site['budgetKw']) ? (float) $site['budgetKw'] : null;
                [$sg, $lm] = $segsOf($m, $lim);
                $st = array_fill(0, $upto, 0);
                $cl = array_fill(0, $upto, 0);
                $cb = array_fill(0, $upto, 0);
                foreach ($pts as $p) {
                    foreach ($status($p, $minutes((int) ($p['varP'] ?? 0))) as $i => $x) {
                        $st[$i] = max($st[$i], $x);
                        $cl[$i] += $x === 2 ? 1 : 0;
                        $cb[$i] += $x === 1 ? 1 : 0;
                    }
                }
                $occ = [];
                $last = null;
                for ($i = 0; $i < $upto; $i++) {
                    if ($last !== [$cl[$i], $cb[$i]]) {
                        $last = [$cl[$i], $cb[$i]];
                        $occ[] = [$i, $cl[$i], $cb[$i]];
                    }
                }
                $lanes[] = ['id' => (string) $sk, 'name' => (string) ($site['name'] ?? $sk), 'slot' => $slot < self::SERIES ? $slot : null, 'm' => $m,
                    'kwh' => $kwh($pts), 'limitKw' => $lim, 'segs' => $sg, 'limitMin' => $lm, 'drill' => 'site:' . $sk,
                    'st' => $runs($st), 'occ' => $occ, 'n' => count($pts)];
            }
            $tot = array_fill(0, $upto, 0.0);
            foreach ($lanes as $l) {
                foreach ($l['m'] as $i => $v) {
                    $tot[$i] += $v;
                }
            }
            $limitKw = null;
            $label = 'Alle Standorte';
        } else {
            $site = $meta[$sc['site']];
            $sa = $sc['level'] === 'saeule' ? self::saeuleOf($meta, $sc['site'], $sc['saeule']) : null;
            $idx = 0;
            foreach ($site['saeulen'] ?? [] as $s2) {
                foreach ($s2['points'] ?? [] as $p) {
                    $slot = $idx++;
                    if ($sa && $s2['id'] !== $sa['id']) {
                        continue;
                    }
                    $m = $minutes((int) ($p['varP'] ?? 0));
                    $lanes[] = ['id' => (string) $p['id'], 'name' => $sa ? (string) $p['name'] : $s2['name'] . ' · ' . $p['name'],
                        'slot' => $slot < self::SERIES ? $slot : null, 'm' => $m, 'kwh' => $kwh([$p]), 'st' => $runs($status($p, $m))];
                }
            }
            $tot = $minutes((int) ($sa ? ($sa['varP'] ?? 0) : ($site['varP'] ?? 0)));
            $limitKw = $sa ? ($sa['limitKw'] ?? null) : ($site['budgetKw'] ?? null);
            $label = $sa ? $site['name'] . ' · ' . $sa['name'] : (string) $site['name'];
        }

        $pi = null;
        foreach ($tot as $i => $v) {
            if ($v > 0 && ($pi === null || $v > $tot[$pi])) {
                $pi = $i;
            }
        }
        [$segs, $limitMin] = $segsOf($tot, $limitKw === null ? null : (float) $limitKw);
        $out = [];
        foreach ($lanes as $l) {
            $o = ['id' => $l['id'], 'name' => $l['name'], 'slot' => $l['slot'], 'pts' => $enc($l['m']),
                'peak' => round($l['m'] ? max($l['m']) : 0.0, 2), 'atPeak' => $pi === null ? null : round($l['m'][$pi], 2), 'kwh' => round($l['kwh'], 2),
                'st' => $l['st']];
            if ($sc['level'] === 'all') {
                $o += ['limitKw' => $l['limitKw'], 'segs' => $l['segs'], 'limitMin' => $l['limitMin'], 'drill' => $l['drill'], 'occ' => $l['occ'], 'n' => $l['n']];
            }
            $out[] = $o;
        }

        return [
            'scope' => self::ScopeString($sc), 'level' => $sc['level'], 'day' => $d0, 'len' => intdiv($d1 - $d0, 60), 'upto' => $upto,
            'label' => $label, 'limitKw' => $limitKw, 'limitLabel' => $sc['level'] === 'saeule' ? 'Säulen-Limit' : 'Budget',
            'total' => $enc($tot), 'peak' => $pi === null ? null : ['m' => $pi, 'kw' => round($tot[$pi], 2)],
            'segs' => $segs, 'limitMin' => $limitMin, 'lanes' => $out,
            'prev' => $d0 > $first ? EVPeriod::AddDays($d0, -1) : null, 'next' => $d0 < $today0 ? $d1 : null
        ];
    }

    // ------------------------------------------------------------------ CSV

    /** Semikolon, Dezimalkomma, UTF-8 mit BOM, damit Excel Umlaute und Zahlen richtig öffnet */
    public static function Csv(array $meta, $reader, string $type, int $off, string $scopeStr, string $mode, int $now): array
    {
        $today0 = EVPeriod::Day0($now);
        $P = EVPeriod::Build($type, $off, $today0);
        $sc = self::ParseScope($meta, $scopeStr);
        $pts = array_values(array_filter(self::Points($meta), function ($p) use ($sc) {
            return self::inScope($p, $sc);
        }));
        $end = min($P['end'], $now);
        $f2 = function ($v) {
            return $v === null ? '' : number_format((float) $v, 2, ',', '');
        };
        $ds = function (int $t) {
            return date('d.m.Y', $t);
        };
        $esc = function (string $s) {
            return preg_match('/[;"\r\n]/', $s) ? '"' . str_replace('"', '""', $s) . '"' : $s;
        };
        $L = [];
        if ($mode === 'vorgaenge') {
            $res = EVDetail::Sessions($meta, $reader, $type, $off, $scopeStr, $now, null, PHP_INT_MAX);
            $f0 = function ($sec) {
                return $sec === null ? '' : (string) (int) round($sec / 60);
            };
            $L[] = 'Standort;Säule;Ladepunkt;Beginn;Ende;Energie kWh;Standzeit h;Lädt h;Steht ohne Laden h;Am Budget beim Laden min';
            foreach (array_reverse($res['list']) as $x) {
                $L[] = implode(';', [$esc($x['siteName']), $esc($x['saeuleName']), $esc($x['name']), date('d.m.Y H:i', $x['s']),
                    $x['e'] === null ? 'läuft' : date('d.m.Y H:i', $x['e']), $f2($x['kwh']),
                    $f2((($x['e'] ?? $now) - $x['s']) / 3600), $x['load'] === null ? '' : $f2($x['load'] / 3600),
                    $x['idle'] === null ? '' : $f2($x['idle'] / 3600), $f0($x['thr'])]);
            }
        } elseif ($mode === 'summen') {
            $L[] = 'Standort;Säule;Ladepunkt;Von;Bis;Energie kWh;Ladevorgänge;Ø kWh je Vorgang;Ø Dauer h;Belegt h;Auslastung %;Lädt aktiv h;Aktiv geladen %';
            foreach ($pts as $p) {
                $kwh = array_sum(self::energyDays($reader, $p, $P['start'], $end));
                $kwhDet = 0.0;
                foreach (self::energyDays($reader, $p, $P['start'], $end) as $day => $v) {
                    if ($p['detailSince'] > 0 && $day >= EVPeriod::Day0($p['detailSince'])) {
                        $kwhDet += $v;
                    }
                }
                [$iv, $from, $to] = self::intervals($reader, $p, $P['start'], $end);
                $has = $to > $from;
                $ses = $has ? count(EVStats::Starts($iv)) : null;
                $busy = $has ? EVStats::Seconds($iv) : null;
                $hasL = $has && !empty($p['varL']);
                $load = $hasL ? EVStats::Seconds(self::intervals($reader, $p, $P['start'], $end, 'varL')[0]) : null;
                $L[] = implode(';', [
                    $esc($p['siteName']), $esc($p['saeuleName']), $esc($p['name']), $ds($P['start']), $ds(EVPeriod::AddDays(EVPeriod::Day0($end - 1), 0)),
                    $f2($kwh), $ses === null ? '' : (string) $ses, $ses ? $f2($kwhDet / $ses) : '', $ses ? $f2($busy / 3600 / $ses) : '',
                    $has ? $f2($busy / 3600) : '', $has ? $f2($busy / ($to - $from) * 100) : '',
                    $hasL ? $f2($load / 3600) : '', $hasL ? $f2($load / ($to - $from) * 100) : ''
                ]);
            }
        } else {
            $L[] = ($P['unit'] === 'Tag' ? 'Datum' : 'Monat') . ';Standort;Säule;Ladepunkt;Energie kWh;Ladevorgänge;Belegt h;Lädt aktiv h';
            $perPoint = [];
            foreach ($pts as $k => $p) {
                $perPoint[$k] = [self::energyDays($reader, $p, $P['start'], $end), self::intervals($reader, $p, $P['start'], $end),
                    empty($p['varL']) ? null : self::intervals($reader, $p, $P['start'], $end, 'varL')[0]];
            }
            foreach ($P['buckets'] as $b) {
                if ($b['s'] > $now) {
                    continue;
                }
                foreach ($pts as $k => $p) {
                    [$days, [$iv, $from, $to], $ivL] = $perPoint[$k];
                    $kwh = 0.0;
                    $any = false;
                    foreach ($days as $day => $v) {
                        if ($day >= $b['s'] && $day < $b['e']) {
                            $kwh += $v;
                            $any = true;
                        }
                    }
                    if (!$any) {
                        continue;
                    }
                    $det = $to > $from && $b['e'] > $from && $b['s'] < $to;
                    $ses = 0;
                    $busy = 0;
                    $load = 0;
                    if ($det) {
                        foreach ($iv as $x) {
                            if ($x[2] && $x[0] >= $b['s'] && $x[0] < $b['e']) {
                                $ses++;
                            }
                            $busy += max(0, min($x[1], $b['e']) - max($x[0], $b['s']));
                        }
                        foreach ($ivL ?? [] as $x) {
                            $load += max(0, min($x[1], $b['e']) - max($x[0], $b['s']));
                        }
                    }
                    $L[] = implode(';', [
                        $P['unit'] === 'Tag' ? $ds($b['s']) : date('m.Y', $b['s']),
                        $esc($p['siteName']), $esc($p['saeuleName']), $esc($p['name']),
                        $f2($kwh), $det ? (string) $ses : '', $det ? $f2($busy / 3600) : '', $det && $ivL !== null ? $f2($load / 3600) : ''
                    ]);
                }
            }
        }
        $tag = $sc['level'] === 'all' ? 'alle' : ($sc['level'] === 'site' ? $sc['site'] : $sc['saeule']);
        $name = preg_replace('/[^A-Za-z0-9ÄÖÜäöüß_-]+/u', '-', 'ev-auswertung_' . $tag . '_' . $P['label'] . '_' . $mode) . '.csv';
        return ['filename' => $name, 'text' => "\xEF\xBB\xBF" . implode("\r\n", $L) . "\r\n", 'count' => count($L) - 1];
    }
}
