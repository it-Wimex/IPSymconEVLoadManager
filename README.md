# EV Lastmanagement (IP-Symcon Modul)

Dynamisches Lastmanagement (Water-Filling) fuer mehrere Ladepunkte in IP-Symcon,
mit eigener Kachel-Visualisierung fuer Gesamtbudget und jeden einzelnen Ladepunkt.
Dazu kommen EV Datensammler und EV Auswertung (Energie, Belegung, Lastspitzen und
Lastverlauf ueber mehrere Standorte, CSV-Export) sowie EV Standort live (Live-Kachel
entfernter Standorte in der Zentrale).

Herstellerneutral: das Modul liest vorhandene Symcon-Variablen (z. B. deine
Alfen-Modbus-Variablen) und schreibt die Sollwerte per `RequestAction` zurueck.

Store-Texte und Versionshinweise: [STORE.md](STORE.md).

## Struktur
```
IPSymconEVLoadManager/
  library.json
  EVLoadManager/
    module.json      Modul-Definition (Prefix EVLM, Typ 3/Device)
    module.php       Regel-Logik + Variablen + HTML-SDK-Kachel
    form.json        Konfigurationsformular
    locale.json      Uebersetzungen
    module.html      Visualisierungs-Kachel (HTML SDK)
  EVDataCollector/   EV Datensammler (Prefix EVDS): liest einen Standort, liefert an die Auswertung
    lib/             Zaehlerlogik, Quellen, Minuten-Datensaetze (ohne Symcon testbar)
    tools/           ChargePilot-Einrichtung.php: legt Ordner und ModBus-Adressen fuer den Datensammler an
  EVAnalytics/       EV Auswertung (Prefix EVAW): Archiv, Auswertungs-Kachel, CSV-Export
    lib/             Zeitraeume, Belegung, Bericht, Archivzugriff
  EVSiteLive/        EV Standort live (Prefix EVSL): Live-Kachel eines Standorts aus der EV Auswertung
  EVAgent/           EV Standort-Agent: Lastmanagement + Datensammler ohne Symcon-Lizenz (PHP-Dienst)
  tests/             Tests ohne Symcon (php tests/run.php, php tests/sim/run_sim.php)
```

## Installation
1. Ordner `IPSymconEVLoadManager` als Git-Repo pushen ODER lokal ablegen.
2. In IP-Symcon: Kern-Instanzen -> **Modules** (Module Control) -> **Hinzufuegen**
   -> Git-URL (oder bei lokaler Ablage den Pfad) angeben.
   Fuer lokale Entwicklung kann der Ordner auch direkt in das Symcon-
   `modules`-Verzeichnis kopiert werden (Symcon danach neu laden).
3. Neue Instanz anlegen: **EV Lastmanagement**.

## Konfiguration
- **Gesamtbudget pro Phase (A):** Dauer-Belastbarkeit des Lade-Stromkreises
  minus Reserve (NICHT der Hausanschluss). Vom Elektriker bestaetigen lassen.
- **Mindeststrom:** 6 A (darunter laedt kein Auto).
- **Regelintervall:** 10-15 s empfohlen (hoechstens 30 s wegen des Alfen-Watchdogs).
- **Schnellstart** (Standard an): Beginnt ein Auto zu laden, bekommt es sofort seinen vollen
  Anteil am freien Budget statt erst den Mindeststrom und eine Runde spaeter mehr. Das gilt fuer
  die **Anlaufzeit** (Standard 60 s); danach regelt wieder der Ist-Strom (Ist + Headroom), ein
  Auto mit weniger Strom gibt den Rest frei, **aber nur, wenn ein anderer Ladepunkt ihn braucht**.
  Budget, das nach der Verteilung noch frei ist, bekommen alle ladenden Punkte bis zu ihrem Maximum
  (seit 1.4.3). Ein Auto, das allein laedt und nach der Anlaufzeit noch nicht voll zieht (kalter
  Akku), faellt so nicht mehr kurz auf Ist + 2 A. Ausserdem loest jeder Statuswechsel (z. B. `B2` ->
  `C2`) nach 1 s eine Regelrunde aus, statt auf den Timer zu warten. Budget, Saeulenlimit und
  Vorrang gelten unveraendert. Was danach noch an Verzoegerung bleibt: Abfrageintervall des
  Modbus-Status (5 s empfohlen) und die Zeit, die das Auto zum Hochregeln braucht.
