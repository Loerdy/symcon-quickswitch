# QuickDevice

Kachel für die Kachel-Visualisierung von IP-Symcon für Geräte, die per Befehl gestartet werden, statt an/aus geschaltet: z. B. Kaffeevollautomat, Rasenmäher, Staubsauger oder Geschirrspüler. Je Gerät ein Button, der einen Befehl an eine Aktionsvariable sendet (auch Integer- oder String-Taster wie die Buttons aus Home Assistant), dazu Einstellungen im Pfeil-Menü, Meldungen und ein Statustext.

### Inhaltsverzeichnis

1. [Funktionsumfang](#1-funktionsumfang)
2. [Voraussetzungen](#2-voraussetzungen)
3. [Software-Installation](#3-software-installation)
4. [Einrichten der Instanzen in IP-Symcon](#4-einrichten-der-instanzen-in-ip-symcon)
5. [Statusvariablen und Profile](#5-statusvariablen-und-profile)
6. [Visualisierung](#6-visualisierung)
7. [PHP-Befehlsreferenz](#7-php-befehlsreferenz)

### 1. Funktionsumfang

- Beliebig viele Geräte in einer Kachel, je Gerät ein Button mit Icon oder eigenem Bild.
- **Antippen:** Bietet das Gerät genau einen Befehl (z. B. „Make“), wird er gesendet. Bei mehreren Befehlen (z. B. Start, Pause, Zur Station) öffnet Antippen ein Menü mit allen Befehlen.
- **Rückfrage:** Pro Gerät einstellbar, ob ein Befehl erst nach Bestätigung gesendet wird.
- **Einstellungen (Pfeil-Menü):** Variablen wie Produkt, Stärke, Temperatur oder Wassermenge werden im Menü bedient. Das Menü enthält unten auch die Befehle des Geräts. So lassen sich erst die Einstellungen wählen und dann direkt starten.
- **Meldungen:** Boolean-Variablen wie „Wasser auffüllen“ oder „Schale leeren“. Ist eine Meldung aktiv, wird der Button rot hinterlegt und die Meldung unter dem Button angezeigt (bei mehreren mit „+N“). Alle aktiven Meldungen stehen im Menü.
- **Statustext:** Optional eine beliebige Variable, deren formatierter Wert unter dem Button steht (z. B. gewähltes Produkt oder Betriebszustand).
- **Erreichbarkeit:** Optional eine Boolean-Variable. Ist sie false, wird der Button grau dargestellt und gesperrt.
- Nach dem Senden pulsiert das Icon kurz als Rückmeldung. Ein Gerätezustand wird dabei nicht angenommen. Schlägt der Befehl fehl, wird der Button kurz rot umrandet und eine Meldung ins Meldungsfenster geschrieben.
- Änderungen von Status, Meldungen und Einstellungen werden sofort angezeigt, ohne Polling.

### 2. Voraussetzungen

- IP-Symcon ab Version 9.1
- Kachel-Visualisierung
- Gerät mit einer Aktionsvariable (Boolean, Integer, Float oder String mit Aktion)

### 3. Software-Installation

Über das Module Control folgende URL hinzufügen:

```
https://github.com/Loerdy/symcon-quickswitch
```

### 4. Einrichten der Instanzen in IP-Symcon

Unter „Instanz hinzufügen“ ist das Modul **QuickDevice** (Suche auch nach „Schnellgerät“) zu finden.

__Konfigurationsseite__:

| Name | Beschreibung |
| --- | --- |
| Geräte | Liste der Geräte, Reihenfolge per Ziehen änderbar |
| ↳ Aktionsvariable | Variable mit Aktion, an die der Befehl gesendet wird (z. B. `button_make`) |
| ↳ Zu sendender Wert | Optional; ist ein Wert eingetragen, ist er der einzige Befehl (siehe unten) |
| ↳ Beschriftung | Text unter dem Button; leer = Name des Geräts (übergeordnete Instanz der Aktionsvariable) |
| ↳ Beschriftung anzeigen | Blendet die Beschriftung ein oder aus (als Tooltip bleibt sie erhalten) |
| ↳ Icon | Leer = Icon des ersten Befehls aus der Darstellung, sonst Start-Symbol |
| ↳ Bild | Optionales Medienobjekt (JPEG/PNG, max. 512 KB); ersetzt das Icon |
| ↳ Rückfrage | Befehle erst nach Bestätigung senden |
| ↳ Statusvariable | Optional; formatierter Wert als Text unter dem Button |
| ↳ Erreichbarkeit | Optional; Boolean, bei false ist der Button gesperrt |
| Einstellungen | Je Zeile Gerät (Auswahl der eingetragenen Geräte; neue Geräte erst nach „Änderungen übernehmen“), Einstellungsvariable mit Aktion und optionale Beschriftung |
| Meldungen | Je Zeile Gerät, Boolean-Meldungsvariable, optionale Beschriftung und „Meldung bei false“ |
| Statustext bzw. Meldung | Zeigt die zweite Zeile unter dem Button |
| Ersatz-Kategorie für den Rücksprung | Optional; nur nötig, wenn der Rücksprung über die Browser-Historie nicht möglich ist (siehe Visualisierung) |

__Befehle der Aktionsvariable__ (in dieser Reihenfolge):

1. Ist ein **Wert eingetragen**, ist er der einzige Befehl. Er muss zum Typ passen: `true`/`false` (bzw. `1`/`0`) bei Boolean, eine ganze Zahl bei Integer, eine Zahl bei Float, beliebiger Text bei String. Steht der Wert in der Aufzählung, werden Beschriftung, Icon und Farbe von dort übernommen.
2. Sonst alle Werte der Darstellung **Aufzählung** (bzw. der Assoziationen des Profils).
3. Sonst bei **Boolean** der Wert `true`.
4. Andere Variablen ohne Aufzählung und ohne eingetragenen Wert haben keinen Befehl. Das Gerät gilt dann als ungültig, der Wert wird nicht geraten.

Beispiel Kaffeevollautomat über Home Assistant: `button_make` ist eine Integer-Variable mit der Aufzählung `0 = Make`. Es muss kein Wert eingetragen werden; Antippen sendet `0`. Als Einstellungen eignen sich `select_product`, `select_coffee_strength`, `select_temperature`, `number_water_amount` und `number_milk_foam_amount`, als Meldungen die `binary_sensor_alert_*`-Variablen (true = Problem), als Erreichbarkeit `reachable` und als Statustext z. B. `select_product`.

__Bedienelemente der Einstellungen__ (wie die Zusatzvariablen bei QuickSwitch): Boolean = Umschalter, Aufzählung bzw. Profil mit Assoziationen (auch String) = Buttons, Schieberegler bzw. Profil mit Wertebereich = Schieberegler, Farbe (RGB) = Farbtupfer und Farbton-Regler, String ohne Aufzählung = Textfeld. Andere Variablen werden nicht unterstützt.

Ist ein Eintrag ungültig (Variable gelöscht, ohne Aktion, ohne Befehl, Einstellung bzw. Meldung ohne passendes Gerät oder nicht unterstützt), zeigt die Instanz einen Fehlerstatus mit Details in der Debug-Ausgabe. Ungültige Geräte werden in der Kachel deaktiviert dargestellt; die übrigen bleiben bedienbar.

### 5. Statusvariablen und Profile

Das Modul legt keine Statusvariablen und keine Profile an. Status-, Erreichbarkeits- und Meldungsvariablen sowie die eigenen Bilder werden nur gelesen. Bedient wird ausschließlich über die Aktionen der Aktions- und Einstellungsvariablen (`RequestAction`).

### 6. Visualisierung

Die Instanz wird in der Kachel-Visualisierung als eigene Kachel (HTML-SDK) dargestellt. Farben, Schrift und hell/dunkel richten sich nach dem gewählten Design der Visualisierung. Normalzustand ist grau, aktive Meldungen sind rot. Die Kachel unterstützt das Vollbild der Kachel-Visualisierung (Visualisierungstyp „HTML-SDK mit Vollbild“, seit 9.1); dort steht dem Pfeil-Menü mit den Einstellungen der ganze Bildschirm zur Verfügung. In kleinen Kacheln öffnet der Pfeil die Kachel zusätzlich maximiert (`openObject`, ab Symcon 8.2; die Instanz muss von der Startkategorie der Visualisierung aus erreichbar sein) und zeigt das Menü dort an. Nach dem Schließen des Menüs bzw. dem Senden eines Befehls kehrt die Kachel über die Browser-Historie zur vorherigen Ansicht zurück, in jeder Visualisierung. Das geschieht nur, wenn das Maximieren dort einen Eintrag angelegt hat; sonst springt die Visualisierung zur optionalen Ersatz-Kategorie, ohne diese bleibt die maximierte Ansicht offen.

### 7. PHP-Befehlsreferenz

Das Modul stellt keine eigenen öffentlichen Funktionen bereit. Die Bedienung ist auch per Skript möglich; die Rückfrage gilt nur in der Kachel.

```php
// Befehl 0 an das Gerät mit der Aktionsvariable 12345 senden
IPS_RequestAction($InstanzID, 'Run', json_encode(['device' => 12345, 'value' => 0]));

// Einstellungsvariable 23456 setzen
IPS_RequestAction($InstanzID, 'Setting', json_encode(['variable' => 23456, 'value' => 'Espresso']));
```

Befehle werden nur für verknüpfte, erreichbare Geräte ausgeführt und nur mit Werten, die das Gerät anbietet. Einstellungen nur für zugeordnete Variablen und nur mit gültigen Werten.
