<?php

/**
 * Simulation EV Lastmanagement: Ladebeginn mit und ohne Schnellstart, Auto mit weniger Strom,
 * zweites Auto an derselben Wallbox (Gruppenlimit). Die Autos folgen dem Sollwert sofort,
 * die Statusvariable meldet Wechsel wie ein Modbus-Gerät (VM_UPDATE).
 * Aufruf: php tests/sim/run_sim_evlm.php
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
$code = preg_replace('/^<\?php/', '', file_get_contents($root . '/EVLoadManager/module.php'));
eval('namespace Sim; ' . str_replace('__DIR__', var_export($root . '/EVLoadManager', true), $code));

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
function newVar(int $type, $value, int $parent, string $name): int
{
    $id = IPS_CreateVariable($type);
    IPS_SetParent($id, $parent);
    IPS_SetName($id, $name);
    SetValue($id, $value);
    return $id;
}

/** Wallbox mit zwei Sockets, je Auto: Status, Ströme L1-L3, Sollwert (Reg 1210), Zähler */
function setup(bool $fast, float $budget = 32.0, float $cap = 32.0): array
{
    S()['now'] = mktime(8, 0, 0, 12, 3, 2026);
    $dev = obj(1, 'Alfen', 0);
    $cp = [];
    $list = [];
    foreach (['Links', 'Rechts'] as $n) {
        $p = ['state' => newVar(3, 'A', $dev, "$n Status"), 'cur' => [newVar(2, 0.0, $dev, "$n L1"), newVar(2, 0.0, $dev, "$n L2"), newVar(2, 0.0, $dev, "$n L3")],
            'set' => newVar(2, 0.0, $dev, "$n Soll"), 'meter' => newVar(2, 100.0, $dev, "$n Zähler"), 'carMax' => 32.0];
        $cp[] = $p;
        $list[] = ['Name' => $n, 'Group' => 'Mifu 1', 'MaxA' => 32, 'StateVar' => $p['state'], 'CurL1' => $p['cur'][0], 'CurL2' => $p['cur'][1],
            'CurL3' => $p['cur'][2], 'SetVar' => $p['set'], 'EnergyVar' => $p['meter'], 'Prio' => false];
    }
    $id = createInstance('{8C1F2A3B-4D5E-6071-8293-A4B5C6D7E8F9}', 'Sim\EVLoadManager', 'EV Lastmanagement', 0, [
        'Active' => true, 'BudgetA' => $budget, 'MinA' => 6.0, 'Hyst' => 1.0, 'Headroom' => 2.0, 'MinStep' => 1.0, 'Interval' => 15,
        'FastStart' => $fast, 'StartPhase' => 60,
        'Groups' => json_encode([['Name' => 'Mifu 1', 'Vendor' => 'alfen', 'MaxA' => $cap]]), 'ChargePoints' => json_encode($list)]);
    return [$id, $cp];
}

/** Autos ziehen, was der Sollwert erlaubt (höchstens ihr Maximum), sofern sie laden (C2) */
function cars(array $cp)
{
    foreach ($cp as $p) {
        $carMax = isset($p['slowUntil']) && S()['now'] < $p['slowUntil'] ? $p['slowA'] : $p['carMax'];   // z. B. kalter Akku
        $a = GetValue($p['state']) === 'C2' ? min((float) GetValue($p['set']), $carMax) : 0.0;
        foreach ($p['cur'] as $k => $c) {
            // jitter: Phasenströme eines selbstbegrenzenden Autos schwanken knapp unter seinem Maximum
            $j = isset($p['jitter']) && $a >= $p['carMax'] ? $p['jitter'][$k][intdiv(S()['now'], 15) % count($p['jitter'][$k])] : $a;
            SetValue($c, $j);
        }
    }
}

/** Zeit vergehen lassen: Regeltimer alle 15 s, Kick-Timer nach 1 s, Autos reagieren jede Sekunde */
function run(int $id, array $cp, int $seconds)
{
    $m = S()['mods'][$id];
    for ($i = 0; $i < $seconds; $i++) {
        S()['now']++;
        if ((S()['timer'][$id]['Kick'] ?? 0) > 0) {
            $m->Kick();
        }
        if (S()['now'] % 15 === 0) {
            $m->Balance();
        }
        cars($cp);
    }
}

/** Sekunden ab Ladebeginn, bis der Sollwert $a erreicht ist */
function secondsTo(int $setVar, float $a, int $from): ?int
{
    foreach (S()['writes'][$setVar] ?? [] as [$t, $v]) {
        if ($t >= $from && (float) $v >= $a) {
            return $t - $from;
        }
    }
    return null;
}

// ---------------- Schnellstart an: Ladebeginn → sofort 32 A
[$id, $cp] = setup(true);
check('Schnellstart: Status wird beobachtet', array_keys(S()['msg'][$id] ?? []), [$cp[0]['state'], $cp[1]['state']]);
SetValue($cp[0]['state'], 'B2');
run($id, $cp, 20);
check('Angesteckt (B2): Mindeststrom 6 A', (float) GetValue($cp[0]['set']), 6.0);
$start = S()['now'];
SetValue($cp[0]['state'], 'C2');
check('Statuswechsel löst Regelrunde in 1 s aus', S()['timer'][$id]['Kick'] ?? 0, 1000);
run($id, $cp, 30);
check('Schnellstart: 32 A spätestens 2 s nach Ladebeginn', secondsTo($cp[0]['set'], 32, $start) !== null && secondsTo($cp[0]['set'], 32, $start) <= 2, true);
check('Schnellstart: Auto zieht 32 A', (float) GetValue($cp[0]['cur'][0]), 32.0);
run($id, $cp, 60);
check('Nach der Anlaufzeit bleibt es bei 32 A, solange das Auto sie zieht', (float) GetValue($cp[0]['set']), 32.0);

