<?php

/**
 * Simulation Etappe 2: Datensammler liefert per HTTP an den WebHook /hook/evauswertung/ingest der
 * EV Auswertung (wie aus einem anderen Symcon oder dem EV Standort-Agent). Prueft Freigabe und
 * Schluessel, Puffer bei Ausfall der Verbindung und Nachlieferung.
 * Aufruf: php tests/sim/run_sim_remote.php
 */

namespace Sim;

date_default_timezone_set('Europe/Berlin');
require __DIR__ . '/stub.php';

set_error_handler(function ($no, $str, $file, $line) {
    if (!(error_reporting() & $no)) {
        return false;
    }
    throw new \ErrorException($str, 0, $no, $file, $line);
});

$root = dirname(__DIR__, 2);
function loadSim(string $file)
{
    $code = file_get_contents($file);
    $code = preg_replace('/^<\?php/', '', $code);
    $code = preg_replace('/^require_once .*;\s*$/m', '', $code);
    $code = str_replace('__DIR__', var_export(dirname($file), true), $code);
    eval('namespace Sim; ' . $code);
}
foreach (['EVDataCollector/lib/EVCounter.php', 'EVDataCollector/lib/EVSource.php', 'EVDataCollector/lib/EVMinute.php',
    'EVAnalytics/lib/EVPeriod.php', 'EVAnalytics/lib/EVStats.php', 'EVAnalytics/lib/EVReport.php', 'EVAnalytics/lib/EVDetail.php', 'EVAnalytics/lib/EVArchiveReader.php', 'EVAnalytics/lib/EVTile.php',
    'EVAnalytics/module.php', 'EVSiteLive/module.php', 'EVDataCollector/module.php'] as $f) {
    loadSim($root . '/' . $f);
}

$fail = 0;
$count = 0;
function check(string $name, $got, $want, float $tol = 1e-6)
{
    global $fail, $count;
    $count++;
    $ok = is_float($want) ? abs((float) $got - (float) $want) <= $tol : $got === $want;
    if (!$ok) {
        $fail++;
        echo "FEHLER  $name\n        erwartet: " . var_export($want, true) . "\n        erhalten: " . var_export($got, true) . "\n";
    }
}
function newVar(int $type, $value, int $parent, string $name, string $ident = ''): int
{
    $id = IPS_CreateVariable($type);
    IPS_SetParent($id, $parent);
    IPS_SetName($id, $name);
    if ($ident !== '') {
        IPS_SetIdent($id, $ident);
    }
    SetValue($id, $value);
    return $id;
}

$S = mktime(0, 0, 0, 10, 12, 2026);
S()['now'] = $S;
$ac = createInstance('{43192F0B-135B-4CE7-A0A7-1475603F3060}', null, 'Archiv');
createInstance('{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}', null, 'WebHook Control', 0, ['Hooks' => '[]']);

// ---------------- Zentrale
$key = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';
$evaw = createInstance('{FD2A745A-12F8-1A48-40AD-D84F70819EFF}', 'Sim\EVAnalytics', 'EV Auswertung', 0,
    ['RemoteSites' => json_encode([['Site' => 'BDF', 'Key' => $key, 'Active' => true], ['Site' => 'ELS', 'Key' => 'elsdorf-schluessel-123456', 'Active' => true]])]);
$mW = S()['mods'][$evaw];

