<?php

require_once __DIR__ . '/../EVAnalytics/lib/EVReport.php';
require_once __DIR__ . '/../EVAnalytics/lib/EVDetail.php';
require_once __DIR__ . '/fixtures.php';

$biz = ['from' => 7, 'to' => 18];
$mo = mktime(0, 0, 0, 10, 12, 2026);   // Montag

// ---- Bausteine
$g = EVStats::SlotSeconds([[$mo + 8 * 3600 + 120, $mo + 8 * 3600 + 720]]);
check('5 Minuten: 8.02–8.12 Uhr verteilt', [$g[0][96], $g[0][97], $g[0][98]], [180, 300, 120]);
$g = EVStats::DayHourSeconds([[$mo + 23 * 3600 + 1800, $mo + 86400 + 1800]]);
check('Tag und Stunde: über Mitternacht', [$g[$mo][23], $g[$mo + 86400][0]], [1800, 1800]);
check('Schnittmenge', EVStats::Intersect([[0, 10], [20, 30]], [[5, 25]]), [[5, 10], [20, 25]]);
check('Vereinigung', EVStats::Union([[0, 10]], [[5, 15], [20, 30]]), [[0, 15], [20, 30]]);
$c = EVStats::Concurrency([[[$mo + 9 * 3600, $mo + 10 * 3600]], [[$mo + 9 * 3600 + 1800, $mo + 11 * 3600]]], $mo, $mo + 86400, 7, 18);
check('Gleichzeitigkeit rund um die Uhr', $c['all'], [86400 - 7200, 5400, 1800]);
check('Gleichzeitigkeit Geschäftszeit', $c['biz'], [11 * 3600 - 7200, 5400, 1800]);

// ---- Bericht: neue Teile
$v = EVReport::Build($meta, $r, 'monat', 0, 'all', $now, $biz);
check('Gleichzeitigkeit: je Standort', array_column($v['simul'], 'label'), ['Arensdorf', 'Regenstauf']);
check('Gleichzeitigkeit: Summe = Beobachtungszeit', array_sum($v['simul'][0]['b']), (int) ($now - mktime(0, 0, 0, 10, 1, 2026)));
check('Gleichzeitigkeit: Arensdorf 56 h ein Ladepunkt belegt', $v['simul'][0]['b'][1], 56 * 3600);
check('Uhrzeit am Budget: 9–10 Uhr 46 min, 10–11 Uhr 5 min', [$v['limitHours']['by'][0]['h'][9], $v['limitHours']['by'][0]['h'][10]], [2760, 300]);
check('Kalender: Tage bis heute', count($v['cal']['days']), 14);
check('Kalender: 1.10. 8–9 Uhr halb belegt', $v['cal']['days'][0]['h'][8], 0.5);
check('Kalender: 1.10. Tag', $v['cal']['days'][0]['b'], round(4 / 48, 3));
check('5-Minuten-Verlauf: Mo 8.00 wie Stunde', $v['heat']['grid5'][0][96], round($v['heat']['grid'][0][8], 3));
check('Lässt sich als JSON ausgeben', json_encode($v) !== false, true);
$y = EVReport::Build($meta, $r, 'jahr', 0, 'site:ADF', $now, $biz);
check('Kalender Jahr: nur Tageswerte', [$y['cal']['hours'], isset($y['cal']['days'][0]['h'])], [false, false]);
$s = EVReport::Build($meta, $r, 'monat', 0, 'site:ADF', $now, $biz);
check('Ladepunkte: Kennung je Zeile', array_column($s['rows'], 'pt'), ['ADF-LS01-1', 'ADF-LS01-2']);

// ---- Energie je Uhrzeit
$h = EVDetail::Hours($meta, $r, 'monat', 0, 'all', $now);
check('Uhrzeit: Regenstauf um 9 Uhr', $h['by']['Regenstauf'][9], 200.0);
check('Uhrzeit: Summe = Energie mit Details', $h['kwh'], 410.0);

// ---- Lastdauerlinie
$d = EVDetail::Duration($meta, $r, 'monat', 0, 'site:ADF', $now);
check('Dauerlinie: höchster Wert', $d['max'], 13.8);
check('Dauerlinie: 60 min am Budget', $d['hLimit'], 1.0);
check('Dauerlinie: absteigend', $d['pts'][0][1] >= $d['pts'][count($d['pts']) - 1][1], true);
$da = EVDetail::Duration($meta, $r, 'monat', 0, 'all', $now);
check('Dauerlinie alle Standorte: ohne Budget', $da['limitKw'], null);
$dy = EVDetail::Duration($meta, $r, 'jahr', 0, 'site:ADF', $now);
check('Dauerlinie Jahr: 5-Minuten-Schritte', $dy['step'], 300);