- **Hysterese / Headroom:** Headroom MUSS groesser als Hysterese sein
  (Standard 2 A / 1 A), sonst pendelt ein selbstbegrenzendes Auto. Ist + Headroom wird auf
  ganze Ampere **aufgerundet** (seit 1.4.1). Vorher wurde abgerundet: Ein Auto, das bei 15,9 A
  sein Maximum hat, bekam 17 A, die "will mehr"-Schwelle lag bei 16,0 A, und jeder Messwert von
  16,0 A nahm den anderen Ladepunkten fuer eine Runde ihren Anteil weg.
- **Watchdog Valid-Time:** wenn > 0, wird die Alfen-Valid-Time-Variable
  zyklisch aufgefrischt (Failsafe). 0 = aus.
- **Ladepunkte (Liste):** pro Ladepunkt die Symcon-Variablen waehlen:
  - Status (Alfen Reg 1201, String wie `C2`/`B2`) - optional; fehlt sie,
    wird "laedt" aus dem Ist-Strom (> 0,5 A) abgeleitet.
  - Strom L1/L2/L3 (Alfen Reg 320/322/324, Float).
  - **Sollwert (Alfen Reg 1210, Float, schreibbar!)** - Aktion muss aktiv sein.
  - Watchdog (Alfen Reg 1208) - optional.

## Visualisierung
Die Instanz bietet eine Kachel (HTML SDK): Gesamtbudget-Balken mit Auslastung
und Gesamtleistung, darunter je Ladepunkt ein Balken (Ist gefuellt, Soll als
Markierung) mit Status-Badge und Leistung. Zusaetzlich stehen alle Werte als
Variablen (Budget, Zugeteilt, Frei, aktive Ladepunkte, Leistung sowie je
Ladepunkt Status/Sollwert/Leistung) fuer eigene Visualisierungen bereit.

## Oeffentliche Funktion
```php
EVLM_Balance(<InstanceID>);   // eine Regelrunde sofort ausfuehren
EVLM_Kick(<InstanceID>);      // dasselbe, setzt den Schnellstart-Timer zurueck (intern)
```

## EV Datensammler und EV Auswertung
Zwei weitere Module werten die Ladesaeulen ueber laengere Zeit aus: Energie,
Ladevorgaenge, Auslastung (belegt und davon aktiv geladen) mit Heatmap, Leistungsspitzen gegen Budget bzw.
Saeulen-Limit und CSV-Export, wahlweise fuer alle Standorte, einen Standort oder
eine Saeule.

**EV Datensammler** (eine Instanz je Standort)
- Quelle **EVLM-Instanz**: Saeulen, Ladepunkte, Variablen, Budget und Limits
  kommen aus deren Konfiguration.
- Quelle **ChargePilot**: Ordner mit normalen Symcon-ModBus-Instanzen
  (ModBus Address oder ModBus Device), je Saeule ein Unterordner, darin je
  Ladepunkt ein Unterordner. Pflicht je Ladepunkt: Status (12328), Leistung
  (12304), Energie (12324); optional Strom L1 (12306) und Soll-Strom (12374).
  Jeder weitere Ladepunkt: Adresse + 256. Optional im Unterordner `Standort`:
  4108 (Anzahl Ladepunkte) und 4112 (Hauptsicherung, ergibt das Budget).
  Lesefunktion 4, ByteOrder 0 (Big-Endian), keine Schreibadresse.
  „Ordner einlesen“ erkennt Ladepunkt und Wert an der Leseadresse, „Zuordnung
  uebernehmen“ legt sie fest. Aendert der ChargePilot die Zahl der Ladepunkte,
  haelt der Datensammler an (Status 205), bis neu eingelesen wird.