// Netz: Anfrage an den WebHook der Zentrale weiterreichen wie der Symcon-Webserver
$requests = [];
S()['net'] = true;
S()['tries'] = 0;
S()['http'] = function (string $url, array $o) use ($mW, &$requests) {
    S()['tries']++;
    if (!S()['net']) {
        return false;
    }
    $_SERVER = ['REQUEST_URI' => (string) parse_url($url, PHP_URL_PATH), 'REQUEST_METHOD' => $o['method'] ?? 'GET', 'REMOTE_ADDR' => '10.0.0.5'];
    foreach (preg_split('/\r\n/', (string) ($o['header'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $h) {
        [$k, $v] = array_map('trim', explode(':', $h, 2));
        $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
    }
    S()['input'] = (string) ($o['content'] ?? '');
    S()['headers'] = [];
    $m = new \ReflectionMethod($mW, 'ProcessHookData');
    $m->setAccessible(true);
    ob_start();
    $m->invoke($mW);
    $body = ob_get_clean();
    $requests[] = ['status' => preg_grep('#^HTTP/#', S()['headers']) ? array_values(preg_grep('#^HTTP/#', S()['headers']))[0] : '200', 'body' => $body];
    return $body;
};
$call = function (string $method, array $headers, string $body) {
    $h = '';
    foreach ($headers as $k => $v) {
        $h .= "$k: $v\r\n";
    }
    return json_decode((S()['http'])('http://zentrale/hook/evauswertung/ingest', ['method' => $method, 'header' => $h, 'content' => $body]), true);
};

// ---------------- Standort Baasdorf: EVLM-Instanz mit einem Ladepunkt
$evlm = createInstance('{8C1F2A3B-4D5E-6071-8293-A4B5C6D7E8F9}', null, 'EV Lastmanagement', 0, ['Active' => true, 'BudgetA' => 32.0]);
$st = newVar(3, 'A', $evlm, 'Status');
$cur = [newVar(2, 0.0, $evlm, 'L1'), newVar(2, 0.0, $evlm, 'L2'), newVar(2, 0.0, $evlm, 'L3')];
$meter = newVar(2, 500.0, $evlm, 'Zähler');
newVar(2, 0.0, $evlm, 'Zugeteilt', 'Used');
IPS_SetProperty($evlm, 'Groups', json_encode([['Name' => 'Saeule 1', 'Vendor' => 'alfen', 'MaxA' => 32]]));
IPS_SetProperty($evlm, 'ChargePoints', json_encode([['Name' => 'links', 'Group' => 'Saeule 1', 'MaxA' => 32, 'StateVar' => $st,
    'CurL1' => $cur[0], 'CurL2' => $cur[1], 'CurL3' => $cur[2], 'SetVar' => 0, 'EnergyVar' => $meter, 'Prio' => false]]));

$props = ['SiteCode' => 'BDF', 'SiteName' => 'Baasdorf', 'Source' => 'evlm', 'EVLMInstance' => $evlm, 'SampleInterval' => 30,
    'TargetUrl' => 'http://zentrale', 'TargetKey' => 'zu-kurz'];   // nur die Adresse, der Pfad wird ergänzt
$ds = createInstance('{2BA54478-7D6D-155B-129D-20033B7D3C81}', 'Sim\EVDataCollector', 'EV Datensammler BDF', 0, $props);
$mD = S()['mods'][$ds];
check('Wartezeit nach Fehlschlägen: 0, 1, 2, 4, 8, 10, 10 min', array_map(['Sim\\EVDataCollector', 'BackoffSeconds'], [0, 1, 2, 3, 4, 5, 9]),
    [0, 60, 120, 240, 480, 600, 600]);
check('Adresse: Pfad wird ergänzt', [EVDataCollector::IngestUrl('https://abc.ipmagic.de'), EVDataCollector::IngestUrl('https://abc.ipmagic.de/'),
    EVDataCollector::IngestUrl('http://10.0.0.5:3777/hook/evauswertung'), EVDataCollector::IngestUrl(' https://abc.ipmagic.de/hook/evauswertung/ingest '), EVDataCollector::IngestUrl('')],
    ['https://abc.ipmagic.de/hook/evauswertung/ingest', 'https://abc.ipmagic.de/hook/evauswertung/ingest', 'http://10.0.0.5:3777/hook/evauswertung/ingest',
    'https://abc.ipmagic.de/hook/evauswertung/ingest', '']);
check('Schlüssel unter 16 Zeichen: Status 206', S()['status'][$ds], 206);
IPS_SetProperty($ds, 'TargetKey', 'falscher-schluessel-0000');
IPS_ApplyChanges($ds);
check('Adresse statt Instanz: aktiv ohne Auswahl der Auswertung', S()['status'][$ds], 102);

// ---------------- WebHook direkt
$payload = json_encode(['v' => 1, 'site' => 'BDF', 'metaHash' => 'x', 'meta' => null, 'live' => null, 'rec' => []]);
check('WebHook: GET abgelehnt', $call('GET', ['X-EV-Key' => $key], '')['error'] ?? '', 'Nur POST');
check('WebHook: ohne Schlüssel abgelehnt', isset($call('POST', [], $payload)['error']), true);
check('WebHook: Schlüssel eines anderen Standorts abgelehnt', isset($call('POST', ['X-EV-Key' => 'elsdorf-schluessel-123456'], $payload)['error']), true);
check('WebHook: Status 403', end($requests)['status'], 'HTTP/1.1 403 Forbidden');
check('WebHook: nicht freigegebener Standort abgelehnt', isset($call('POST', ['X-EV-Key' => $key], str_replace('BDF', 'XYZ', $payload))['error']), true);
check('WebHook: Bearer geht auch, Struktur wird angefordert', $call('POST', ['Authorization' => 'Bearer ' . $key], $payload), ['ack' => 0, 'needMeta' => true]);
check('WebHook: Schlüssel im Rumpf geht auch', $call('POST', [], json_encode(json_decode($payload, true) + ['key' => $key])), ['ack' => 0, 'needMeta' => true]);
check('WebHook: falscher Schlüssel im Rumpf abgelehnt', isset($call('POST', [], json_encode(json_decode($payload, true) + ['key' => 'x' . $key]))['error']), true);
check('WebHook: CSV-Link weiter erreichbar', strpos((function () use ($mW) {
    $_SERVER = ['REQUEST_URI' => '/hook/evauswertung/csv?t=abc'];
    $_GET = ['t' => 'abc'];
    $m = new \ReflectionMethod($mW, 'ProcessHookData');
    $m->setAccessible(true);
    ob_start();
    $m->invoke($mW);
    return ob_get_clean();
})(), 'abgelaufen') !== false, true);

// ---------------- Betrieb: 1 h falscher Schlüssel, dann 1 h ohne Netz, dann richtig
$kwh = 500.0;
for ($t = $S + 8 * 3600; $t < $S + 12 * 3600; $t += 30) {
    S()['now'] = $t;
    if ($t === $S + 9 * 3600) {
        S()['net'] = false;
        $tries0 = S()['tries'];
    }
    if ($t === $S + 10 * 3600) {
        S()['net'] = true;
        IPS_SetProperty($ds, 'TargetKey', $key);
        IPS_ApplyChanges($ds);
    }
    $charging = $t < $S + 11 * 3600;
    SetValue($st, $charging ? 'C2' : 'B2');
    foreach ($cur as $c) {
        SetValue($c, $charging ? 16.0 : 0.0);
    }
    if ($charging) {
        $kwh += 11.04 * 30 / 3600;
    }
    SetValue($meter, round($kwh, 3));
    $mD->Sample();
    if ($t === $S + 9 * 3600 - 30) {
        check('Falscher Schlüssel: Grund im Datensammler', strpos(S()['attr'][$ds]['LastResult'], 'Schlüssel falsch') !== false, true);
        check('Falscher Schlüssel: Daten bleiben im Puffer', count(json_decode(\file_get_contents(IPS_GetKernelDir() . 'EVDataCollector/' . $ds . '_outbox.json'), true)) >= 59, true);
    }
    if ($t === $S + 10 * 3600 - 30) {
        check('Ohne Netz: Grund im Datensammler', strpos(S()['attr'][$ds]['LastResult'], 'Zentrale nicht erreichbar') !== false, true);
        // ohne Wartezeit wären es 120 Versuche (alle 30 s); mit 1, 2, 4, 8, dann 10 min höchstens 10
        check('Ohne Netz: höchstens 10 Versuche in der Stunde', S()['tries'] - $tries0 <= 10, true);
        check('Ohne Netz: nächster Versuch steht im Datensammler', strpos(S()['attr'][$ds]['LastResult'], 'nächster Versuch') !== false, true);
    }
    if ($t % 60 === 0) {
        $mW->Housekeeping();
    }
}

$sites = json_decode(S()['attr'][$evaw]['Sites'], true);
check('Standort per WebHook angelegt', array_keys($sites), ['BDF']);
check('Kennung', $sites['BDF']['saeulen'][0]['points'][0]['id'], 'BDF-LS01-1');
$box = json_decode(\file_get_contents(IPS_GetKernelDir() . 'EVDataCollector/' . $ds . '_outbox.json'), true);
check('Puffer nachgeliefert', count($box), 0);
$state = json_decode(S()['attr'][$evaw]['SiteState'], true)['BDF'];
check('Alle Minuten angekommen', (int) $state['lastSeq'], (int) S()['attr'][$ds]['Seq']);
$eVar = $sites['BDF']['saeulen'][0]['points'][0]['varE'];
$logged = S()['logged'][$eVar];
check('Zähler: erster Wert aus der Zeit mit falschem Schlüssel', $logged[0]['TimeStamp'] < $S + 9 * 3600, true);
check('Zähler: Energie 3 h × 11,04 kW', end($logged)['Value'] - $logged[0]['Value'], 3 * 11.04, 0.25);
check('Zähler: 0 vom Anlegen vor dem ersten Stand gelöscht', (float) $logged[0]['Value'] > 0, true);
$aggE = array_sum(array_column(AC_GetAggregatedValues(0, $eVar, 1, 0, S()['now'], 0), 'Avg'));
check('Tagesenergie ohne Sprung 0 → Zählerstand (500 kWh)', $aggE, 3 * 11.04, 0.25);
$live = json_decode(S()['attr'][$evaw]['Live'], true)['BDF'];
check('Live-Stand per WebHook', $live['points'][0]['mode'], 'bereit');
// ---------------- Kachel „EV Standort live“ in der Zentrale
$sl = createInstance('{E0F71E8C-46D3-4059-92B0-5655D655A920}', 'Sim\EVSiteLive', 'EV Lastmanagement BDF', 0, ['Analytics' => $evaw, 'Site' => 'BDF']);
check('Live-Kachel: aktiv', S()['status'][$sl], 102);
$tile = S()['mods'][$sl]->GetVisualizationTile();
preg_match('/var state = (\{.*?\}), ageAt/s', $tile, $mm);
$v = json_decode($mm[1] ?? 'null', true);
check('Live-Kachel: Startwerte eingesetzt, eine Wallbox mit Status', [$v['ok'] ?? null, $v['site'] ?? null, $v['stations'][0]['sockets'][0]['mode'] ?? null, $v['age'] !== null], [true, 'Baasdorf', 'bereit', true]);
$before = count(S()['viz'][$sl] ?? []);
S()['now'] += 30;
SetValue($st, 'C2');
foreach ($cur as $c) {
    SetValue($c, 16.0);
}
$mD->Sample();
$push = S()['viz'][$sl] ?? [];
$last = json_decode((string) end($push), true);
check('Live-Kachel: Lieferung stößt die Kachel an, lädt mit 11 kW', [count($push) > $before, $last['stations'][0]['sockets'][0]['mode'] ?? null, round((float) ($last['power'] ?? 0))], [true, 'laden', 11.0]);
IPS_SetProperty($sl, 'Site', 'XYZ');
IPS_ApplyChanges($sl);
check('Live-Kachel: unbekannter Standort', S()['status'][$sl], 201);
check('Live-Kachel: Standortauswahl aus der Auswertung', array_column(json_decode(S()['mods'][$sl]->GetConfigurationForm(), true)['elements'][2]['options'], 'value'), ['', 'BDF', 'XYZ']);
// ---------------- zweite Wallbox kommt dazu, ihr erster Wert ist frisch (die 0 vom Anlegen steht ganz vorne)
$st2 = newVar(3, 'B2', $evlm, 'Status 2');
$cur2 = [newVar(2, 0.0, $evlm, 'L1 2'), newVar(2, 0.0, $evlm, 'L2 2'), newVar(2, 0.0, $evlm, 'L3 2')];
$meter2 = newVar(2, 1307.5, $evlm, 'Zähler 2');
$cps = json_decode(IPS_GetProperty($evlm, 'ChargePoints'), true);
$cps[] = ['Name' => 'rechts', 'Group' => 'Saeule 1', 'MaxA' => 32, 'StateVar' => $st2, 'CurL1' => $cur2[0], 'CurL2' => $cur2[1], 'CurL3' => $cur2[2],
    'SetVar' => 0, 'EnergyVar' => $meter2, 'Prio' => false];
IPS_SetProperty($evlm, 'ChargePoints', json_encode($cps));
for ($i = 0; $i < 20; $i++) {
    S()['now'] += 30;
    foreach (array_merge([$st, $st2, $meter, $meter2], $cur, $cur2) as $v) {
        SetValue($v, GetValue($v));   // Quelle frisch halten
        S()['vars'][$v]['u'] = S()['now'];
    }
    $mD->Sample();
    if (S()['now'] % 60 === 0) {
        $mW->Housekeeping();
    }
}
$sites = json_decode(S()['attr'][$evaw]['Sites'], true);
$e2 = $sites['BDF']['saeulen'][0]['points'][1]['varE'] ?? 0;
check('Zweite Wallbox: Zähler angelegt, erster Stand im Archiv', $e2 && end(S()['logged'][$e2])['Value'] == 1307.5, true);
check('Zweite Wallbox: 0 vom Anlegen gelöscht, neu aggregiert', [S()['logged'][$e2][0]['Value'], in_array($e2, S()['reagg'] ?? [], true)], [1307.5, true]);
check('Zweite Wallbox: Tagesenergie 0 statt Sprung auf 1307,5 kWh', array_sum(array_column(AC_GetAggregatedValues(0, $e2, 1, 0, S()['now'], 0), 'Avg')), 0.0, 0.01);
check('Neuer Zähler nach dem ersten Wert neu aggregiert, nichts mehr offen', json_decode(S()['attr'][$evaw]['Reagg'], true), []);
check('Auswertung meldet Lieferung als angenommen', strpos(S()['attr'][$ds]['LastResult'], 'geliefert') !== false, true);

echo ($fail ? "$fail von $count Prüfungen fehlgeschlagen\n" : "Alle $count Prüfungen der WebHook-Simulation bestanden\n");
exit($fail ? 1 : 0);
