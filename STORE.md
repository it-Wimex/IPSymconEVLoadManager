# Store-Texte (IP-Symcon Module Store)

Kurzbeschreibung, Beschreibung und Versionshinweise zum Kopieren in den Module Store.
Bei jeder groesseren Aenderung oben bei den Versionshinweisen ergaenzen und die Beschreibung
nachziehen.

## Kurzbeschreibung

Dynamisches Lastmanagement für Wallboxen, dazu Auswertung von Energie, Belegung und
Lastspitzen über mehrere Standorte.

## Beschreibung

EV Lastmanagement verteilt ein festes Strombudget dynamisch auf mehrere Ladepunkte. Die
Bibliothek liest die vorhandenen Symcon-Variablen der Wallboxen (z. B. Alfen per Modbus) und
schreibt die Sollströme zurück. Sie ist herstellerneutral.

Enthaltene Module:

- **EV Lastmanagement:** verteilt das Budget je Phase auf alle ladenden Autos. Dabei beachtet
  es die Limits je Wallbox und den Vorrang einzelner Ladepunkte. Mit dem Schnellstart bekommt
  ein Auto beim Ladebeginn sofort seinen vollen Anteil. Die Kachel zeigt Budget und Auslastung,
  je Ladepunkt Ist-Strom, Sollwert und Status.
- **EV Datensammler:** liest einen Standort, entweder aus dem Lastmanagement oder aus einem
  ChargePilot per Modbus. Er führt geprüfte Zähler und liefert jede Minute an die
  Auswertung, auf demselben Symcon oder per WebHook an eine Zentrale. Nach Ausfällen liefert
  er nach.
- **EV Auswertung:** zeigt Energie (auch je Uhrzeit), Ladevorgänge als Liste mit Verteilungen,
  Belegung und aktive Ladezeit mit Heatmap, Kalender und Gleichzeitigkeit. Dazu kommen
  Leistungsspitzen gegen Budget mit Lastverlauf je Tag, Lastdauerlinie und ein CSV-Export. Das
  geht für alle Standorte, einen Standort oder eine Wallbox, mit Details je Ladepunkt.
- **EV Standort live:** Live-Kachel eines entfernten Standorts in der Zentrale mit Leistung,
  Budget und je Wallbox Status, Strom und Sollwert.

Hinweis: Sicherheitsrelevante Grenzwerte wie das Budget muss ein Elektriker freigeben.

## Versionshinweise

### 1.4.4 (Build 24)
- Datensammler: Ist die Zentrale nicht erreichbar, wird nicht mehr alle paar Sekunden neu
  gesendet, sondern mit wachsender Pause (1 bis 10 Minuten). Die Daten bleiben gepuffert.
- Datensammler: Live-Takt für neue Instanzen 60 s statt 20 s (weniger Last auf Symcon Connect).

### 1.4.3 (Build 23)
- Lastmanagement: Freies Budget geht an die ladenden Autos bis zu ihrem Maximum. Ein Auto, das
  nach der Anlaufzeit noch nicht voll zieht (z. B. kalter Akku), wird nicht mehr kurz auf den
  Ist-Strom gedrosselt, wenn niemand sonst lädt.

### 1.4.2 (Build 22)
- Auswertung: Ein Ladevorgang über Nacht bleibt ein Vorgang. Meldet die Wallbox beim Lade-Ende
  kurz „frei“ (bis 5 Minuten), zählt das nicht mehr als Abstecken. Gilt auch rückwirkend.

### 1.4.1 (Build 21)
- Lastmanagement: Ein Auto, das weniger Strom zieht als erlaubt (z. B. 16 A bei 11 kW), löst kein
  Pendeln mehr aus. Vorher fielen die anderen Ladepunkte bei knappem Budget immer wieder kurz ab.

### 1.4 (Build 20)
- Auswertung: Energie je Uhrzeit (wann am Tag geladen wird).
- Auswertung: Belegungskalender (jeder Tag einzeln), Gleichzeitigkeit der Ladepunkte und
  Tagesverlauf in 5-Minuten-Schritten.
- Auswertung: Lastdauerlinie und Uhrzeit, zu der das Budget erreicht wird.
- Auswertung: Liste aller Ladevorgänge mit Energie, Ladezeit, Standzeit ohne Laden und
  gedrosselter Zeit, dazu Verteilungen und CSV-Export.
- Auswertung: Details je Ladepunkt zum Aufklappen (Kalender, Ladevorgänge, Verlauf).

### 1.3 (Build 19)
- Lastmanagement: Schnellstart. Beim Ladebeginn gibt es sofort den vollen Anteil, und ein
  Statuswechsel löst nach 1 s eine Regelrunde aus. Abschaltbar, Anlaufzeit einstellbar.
- Auswertung: Der Lastverlauf in „Leistung & Budget“ öffnet sich gleich mit, auch bei „Alle
  Standorte“.
- Auswertung: Der erste Stand eines neuen Zählers zählt nicht mehr als Verbrauch. Der Knopf
  „Zählervariablen neu aggregieren“ repariert bestehende Zähler.
- Neues Modul EV Standort live: Live-Kachel für entfernte Standorte.
- Datensammler: Lieferung per WebHook an einen zentralen Symcon, mit Puffer und Nachlieferung.
- Auswertung: neue Ansicht mit Tabs (umschaltbar), Lastspitzen mit Uhrzeit, Dauer am Budget
  und Lastverlauf je Tag.

### 1.2 (Build 9)
- Auswertung: Auslastung zusätzlich als „davon aktiv geladen“.

### 1.1 (Build 8)
- Neue Module EV Datensammler und EV Auswertung.
- Kacheln ab Symcon 9.1 auch im Vollbild.

### 1.0 (Build 7)
- Erste Version: EV Lastmanagement mit Kachel, Watchdog und Dark/Light-Mode.