- Fuehrt je Ladepunkt einen geprueften Zaehler (Ausreisser und Zaehlertausch
  werden abgefangen) und schickt jede Minute einen Datensatz sowie den
  Live-Stand. Ungelieferte Datensaetze bleiben im Puffer und werden nachgeholt.
- „Alte Historie uebernehmen“ uebergibt die bisher archivierten Zaehlerstaende
  des EVLM einmalig an die Auswertung; ein zweiter Lauf verdoppelt nichts.
- Kennungen wie `ADF-LS01-1` haengen an der Statusvariable, nicht an der
  Listenposition. Umsortieren vermischt keine Historie.

**EV Auswertung** (eine Instanz, z. B. in der Zentrale)
- Legt je Standort eine Kategorie mit archivierten Variablen an: je Ladepunkt
  Zaehler (Aggregation Zaehler), Belegt, Leistung und Laedt aktiv, dazu Leistung
  je Saeule und Standort.
- Auslastung: belegt = Fahrzeug angesteckt; davon aktiv geladen = Status „Laedt“
  wie im Lastmanagement und mindestens 0,1 kW. Beides haelt der Datensammler bei
  kurzen Verbindungsausfaellen. Fuer Daten von vor Version 1.2 rechnet die
  Auswertung „aktiv geladen“ einmalig aus Belegt und Leistung nach (beim
  Uebernehmen vorgemerkt, beim Aufraeumen drei Ladepunkte je Minute).
- Leistungsspitzen mit Uhrzeit (aus `MaxTime` der Tagesaggregation) und Dauer am
  Budget bzw. Saeulen-Limit. Dafuer fuehrt die Auswertung je Standort und Saeule
  die Ja/Nein-Variable „Am Budget“ (ab 98,5 % des Limits, Luecken bis 2 Minuten
  ueberbrueckt); bestehende Daten werden einmalig aus der Leistung nachgerechnet.
- Lastverlauf eines Tages (Vorwahl: Spitzentag, Klick auf einen Spitzen-Balken
  oder ‹ › waehlt den Tag): gestapelt je Ladepunkt, Gesamtleistung, Budgetlinie,
  Zeiten am Budget mit Dauer, Aufteilung zur Spitze je Ladepunkt (kW, Anteil,
  Ø waehrend der Zeit am Budget, Energie am Tag).
- Kachel mit Zeitraum (Woche, Monat, Jahr, 12 Monate), Auswahl und CSV-Export.
  Der CSV-Link laeuft ueber `/hook/evauswertung/csv` und gilt 5 Minuten.
- Geschaeftszeiten fuer die Auslastung einstellbar (Standard Mo-Fr 7-18 Uhr).
- Neue Ansicht (Vorschau, `view2.html`) mit Tabs Uebersicht, Energie, Belegung, Leistung & Budget,
  Ladevorgaenge und Ladepunkte. Einstellung „Darstellung der Kachel“: umschaltbar (Standard,
  Schalter oben in der Kachel, jedes Geraet merkt sich die Wahl), nur klassisch oder nur neu.
  Zusammengesetzt wird die Kachel in `lib/EVTile.php`. Im Tab Leistung & Budget geht der
  Lastverlauf gleich mit auf (letzter Tag im Zeitraum, an dem geladen wurde), auch bei
  „Alle Standorte“; Klick auf einen Balken oder ‹ › waehlt einen anderen Tag.
