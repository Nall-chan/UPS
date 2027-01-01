[![SDK](https://img.shields.io/badge/Symcon-PHPModul-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FUPS%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.version&label=Modul%20Version&color=blue)](https://community.symcon.de/t/modul-usv-client-mit-visu-kachel/145378)
[![Symcon Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FUPS%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.compatibility.version&suffix=%3E&label=Symcon%20Version&color=green)](https://www.symcon.de/de/service/dokumentation/installation/migrationen/v80-v81-q3-2025/)  
[![License](https://img.shields.io/badge/License-Custom--NC--SA-green.svg)](#10-lizenz)
[![Check Style](https://github.com/Nall-chan/UPS/workflows/Check%20Style/badge.svg)](https://github.com/Nall-chan/UPS/actions)
[![Run Tests](https://github.com/Nall-chan/UPS/workflows/Run%20Tests/badge.svg)](https://github.com/Nall-chan/UPS/actions)  
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](#2-spenden)
[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](#2-spenden)  

# USV NUT <!-- omit in toc -->

Modul der [UPS Library](../README.md), das eine USV an einem Server der [Network UPS Tools (NUT)](https://networkupstools.org/) anzeigt und steuert.  

## Inhaltsverzeichnis <!-- omit in toc -->

- [1. Funktionsumfang](#1-funktionsumfang)
- [2. Voraussetzungen](#2-voraussetzungen)
- [3. Software-Installation](#3-software-installation)
- [4. Einrichten der Instanzen in Symcon](#4-einrichten-der-instanzen-in-symcon)
- [5. Statusvariablen](#5-statusvariablen)
- [6. Visualisierung](#6-visualisierung)
  - [Kachel Visualisierung](#kachel-visualisierung)
  - [WebFront Visualisierung](#webfront-visualisierung)
- [7. PHP-Befehlsreferenz](#7-php-befehlsreferenz)
- [8. Aktionen](#8-aktionen)
- [9. Anhang](#9-anhang)
  - [1. Changelog](#1-changelog)
  - [2. Spenden](#2-spenden)
- [10. Lizenz](#10-lizenz)

## 1. Funktionsumfang

- Liest den Zustand einer USV über den Netzwerkdienst (`upsd`) eines NUT-Servers.
- Zeigt den Zustand (am Netz, auf Batterie, Akku schwach, Akku tauschen, Überlast) und die Messwerte wie Spannungen, Auslastung, Akkuladung und Restlaufzeit.
- Unterscheidet, ob der NUT-Server nicht erreichbar ist (Instanz im Fehlerzustand) oder ob der NUT-Server keine aktuellen Daten der USV hat (Statusvariable „Verbindung zur USV“).
- Zeigt die von der USV gemessene Leistung oder berechnet sie aus Nennleistung und Auslastung.
- Steuert die USV: Selbsttest starten und abbrechen, Piepser schalten und stummschalten, einzelne Ausgänge schalten. Angeboten wird nur, was die USV laut NUT-Server unterstützt.
- Optional: Stammdaten und Einstellungen der USV und Angaben zum NUT-Treiber.
- Eigene Kachel für die Kachel-Visualisierung mit Zustand, Akkuladung, Auslastung und Verlaufsgraphen der Messwerte.
- Die Abfrage erfolgt zyklisch im eingestellten Intervall und über `NUT_RequestState`.

> [!IMPORTANT]
> Kommandos, die den angeschlossenen Geräten den Strom nehmen können (z. B. Last abschalten, USV herunterfahren), sind gesperrt. Sie stehen nur über die Funktion `NUT_SendCommand` zur Verfügung und erst, nachdem sie in der Konfiguration freigegeben wurden. In der Visualisierung werden sie nie als Bedienung angeboten.

> [!NOTE]
> Das Schalten einzelner Ausgänge wurde nur gegen einen nachgebildeten NUT-Server geprüft, nicht an einer USV mit schaltbaren Ausgängen.

## 2. Voraussetzungen

- Symcon ab Version 8.1
- Ein NUT-Server (`upsd`), der vom Symcon-System aus erreichbar ist (`LISTEN` in der `upsd.conf`, Standard-Port `3493`)
- Nur zum Steuern: ein Benutzer in der `upsd.users` des NUT-Servers mit dem Recht für Kommandos (`instcmds`). Zum Lesen ist kein Benutzer nötig.

**Beispiel für einen Benutzer in der `upsd.users`:**

```text
[symcon]
    password = geheim
    instcmds = ALL
```

Statt `ALL` lassen sich bei `instcmds` auch nur einzelne Kommandos erlauben, z. B. `test.battery.start.quick`.

## 3. Software-Installation

Dieses Modul ist Bestandteil der [UPS Library](../README.md#3-software-installation).  

## 4. Einrichten der Instanzen in Symcon

Unter `Instanz hinzufügen` ist das Modul `USV NUT` unter dem Hersteller `NUT` zu finden.  

![Instanz hinzufügen](../imgs/create.png)

**Konfigurationsseite:**

![Konfiguration](imgs/config.png)

| Eigenschaft                   | Name           | Typ     | Standardwert | Beschreibung |
| :---------------------------- | :------------- | :------ | :----------- | :----------- |
| Host                          | Host           | string  |              | Hostname oder IP-Adresse des NUT-Servers. Ohne Eintrag ist die Instanz inaktiv. |
| USV                           | UpsName        | string  |              | Name der USV auf dem NUT-Server (Abschnittsname in der `ups.conf`). Leer = die erste USV des Servers. Das Formular bietet die USVs des Servers zur Auswahl an, sobald der Host übernommen ist. |
| Abfrageintervall              | Interval       | integer | 30           | Abstand der Abfragen in Sekunden, `0` = keine zyklische Abfrage |
| Stammdaten der USV            | ShowDeviceInfo | boolean | true         | Statusvariablen für Hersteller, Modell, Seriennummer, Firmware usw. |
| Einstellungen der USV         | ShowSettings   | boolean | false        | Statusvariablen für die Einstellungen der USV |
| Angaben zum NUT-Treiber       | ShowDriverInfo | boolean | false        | Statusvariablen für Name und Version des Treibers |
| Benutzer                      | User           | string  |              | Benutzer des NUT-Servers für Kommandos. Ohne Benutzer liest die Instanz nur. |
| Passwort                      | Password       | string  |              | Passwort des Benutzers |
| Kritische Kommandos erlauben  | AllowCritical  | boolean | false        | Gibt kritische Kommandos (Last abschalten, Herunterfahren usw.) für die Funktion `NUT_SendCommand` frei |

> [!WARNING]
> Das Abschalten einer der drei Gruppen löscht deren Statusvariablen.

**Experteneinstellungen:**

Diese Eigenschaften müssen in der Regel nicht geändert werden. Der Bereich ist aufgeklappt, wenn die USV weder Leistung noch Nennleistung liefert und sie deshalb von Hand eingetragen werden kann.  

| Eigenschaft                   | Name           | Typ     | Standardwert | Beschreibung |
| :---------------------------- | :------------- | :------ | :----------- | :----------- |
| Port                          | Port           | integer | 3493         | TCP-Port des NUT-Servers |
| Zeitlimit                     | Timeout        | integer | 5            | Zeitlimit in Sekunden für den Verbindungsaufbau und für das Lesen der Antwort, `1` bis `5` |
| Nennleistung                  | NominalPower   | integer | 0            | Nennleistung der USV in Watt. Wird nur verwendet, wenn die USV weder die Leistung (`ups.realpower`) noch die Nennleistung (`ups.realpower.nominal`) liefert. `0` = Leistung nicht berechnen. Das Feld ist gesperrt, solange der Wert geliefert wird |

**Eigenschaften per Skript setzen:**

```php
IPS_SetProperty(12345, 'Host', '192.168.1.10');
IPS_SetProperty(12345, 'UpsName', 'ups');
IPS_ApplyChanges(12345);
```

Die Schaltfläche `Jetzt abfragen` fragt den NUT-Server sofort ab.

Die Schaltfläche `Archivierung für die Graphen einschalten` öffnet eine Auswahl der Messwerte, die die Kachel als Graph zeigen kann und die noch nicht archiviert werden. Vorgewählt sind Eingangsspannung, Auslastung, Leistung, Akkuladung und Restlaufzeit. Für die gewählten Messwerte wird die Archivierung eingeschaltet; abgeschaltet wird sie in der Konsole an der jeweiligen Statusvariable.  

Ein NUT-Server kann mehrere USVs überwachen. In Symcon wird dann je USV eine Instanz mit demselben Host und der jeweiligen USV angelegt.  

**Status der Instanz:**

| Status | Bedeutung |
| :----- | :-------- |
| 102    | Der NUT-Server hat geantwortet. Hat er keine aktuellen Daten der USV, zeigen das die Statusvariablen `STATUS` (`COMMLOST`) und „Verbindung zur USV“. |
| 104    | Es ist kein Host eingetragen |
| 201    | NUT-Server nicht erreichbar (Verbindung abgelehnt oder Zeitlimit). `STATUS` wird `COMMLOST` und „Verbindung zur USV“ gestört, die übrigen Statusvariablen behalten ihre Werte. |
| 202    | Unvollständige Antwort oder Fehlermeldung vom NUT-Server. Die Antwort wird verworfen, die Statusvariablen verhalten sich wie bei 201. |
| 203    | Der NUT-Server kennt die eingetragene USV nicht bzw. überwacht keine USV. Die Statusvariablen verhalten sich wie bei 201. |

## 5. Statusvariablen

Die Zustände sind immer vorhanden. Alle übrigen Statusvariablen legt das Modul an, sobald der NUT-Server die zugehörige Variable mit einem Wert liefert. Welche Variablen es gibt, hängt von der USV und vom Treiber ab; nicht aufgeführte Variablen des NUT-Servers wertet das Modul nicht aus.  

Liefert der NUT-Server eine Variable später nicht mehr, bleibt die Statusvariable mit ihrem letzten Wert bestehen.  

**Zustände:**

| Ident          | Name               | Typ     | Beschreibung |
| :------------- | :----------------- | :------ | :----------- |
| STATUS         | Status             | string  | Zustand als Text von NUT (`ups.status`), z. B. `OL`, `OB` oder `OB LB`. Angezeigt wird der übersetzte Text, z. B. „Auf Batterie, Akku schwach“, „Am Netz“ und „Am Netz, Akku lädt“ grün, „Auf Batterie“ orange, bei Störungen (Akku schwach, Akku tauschen, Überlast, keine Verbindung zur USV) rot, alles Übrige ohne Farbe. Seltene Kombinationen erscheinen unverändert und ohne Farbe. `COMMLOST`, solange es keine aktuellen Daten der USV gibt; diesen Wert setzt das Modul, NUT selbst kennt ihn nicht |
| Online         | Am Netz            | boolean | Die USV wird aus dem Netz versorgt (`OL`) |
| OnBattery      | Auf Batterie       | boolean | Die USV versorgt die Verbraucher aus dem Akku (`OB`) |
| BatteryLow     | Akku schwach       | boolean | Der Akku ist fast leer (`LB`) |
| ReplaceBattery | Akku tauschen      | boolean | Die USV meldet, dass der Akku getauscht werden muss (`RB`) |
| Overload       | Überlast           | boolean | Die USV ist überlastet (`OVER`) |
| UpsConnection  | Verbindung zur USV | boolean | `false` (Gestört), wenn der NUT-Server keine aktuellen Daten der USV hat (z. B. USB-Kabel getrennt, Treiber läuft nicht) oder die Abfrage fehlschlägt (Status 201 bis 203) |

**Messwerte:**

| Ident              | Name               | Typ    | Variable von NUT      | Beschreibung |
| :----------------- | :----------------- | :----- | :-------------------- | :----------- |
| InputVoltage       | Eingangsspannung   | float  | `input.voltage`       | in Volt |
| OutputVoltage      | Ausgangsspannung   | float  | `output.voltage`      | in Volt |
| InputFrequency     | Netzfrequenz       | float  | `input.frequency`     | in Hertz |
| Load               | Auslastung         | float  | `ups.load`            | in Prozent |
| Power              | Leistung           | float  | `ups.realpower`       | in Watt. Ohne diese Variable: Nennleistung × Auslastung. Entsteht nur, wenn die USV die Leistung liefert oder eine Nennleistung bekannt ist. |
| BatteryCharge      | Akkuladung         | float  | `battery.charge`      | in Prozent |
| Runtime            | Restlaufzeit       | integer | `battery.runtime`    | Dauer in Sekunden, angezeigt als Stunden:Minuten:Sekunden |
| BatteryVoltage     | Akkuspannung       | float  | `battery.voltage`     | in Volt |
| Temperature        | Temperatur         | float  | `ups.temperature`     | in °C |
| BatteryTemperature | Akkutemperatur     | float  | `battery.temperature` | in °C |
| OutputFrequency    | Ausgangsfrequenz   | float  | `output.frequency`    | in Hertz |
| InputCurrent       | Eingangsstrom      | float  | `input.current`       | in Ampere |
| OutputCurrent      | Ausgangsstrom      | float  | `output.current`      | in Ampere |
| TestResult         | Ergebnis Selbsttest | string | `ups.test.result`     | Text der USV |
| Alarm              | Alarm              | string | `ups.alarm`           | Text der USV |

**Bedienung:**

| Ident    | Name                       | Typ     | Beschreibung |
| :------- | :------------------------- | :------ | :----------- |
| Beeper   | Piepser                    | boolean | Piepser der USV ein oder aus (`ups.beeper.status`). Ein stummgeschalteter Piepser erscheint als aus. |
| Outlet_n | Ausgang n bzw. Name der USV | boolean | Je schaltbarem Ausgang der USV eine Variable (`outlet.n.status`), `n` ab 1. Als Name dient die Beschreibung des Ausgangs von der USV, sonst „Ausgang n“. |

Diese Variablen sind nur bedienbar, wenn ein Benutzer eingetragen ist und die USV die zugehörigen Kommandos anbietet. Sonst sind sie reine Anzeigen.

**Stammdaten der USV** (abschaltbar):

| Ident                 | Name                   | Typ    | Variable von NUT          | Beschreibung |
| :-------------------- | :--------------------- | :----- | :------------------------ | :----------- |
| Manufacturer          | Hersteller             | string | `ups.mfr`                 | |
| Model                 | Modell                 | string | `ups.model`               | |
| SerialNumber          | Seriennummer           | string | `ups.serial`              | |
| Firmware              | Firmware               | string | `ups.firmware`            | |
| ManufacturingDate     | Herstellungsdatum      | string | `ups.mfr.date`            | Text, wie ihn die USV liefert |
| BatteryDate           | Akkudatum              | string | `battery.date`            | Text, wie ihn die USV liefert |
| BatteryType           | Akkutyp                | string | `battery.type`            | |
| NominalPower          | Nennleistung           | float  | `ups.realpower.nominal`   | in Watt |
| NominalApparentPower  | Nennscheinleistung     | float  | `ups.power.nominal`       | in VA |
| NominalInputVoltage   | Nenneingangsspannung   | float  | `input.voltage.nominal`   | in Volt |
| NominalBatteryVoltage | Nennspannung des Akkus | float  | `battery.voltage.nominal` | in Volt |

**Einstellungen der USV** (abschaltbar):

| Ident         | Name                                  | Typ     | Variable von NUT      | Beschreibung |
| :------------ | :------------------------------------ | :------ | :-------------------- | :----------- |
| ChargeLow     | Meldung Akku schwach bei Akkuladung   | float   | `battery.charge.low`  | in Prozent |
| RuntimeLow    | Meldung Akku schwach bei Restlaufzeit | integer | `battery.runtime.low` | Dauer in Sekunden |
| TransferLow   | Untere Umschaltspannung               | float   | `input.transfer.low`  | in Volt |
| TransferHigh  | Obere Umschaltspannung                | float   | `input.transfer.high` | in Volt |
| Sensitivity   | Empfindlichkeit                       | string  | `input.sensitivity`   | |
| ShutdownDelay | Abschaltverzögerung                   | integer | `ups.delay.shutdown`  | Dauer in Sekunden |
| StartDelay    | Einschaltverzögerung                  | integer | `ups.delay.start`     | Dauer in Sekunden |

Die Einstellungen werden nur angezeigt, das Modul ändert sie nicht.

**Angaben zum NUT-Treiber** (abschaltbar):

| Ident         | Name    | Typ    | Variable von NUT | Beschreibung |
| :------------ | :------ | :----- | :--------------- | :----------- |
| DriverName    | Treiber | string | `driver.name`    | z. B. `usbhid-ups` |
| DriverVersion | Version | string | `driver.version` | |

## 6. Visualisierung

### Kachel Visualisierung

Die Instanz bringt eine eigene Kachel mit. Sie passt ihren Inhalt an die Größe an:

- **Klein:** Akkuladung und Zustand der USV.
- **Mittel:** zusätzlich die Restlaufzeit und der Verlaufsgraph eines Messwerts.
- **Schmal und hoch:** Akkuladung, Zustand und Restlaufzeit, darunter die Verlaufsgraphen und die Liste aller Messwerte.
- **Groß und maximiert:** links Akkuladung, Zustand, Auslastung, Restlaufzeit und Leistung, rechts die Verlaufsgraphen und die Liste aller Messwerte.

![Kachel 7 × 4](imgs/tile_instance_7x4.png)

![Kachel 3 × 2](imgs/tile_instance_3x2.png)

![Kachel 1 × 1](imgs/tile_instance_1x1.png)

Der Zustand erscheint farbig: grün am Netz, gelb auf Batterie oder wenn der Akku getauscht werden soll, in der Fehlerfarbe der Visualisierung bei schwachem Akku, Überlast, gestörter Verbindung zur USV oder wenn der NUT-Server nicht erreichbar ist. Treffen mehrere Zustände zu, steht der dringendste oben und die übrigen als Kennzeichen darunter.

Ein Klick auf einen Messwert in der Liste blendet dessen Graph ein oder aus; vorgewählt sind Eingangsspannung und Auslastung. Die Auswahl und der Zeitraum werden je Instanz im Browser gespeichert. Fährt man mit der Maus über einen Graphen, zeigen alle Graphen den Wert zu diesem Zeitpunkt. Der Graph der Restlaufzeit zeigt Minuten.

| Zeitraum | Quelle der Daten |
| :------- | :--------------- |
| 2 Stunden | Zwischenspeicher der Instanz. Er füllt sich mit jeder Abfrage und beginnt nach einem Neustart von Symcon oder einem Update des Moduls von vorn. |
| 2 Tage, 30 Tage, 365 Tage | Archiv von Symcon. Diese Zeiträume zeigen nur Messwerte, deren Statusvariable archiviert wird; sonst steht im Graphen „Nicht archiviert“. |

Das Modul schaltet die Archivierung nicht von selbst ein. Am einfachsten geht das über die Schaltfläche `Archivierung für die Graphen einschalten` in der Konfiguration der Instanz (siehe [4. Einrichten der Instanzen in Symcon](#4-einrichten-der-instanzen-in-symcon)), alternativ in der Konsole an der jeweiligen Statusvariable.

Mit „↻ Stand“ fragt die Kachel den NUT-Server sofort ab.

Ist ein Benutzer eingetragen, zeigt die Kachel zusätzlich die Schaltflächen `Selbsttest starten` und `Piepser stumm`, sofern die USV diese Kommandos anbietet. Jede fragt vor dem Senden nach. Lehnt der NUT-Server ein Kommando ab, erscheint die Meldung als Hinweis in der Kachel.

In der Liste der Statusvariablen sind der Piepser und die Ausgänge Schalter, wenn sie bedienbar sind, sonst Anzeigen mit „Ein“ und „Aus“. Die Zustände „Auf Batterie“, „Akku schwach“, „Akku tauschen“ und „Überlast“ sowie eine gestörte Verbindung zur USV erscheinen farbig.

![Darstellung Liste](imgs/tile_list.png)

### WebFront Visualisierung

Die Statusvariablen erscheinen als Liste mit Wert und Einheit. Zeitspannen wie die Restlaufzeit zeigt das WebFront als Zahl in Sekunden. Schalter zeigt das WebFront mit „Off“ und „On“.

![WebFront](imgs/webfront.png)

## 7. PHP-Befehlsreferenz

Alle Funktionen liefern `true`, wenn der NUT-Server geantwortet bzw. das Kommando angenommen hat. Bei `false` wird die Ursache als Fehlermeldung ausgegeben. `true` nach einem Kommando heißt, dass der NUT-Server es an den Treiber weitergegeben hat; ob die USV es ausgeführt hat, zeigen die Statusvariablen nach der nächsten Abfrage.

Alle Funktionen außer `NUT_RequestState` setzen einen eingetragenen Benutzer voraus und melden einen Fehler, wenn die USV das Kommando nicht anbietet.

```php
bool NUT_RequestState(integer $InstanzID);
```

Fragt den NUT-Server sofort ab und aktualisiert die Statusvariablen. `true` kommt auch, wenn der NUT-Server keine aktuellen Daten der USV hat; das zeigt die Statusvariable „Verbindung zur USV“.

```php
bool NUT_StartBatteryTest(integer $InstanzID, bool $Deep);
```

Startet den Selbsttest der USV.

- `$Deep`: `false` = kurzer Test (`test.battery.start.quick`), `true` = ausführlicher Test (`test.battery.start.deep`), der den Akku entlädt.

```php
bool NUT_StopBatteryTest(integer $InstanzID);
```

Bricht den laufenden Selbsttest ab (`test.battery.stop`).

```php
bool NUT_SetBeeper(integer $InstanzID, bool $Enabled);
```

Schaltet den Piepser der USV dauerhaft ein (`true`) oder aus (`false`).

```php
bool NUT_MuteBeeper(integer $InstanzID);
```

Schaltet den Piepser für den aktuellen Alarm stumm (`beeper.mute`).

```php
bool NUT_SwitchOutlet(integer $InstanzID, integer $Outlet, bool $State);
```

Schaltet einen einzelnen Ausgang der USV.

- `$Outlet`: Nummer des Ausgangs ab `1`, wie im Ident der Statusvariable (`Outlet_2` → `2`).
- `$State`: `true` = ein, `false` = aus. Geräte an diesem Ausgang verlieren beim Ausschalten den Strom.

```php
bool NUT_SendCommand(integer $InstanzID, string $Command, string $Parameter);
```

Sendet ein beliebiges Kommando von NUT (`INSTCMD`) an die USV.

- `$Command`: Name des Kommandos, wie ihn NUT führt, z. B. `test.battery.start.quick`. Welche Kommandos die USV anbietet, zeigt auf dem NUT-Server `upscmd -l <USV>`.
- `$Parameter`: Parameter des Kommandos, leer für keinen. Die meisten Kommandos haben keinen.
- Ohne Freigabe sind nur die Kommandos für Piepser (`beeper.*`), Selbsttest (`test.battery.*`, `test.panel.*`) und einzelne Ausgänge (`outlet.n.load.on`/`off` mit `n` ab 1) erlaubt. Alle anderen (z. B. `load.off`, `shutdown.return`, `shutdown.stayoff`, `calibrate.start`) gelten als kritisch und brauchen die Eigenschaft `Kritische Kommandos erlauben`.

**Beispiel:**

```php
// Kurzen Selbsttest starten, wenn die USV am Netz ist
if (GetValue(IPS_GetObjectIDByIdent('Online', 12345))) {
    NUT_StartBatteryTest(12345, false);
}
```

## 8. Aktionen

**Grundsätzlich können alle bedienbaren Statusvariablen als Ziel einer [`Aktion`](https://www.symcon.de/service/dokumentation/konzepte/automationen/ablaufplaene/aktionen/) mit `Auf Wert schalten` angesteuert werden, so dass hier keine speziellen Aktionen benutzt werden müssen.**

Zusätzlich gibt es für Ablaufpläne, Ereignisse und den Dialog `Instanzfunktionen ausführen` eigene Aktionen:

| Aktion                  | Beschreibung |
| :---------------------- | :----------- |
| USV abfragen            | Fragt den NUT-Server sofort ab und aktualisiert die Statusvariablen. |
| Selbsttest starten      | Startet den kurzen oder den ausführlichen Selbsttest. Der ausführliche Test entlädt den Akku. |
| Selbsttest abbrechen    | Bricht den laufenden Selbsttest ab. |
| Piepser schalten        | Schaltet den Piepser dauerhaft ein oder aus. |
| Piepser stummschalten   | Schaltet den Piepser für den aktuellen Alarm stumm. |
| Ausgang schalten        | Schaltet einen einzelnen Ausgang der USV. |
| Kommando an USV senden  | Sendet ein Kommando von NUT an die USV. Für kritische Kommandos gilt dieselbe Sperre wie bei `NUT_SendCommand`. |

## 9. Anhang

### 1. Changelog

Siehe [Changelog der Library](../README.md#2-changelog).  

### 2. Spenden

Schenkungen als Unterstützung für den Autor werden hier akzeptiert:  

PayPal:  
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](https://paypal.me/Nall4chan)  

Wunschliste:  
[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](https://www.amazon.de/hz/wishlist/ls/YU4AI9AQT9F?ref_=wl_share)  

## 10. Lizenz

[Custom NC-SA](../LICENSE)  