// zweites Auto an derselben Wallbox: Gruppenlimit 32 A, beide bekommen die Hälfte
SetValue($cp[1]['state'], 'B2');
run($id, $cp, 5);
$start2 = S()['now'];
SetValue($cp[1]['state'], 'C2');
run($id, $cp, 3);
$sum = (float) GetValue($cp[0]['set']) + (float) GetValue($cp[1]['set']);
check('Zweites Auto: sofort beteiligt, Summe hält das Limit (32 A)', [(float) GetValue($cp[1]['set']) >= 16, $sum <= 32.0], [true, true]);
run($id, $cp, 90);
check('Zwei Autos: je 16 A', [(float) GetValue($cp[0]['set']), (float) GetValue($cp[1]['set'])], [16.0, 16.0]);
$max = 0.0;
foreach (S()['writes'][$cp[0]['set']] as $k => [$t, $v]) {
    if ($t >= $start2) {
        $other = 0.0;
        foreach (S()['writes'][$cp[1]['set']] as [$t2, $v2]) {
            if ($t2 <= $t) {
                $other = (float) $v2;
            }
        }
        $max = max($max, (float) $v + $other);
    }
}
check('Zu keinem Zeitpunkt mehr als 32 A zusammen', $max <= 32.0, true);
SetValue($cp[1]['state'], 'A');
run($id, $cp, 20);
check('Zweites Auto weg: erstes wieder 32 A', (float) GetValue($cp[0]['set']), 32.0);

// Auto, das nur 16 A kann: nach der Anlaufzeit Ist + Headroom
SetValue($cp[0]['state'], 'A');
run($id, $cp, 20);
$cp[0]['carMax'] = 16.0;
SetValue($cp[0]['state'], 'B2');
run($id, $cp, 5);
SetValue($cp[0]['state'], 'C2');
run($id, $cp, 3);
check('16-A-Auto: im Anlauf voller Anteil', (float) GetValue($cp[0]['set']), 32.0);
run($id, $cp, 90);
check('16-A-Auto allein: behält das freie Budget (32 A)', (float) GetValue($cp[0]['set']), 32.0);

// Auto, das in der ersten Minute nur 14 A zieht (Baasdorf 09.12.: 6 → 14 → 16 → 32 A), allein an der Säule:
// Der Sollwert darf nach der Anlaufzeit nicht auf Ist + Headroom fallen, solange niemand sonst Budget braucht.
SetValue($cp[0]['state'], 'A');
run($id, $cp, 20);
$cp[0]['carMax'] = 32.0;
SetValue($cp[0]['state'], 'B2');
run($id, $cp, 5);
$start = S()['now'];
$cp[0]['slowUntil'] = $start + 80;
$cp[0]['slowA'] = 14.0;
SetValue($cp[0]['state'], 'C2');
run($id, $cp, 150);
$lo = 99.0;
foreach (S()['writes'][$cp[0]['set']] as [$t, $v]) {
    if ($t >= $start + 2) {
        $lo = min($lo, (float) $v);
    }
}
check('Langsam hochfahrendes Auto allein: Sollwert bleibt 32 A', $lo, 32.0);
check('Langsam hochfahrendes Auto allein: zieht danach 32 A', (float) GetValue($cp[0]['cur'][0]), 32.0);
unset($cp[0]['slowUntil']);

// ---------------- Baasdorf 04.12.2026: Budget 48 A, Säule 64 A, rechts ein 16-A-Auto, dessen Phasen
// zwischen 15,8 und 16,0 A schwanken. Links darf dabei nicht immer wieder auf 24 A fallen.
[$id, $cp] = setup(true, 48.0, 64.0);
$cp[1]['carMax'] = 16.0;
$cp[1]['jitter'] = [[15.77, 15.79], [15.87, 15.86], [15.95, 16.0, 15.97, 15.93]];
foreach ([1, 0] as $k) {
    SetValue($cp[$k]['state'], 'B2');
    run($id, $cp, 5);
    SetValue($cp[$k]['state'], 'C2');
    run($id, $cp, 30);
}
run($id, $cp, 120);
$from = S()['now'];
run($id, $cp, 900);
$lo = 99.0;
foreach (S()['writes'][$cp[0]['set']] as [$t, $v]) {
    if ($t >= $from) {
        $lo = min($lo, (float) $v);
    }
}
check('16-A-Auto mit schwankendem Strom: links 15 min lang nie unter 30 A', $lo, 30.0);
check('16-A-Auto mit schwankendem Strom: rechts Ist + Headroom (18 A)', (float) GetValue($cp[1]['set']), 18.0);

// ---------------- Schnellstart aus: bisheriges Verhalten (erst 6 A, eine Runde später 32 A)
[$id, $cp] = setup(false);
check('Ohne Schnellstart: keine Beobachtung', S()['msg'][$id] ?? [], []);
SetValue($cp[0]['state'], 'B2');
run($id, $cp, 20);
$start = S()['now'];
SetValue($cp[0]['state'], 'C2');
check('Ohne Schnellstart: kein sofortiger Lauf', S()['timer'][$id]['Kick'] ?? 0, 0);
run($id, $cp, 60);
$sec = secondsTo($cp[0]['set'], 32, $start);
check('Ohne Schnellstart: 32 A erst nach mindestens einer Regelrunde', $sec !== null && $sec > 2, true);

echo ($fail ? "$fail von $count Prüfungen fehlgeschlagen\n" : "Alle $count Prüfungen der Lastmanagement-Simulation bestanden\n");
exit($fail ? 1 : 0);