- Weitere Auswertungen der neuen Ansicht (seit 1.4):
  - Energie: **Energie je Uhrzeit** als Anteil an der Energie im Zeitraum (Stundenaggregation der Zaehler).
  - Belegung: **Kalender** (Woche/Monat: jeder Tag eine Zeile mit 24 Stunden, Jahr: ein Kaestchen je Tag),
    **Gleichzeitigkeit** (Zeitanteil mit 0, 1, 2 … gleichzeitig belegten bzw. ladenden Ladepunkten,
    Geschaeftszeiten oder rund um die Uhr; je Standort bzw. Standort gesamt und je Saeule) und der
    Tagesverlauf eines Wochentags in 5-Minuten-Schritten.
  - Leistung & Budget: **Lastdauerlinie** (Woche/Monat aus Minutenwerten, Jahr aus dem Hoechstwert je
    5 Minuten; bei „Alle Standorte“ die gleichzeitige Summe ohne Budget) und **Uhrzeit am Budget**
    (Ø Minuten am Budget je Stunde des Tages, bei allen Standorten je Standort gestapelt).
  - Ladevorgaenge: **Liste** der neuesten 200 Vorgaenge im Zeitraum (Beginn, Ende, Energie, Standzeit,
    laedt, steht ohne Laden, gedrosselt) und Verteilungen von Ankunft, Energie und Standzeit. Ein Vorgang
    reicht vom Anstecken bis zum Abstecken und zaehlt zu dem Zeitraum, in dem er beginnt. Ist der Ladepunkt
    hoechstens 5 Minuten „frei“, gilt das nicht als Abstecken (`EVReport::SES_GAP`): Alfen meldet beim
    Lade-Ende kurz den Status E, sonst wurde ein Vorgang ueber Nacht zu zwei Vorgaengen. Die Energie kommt
    aus dem Zaehlerzuwachs je Stunde, verteilt nach der Ladezeit in dieser Stunde. „Gedrosselt“ = Minuten,
    in denen der Standort am Budget oder die Saeule am Limit war, waehrend dieser Ladepunkt geladen hat.
    Alle Vorgaenge gibt es im Export „Ladevorgaenge“.
  - Ladepunkte: Zeile anklicken klappt die Details auf (Energie im Zeitraum, Belegungskalender, seine
    Ladevorgaenge); „Saeule oeffnen“ wechselt wie bisher zur Saeule.
  - Diese Teile holt die Kachel erst, wenn der Tab offen ist (`EVAW`-Aktionen `Hours`, `Duration`,
    `Sessions`, `Point`); Rechnung in `lib/EVDetail.php`.
- Zaehlervariablen ignorieren Nullwerte zwischen zwei Staenden (AC_SetCounterIgnoreZeros).
  Die beim Anlegen geloggte 0 ganz vorne zaehlt Symcon trotzdem als Startwert; sie wird vor
  der Neuaggregation geloescht (siehe unten).
  Bestehende Variablen werden beim Uebernehmen umgestellt und neu aggregiert; Knopf
  „Zaehlervariablen neu aggregieren“ fuer den Fall unplausibler Energiewerte.

**Lieferung an einen zentralen Symcon**
- Im Datensammler unter „Lieferung an einen zentralen Symcon“ Adresse und Schluessel eintragen,
  dann geht die Lieferung per POST an `/hook/evauswertung/ingest` der Zentrale statt an eine
  EV Auswertung auf demselben Symcon. Puffer und Nachlieferung bleiben gleich.
- Ist die Zentrale nicht erreichbar, wartet der Datensammler vor dem naechsten Versuch 1, 2, 4, 8,
  dann jeweils 10 Minuten (seit 1.4.4, vorher bei jeder Abfrage alle paar Sekunden). Eine geaenderte
  Einstellung oder „Live-Stand senden“ versucht es sofort. Der Live-Takt steht neu auf 60 s
  (bestehende Instanzen behalten ihren Wert).
- **Symcon Connect hat ein festes Limit von 100 Neuverbindungen am Tag** (seit Symcon 7.0, nicht
  einstellbar, Ruecksetzen nach 24 h oder per Neustart). Wenn der Standort die Zentrale ueber das
  Firmennetz erreicht, besser `http://IP:3777` statt der Connect-Adresse eintragen.
