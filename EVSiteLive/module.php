<?php

/**
 * EV Standort live - IP-Symcon Modul
 * ----------------------------------
 * Kachel mit dem Live-Stand eines Standorts aus der EV Auswertung (Leistung, Budget, je Wallbox Status,
 * Strom, Sollwert und Energie der Sitzung). Gedacht für Standorte mit eigenem Symcon, deren Datensammler
 * an die Zentrale liefert. Nur Anzeige. Die Auswertung stößt die Kachel bei jeder Lieferung an (EVSL_Update).
 */
class EVSiteLive extends IPSModule
{
    private const EVAW_GUID = '{FD2A745A-12F8-1A48-40AD-D84F70819EFF}';

    public function Create()
    {
        parent::Create();
        $this->RegisterPropertyInteger('Analytics', 0);
        $this->RegisterPropertyString('Site', '');
        $this->SetVisualizationType(self::VisuType());
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->SetVisualizationType(self::VisuType());
        $this->SetStatus($this->CheckConfig());
        $this->Update();
    }

    private function CheckConfig(): int
    {
        $a = $this->ReadPropertyInteger('Analytics');
        if (!$a || !IPS_InstanceExists($a) || IPS_GetInstance($a)['ModuleInfo']['ModuleID'] !== self::EVAW_GUID || $this->ReadPropertyString('Site') === '') {
            return 104;
        }
        return $this->Source() === null ? 201 : 102;
    }

    /** Meta und Live-Stand aus der Auswertung, null wenn es den Standort dort nicht gibt */
    private function Source(): ?array
    {
        $a = $this->ReadPropertyInteger('Analytics');
        $site = $this->ReadPropertyString('Site');
        if (!$a || $site === '' || !IPS_InstanceExists($a) || !function_exists('EVAW_GetLive')) {
            return null;
        }
        $r = json_decode((string) @EVAW_GetLive($a, $site), true);
        return is_array($r) && !empty($r['meta']) ? $r : null;
    }

    /** Aufbereitete Werte für die Kachel */
    private function View(): array
    {
        $src = $this->Source();
        if ($src === null) {
            $site = $this->ReadPropertyString('Site');
            return ['ok' => false, 'msg' => $site === '' ? 'Bitte in der Instanz EV Auswertung und Standort wählen.' : 'Standort ' . $site . ' ist bei der EV Auswertung nicht bekannt.'];
        }
        $meta = $src['meta'];
        $live = is_array($src['live'] ?? null) ? $src['live'] : [];
        $byId = [];
        foreach ($live['points'] ?? [] as $p) {
            $byId[(string) $p['id']] = $p;
        }
        $stations = [];
        foreach ($meta['saeulen'] ?? [] as $sa) {
            $socks = [];
            $pw = 0.0;
            foreach ($sa['points'] ?? [] as $p) {
                $l = $byId[(string) $p['id']] ?? null;
                $kw = (float) ($l['kw'] ?? 0);
                $pw += $kw;
                $socks[] = ['name' => (string) $p['name'], 'mode' => (string) ($l['mode'] ?? 'offline'), 'power' => round($kw, 2),
                    'act' => $l['a'] ?? null, 'set' => $l['set'] ?? null, 'energy' => $l['kwh'] ?? null, 'prio' => $l['prio'] ?? null];
            }
            $stations[] = ['name' => (string) ($sa['name'] ?? $sa['id']), 'power' => round($pw, 2), 'limitKw' => $sa['limitKw'] ?? null, 'sockets' => $socks];
        }
        return [
            'ok' => true, 'site' => (string) ($meta['name'] ?? $this->ReadPropertyString('Site')), 'source' => (string) ($meta['sourceLabel'] ?? ''),
            'power' => $live['power'] ?? null, 'active' => $live['active'] ?? null,
            'budgetA' => $live['budgetA'] ?? null, 'usedA' => $live['usedA'] ?? null, 'budgetKw' => $live['budgetKw'] ?? ($meta['budgetKw'] ?? null),
            'age' => isset($live['received']) ? max(0, time() - (int) $live['received']) : null, 'offlineAfter' => (int) ($src['offlineAfter'] ?? 60),
            'stations' => $stations
        ];
    }

    /** Kachel neu zeichnen. Ruft die EV Auswertung nach jeder Lieferung dieses Standorts auf. Öffentlich: EVSL_Update($id) */
    public function Update()
    {
        $this->UpdateVisualizationValue(json_encode($this->View()));
    }

    public function GetVisualizationTile()
    {
        $html = @file_get_contents(__DIR__ . '/module.html');
        if ($html === false) {
            return '<div style="padding:8px">module.html fehlt.</div>';
        }
        $json = json_encode($this->View());
        return str_replace('%%INITIAL%%', $json === false ? '{}' : $json, $html);
    }

    /** Standortauswahl aus der gewählten Auswertung */
    public function GetConfigurationForm()
    {
        $form = json_decode((string) @file_get_contents(__DIR__ . '/form.json'), true);
        if (!is_array($form)) {
            return '{"elements":[]}';
        }
        $opts = [['caption' => '– bitte wählen –', 'value' => '']];
        $a = $this->ReadPropertyInteger('Analytics');
        if ($a && IPS_InstanceExists($a) && function_exists('EVAW_GetLive')) {
            $all = json_decode((string) @EVAW_GetLive($a, ''), true);
            foreach ($all['sites'] ?? [] as $code => $name) {
                $opts[] = ['caption' => $name . ' (' . $code . ')', 'value' => (string) $code];
            }
        }
        $cur = $this->ReadPropertyString('Site');
        if ($cur !== '' && !in_array($cur, array_column($opts, 'value'), true)) {
            $opts[] = ['caption' => $cur . ' (unbekannt)', 'value' => $cur];
        }
        foreach ($form['elements'] as &$e) {
            if (($e['name'] ?? '') === 'Site') {
                $e['options'] = $opts;
            }
        }
        unset($e);
        $v = $this->View();
        foreach ($form['actions'] as &$e) {
            if (($e['name'] ?? '') === 'Info') {
                $e['caption'] = !$v['ok'] ? $v['msg'] : ($v['age'] === null ? 'Noch kein Live-Stand empfangen.'
                    : 'Letzter Live-Stand vor ' . $v['age'] . ' s · ' . count($v['stations']) . ' Wallbox(en)' . ($v['power'] !== null ? ' · ' . number_format((float) $v['power'], 1, ',', '.') . ' kW' : ''));
            }
        }
        unset($e);
        return json_encode($form);
    }

    private static function VisuType(): int
    {
        return defined('INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN') ? (int) constant('INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN') : 1;
    }
}