// ---- Ladevorgänge
$x = EVDetail::Sessions($meta, $r, 'monat', 0, 'all', $now);
check('Vorgänge: gleiche Zahl wie im Bericht', $x['total'], $v['kpi']['ses']);
check('Vorgänge: neueste zuerst', $x['list'][0]['s'] >= $x['list'][1]['s'], true);
$adf = array_values(array_filter($x['list'], function ($q) {
    return $q['pt'] === 'ADF-LS01-1';
}));
check('Vorgänge: angesteckt läuft noch', $adf[0]['e'], null);
check('Vorgänge: Energie aus dem Zähler', [$adf[1]['kwh'], $x['list'][0]['kwh']], [10.0, 20.0]);
check('Vorgänge: Ladezeit und Standzeit ohne Laden', [$adf[1]['load'], $adf[1]['idle']], [7200, 7200]);
$fr = array_values(array_filter($adf, function ($q) {
    return $q['s'] === mktime(8, 0, 0, 10, 2, 2026);
}));
check('Vorgänge: 2.10. 46 min am Budget beim Laden', $fr[0]['thr'], 2760);
check('Vorgänge: ein Vorgang gedrosselt', $x['throttled'], 1);
check('Vorgänge: Ankunft 8 und 9 Uhr', [$x['dist']['arrive'][8], $x['dist']['arrive'][9]], [14, 10]);
check('Vorgänge: Liste begrenzt', count(EVDetail::Sessions($meta, $r, 'monat', 0, 'all', $now, null, 5)['list']), 5);
$csv = EVReport::Csv($meta, $r, 'monat', 0, 'all', 'vorgaenge', $now);
check('CSV Ladevorgänge: eine Zeile je Vorgang', $csv['count'], 24);

// ---- Ladepunkt-Details
$p = EVDetail::Point($meta, $r, 'monat', 0, 'site:ADF', $now, 'ADF-LS01-1');
check('Ladepunkt: Bezeichnung', $p['label'], 'Arensdorf · Säule 1 · links');
check('Ladepunkt: Kalender mit Stunden', $p['cal']['hours'], true);
check('Ladepunkt: 1.10. 8–9 Uhr belegt', $p['cal']['days'][0]['h'][8], 1.0);
check('Ladepunkt: nur seine Vorgänge', [$p['ses']['total'], count(array_unique(array_column($p['ses']['list'], 'pt')))], [14, 1]);
check('Ladepunkt: unbekannt', EVDetail::Point($meta, $r, 'monat', 0, 'all', $now, 'XYZ'), null);

// ---- Ladevorgang über Nacht: Box meldet beim Lade-Ende eine Minute "frei" (Baasdorf 3./4.12.)
$o = new StubReader();
$t0 = mktime(17, 0, 0, 12, 3, 2026);
$tb = mktime(2, 23, 0, 12, 4, 2026);
$o->logs[900] = [['TimeStamp' => $t0, 'Value' => true], ['TimeStamp' => $tb, 'Value' => false], ['TimeStamp' => $tb + 60, 'Value' => true],
    ['TimeStamp' => mktime(10, 7, 0, 12, 4, 2026), 'Value' => false]];
$iv = EVReport::occupied($o, 900, mktime(0, 0, 0, 12, 1, 2026), mktime(0, 0, 0, 12, 5, 2026));
check('Über Nacht: kurze Lücke ist kein neuer Vorgang', $iv, [[$t0, mktime(10, 7, 0, 12, 4, 2026), true]]);
$iv = EVReport::occupied($o, 900, mktime(0, 0, 0, 12, 4, 2026), mktime(0, 0, 0, 12, 5, 2026));
check('Über Nacht: Vorgang vom Vortag zählt am 4.12. nicht neu', $iv, [[mktime(0, 0, 0, 12, 4, 2026), mktime(10, 7, 0, 12, 4, 2026), false]]);
$iv = EVReport::occupied($o, 900, $tb + 30, mktime(0, 0, 0, 12, 5, 2026));
check('Über Nacht: Lücke kurz vor Zeitraumbeginn wird auch erkannt', $iv[0][2], false);
$o->logs[900][2]['TimeStamp'] = $tb + 600;   // 10 Minuten frei: echtes Abstecken
check('10 Minuten frei: zwei Vorgänge', count(EVStats::Starts(EVReport::occupied($o, 900, mktime(0, 0, 0, 12, 1, 2026), mktime(0, 0, 0, 12, 5, 2026)))), 2);