- In der EV Auswertung unter „Entfernte Standorte“ je Kuerzel einen Schluessel freigeben
  (Kopf `X-EV-Key`). Ein Schluessel gilt nur fuer sein Kuerzel.
- Als Adresse genuegt die Connect-Adresse der Zentrale bzw. `http://IP:3777`, der Pfad wird
  ergaenzt. Weiterleitungen (z. B. http auf https) verfolgt der Datensammler nicht, er meldet sie.
- Ein neuer Zaehler wird nach seinem ersten Wert einmal neu aggregiert, damit der Sprung von 0 auf
  den Zaehlerstand nicht als Energie des ersten Tages zaehlt. Vorher wird die 0, die Symcon beim
  Anlegen ins Archiv schreibt, geloescht: „Nullwerte ignorieren“ greift nur zwischen zwei Staenden,
  eine 0 ganz vorne zaehlt Symcon sonst auch nach einer Neuaggregation als Startwert. Das gilt
  auch fuer den Knopf „Zaehlervariablen neu aggregieren“ (repariert bestehende Zaehler).
- Live-Kachel fuer die Startseite der Zentrale: Instanz „EV Standort live“ anlegen, EV Auswertung
  und Standort waehlen. Zeigt Leistung, Budget und je Wallbox Status, Strom, Sollwert und Energie
  der Sitzung, nur Anzeige. Die Auswertung aktualisiert die Kachel bei jeder Lieferung; kommt
  laenger als „Standort gilt als ohne Verbindung nach“ nichts, zeigt sie „keine Verbindung seit …“.

## Standorte ohne Symcon-Lizenz: EV Standort-Agent
Wo nur Ladesaeulen zu verwalten sind, braucht es kein Symcon. Der Agent in `EVAgent/` ist ein
PHP-Dienst fuer Linux (oder Windows). Er fuehrt EV Lastmanagement und EV Datensammler unveraendert
auf einem kleinen Symcon-Nachbau aus, spricht die Wallboxen direkt per Modbus TCP an (Alfen,
andere Hersteller ueber eigene Register, ChargePilot nur lesend) und liefert an die EV Auswertung
der Zentrale. Dazu kommt eine lokale Webansicht mit derselben Kachel. Einrichtung und
Konfiguration: [EVAgent/README.md](EVAgent/README.md).

Oeffentliche Funktionen: `EVDS_Sample`, `EVDS_ScanFolder`, `EVDS_ApplyScan`,
`EVDS_ImportHistory`, `EVDS_TestDelivery`, `EVAW_Ingest`, `EVAW_Housekeeping`.

## Tests
Die Rechenteile und beide Module laufen ohne Symcon:
```
php tests/run.php            Einzeltests (Zaehler, Zeitraeume, Belegung, Bericht, Quellen)
php tests/sim/run_sim.php    zwei Tage Betrieb im Symcon-Nachbau (EVLM + ChargePilot)
php tests/sim/run_sim_remote.php   Lieferung per WebHook an die Zentrale (Freigabe, Puffer, Nachlieferung)
php tests/sim/run_sim_evlm.php     Lastmanagement: Ladebeginn mit/ohne Schnellstart, Gruppenlimit, 16-A-Auto
php tests/agent/run_agent.php      EV Standort-Agent gegen nachgebaute Wallboxen und Zentrale
php tests/preview.php        Kachel mit Testdaten nach tests/out/tile-preview.html
```

## Hinweis
Erstellt fuer eine Alfen Eve Double Pro-line (Modbus TCP), aber
herstellerneutral. Sicherheitsrelevante Grenzwerte (Budget) muss ein
Elektriker freigeben. Ohne Gewaehr - vor Produktivbetrieb testen
(klein anfangen, Verhalten beobachten).
