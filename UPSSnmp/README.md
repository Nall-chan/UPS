[![SDK](https://img.shields.io/badge/Symcon-PHPModul-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FUPS%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.version&label=Modul%20Version&color=blue)](https://community.symcon.de/t/modul-usv-client-mit-visu-kachel/145378)
[![Symcon Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FUPS%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.compatibility.version&suffix=%3E&label=Symcon%20Version&color=green)](https://www.symcon.de/de/service/dokumentation/installation/migrationen/v80-v81-q3-2025/)  
[![License](https://img.shields.io/badge/License-Custom--NC--SA-green.svg)](#10-lizenz)
[![Check Style](https://github.com/Nall-chan/UPS/workflows/Check%20Style/badge.svg)](https://github.com/Nall-chan/UPS/actions)
[![Run Tests](https://github.com/Nall-chan/UPS/workflows/Run%20Tests/badge.svg)](https://github.com/Nall-chan/UPS/actions)  
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](#2-spenden)
[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](#2-spenden)  

# USV SNMP <!-- omit in toc -->

Modul der [UPS Library](../README.md), das eine USV mit Netzwerkkarte über SNMP anzeigt und ihren Selbsttest startet.  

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

- Liest den Zustand einer USV direkt von ihrer Netzwerkkarte (SNMPv1 oder SNMPv2c). Ein Rechner mit apcupsd oder NUT ist nicht nötig.
- Unterstützt die herstellerübergreifende UPS-MIB (RFC 1628) und die PowerNet-MIB von APC. Welche die USV kennt, erkennt das Modul selbst; kennt sie beide, gehen die genaueren Werte der PowerNet-MIB vor.
- Zeigt den Zustand (am Netz, auf Batterie, Akku schwach, Akku tauschen, Überlast) und die Messwerte wie Spannungen, Auslastung, Akkuladung und Restlaufzeit.
- Unterscheidet, ob die Netzwerkkarte nicht erreichbar ist (Instanz im Fehlerzustand) oder ob sie die Verbindung zur USV verloren hat (Statusvariable „Verbindung zur USV“).
- Zeigt die von der USV gemessene Leistung oder berechnet sie aus Nennleistung und Auslastung.
- Startet den Selbsttest der USV und bricht ihn ab, wenn eine Community mit Schreibrecht eingetragen ist.
- Optional: Stammdaten und Einstellungen der USV.
- Eigene Kachel für die Kachel-Visualisierung mit Zustand, Akkuladung, Auslastung und Verlaufsgraphen der Messwerte.
- Die Abfrage erfolgt zyklisch im eingestellten Intervall und über `UPSSNMP_RequestState`.

> [!NOTE]
> Das Lesen wurde an einer APC Smart-UPS 1000 RM mit SNMPv1 und SNMPv2c geprüft, deren Netzwerkkarte nur die PowerNet-MIB kennt. Die UPS-MIB (RFC 1628) und der Selbsttest wurden nur gegen eine nachgebildete USV geprüft.

## 2. Voraussetzungen

- Symcon ab Version 8.1
- Eine USV mit Netzwerkkarte, die SNMP mit der UPS-MIB (RFC 1628) oder der PowerNet-MIB von APC anbietet und vom Symcon-System aus erreichbar ist (UDP, Standard-Port `161`)
- In der Netzwerkkarte: SNMPv1 oder SNMPv2c eingeschaltet und eine Community mit Leserecht. SNMPv3 unterstützt das Modul nicht.
- Nur für den Selbsttest: eine Community mit Schreibrecht

## 3. Software-Installation

Dieses Modul ist Bestandteil der [UPS Library](../README.md#3-software-installation).  

## 4. Einrichten der Instanzen in Symcon

Unter `Instanz hinzufügen` ist das Modul `USV SNMP` unter dem Hersteller `SNMP` zu finden.  

![Instanz hinzufügen](../imgs/create.png)

**Konfigurationsseite:**

![Konfiguration](imgs/config.png)

| Eigenschaft             | Name           | Typ     | Standardwert | Beschreibung |
| :---------------------- | :------------- | :------ | :----------- | :----------- |
| Host                    | Host           | string  |              | Hostname oder IP-Adresse der Netzwerkkarte der USV. Ohne Eintrag ist die Instanz inaktiv. |
| SNMP-Version            | Version        | integer | 1            | `0` = SNMPv1, `1` = SNMPv2c. SNMPv1 ist für Netzwerkkarten gedacht, die SNMPv2c nicht kennen. |
| Community zum Lesen     | ReadCommunity  | string  |              | Community mit Leserecht, wie in der Netzwerkkarte eingetragen |
| Abfrageintervall        | Interval       | integer | 30           | Abstand der Abfragen in Sekunden, `0` = keine zyklische Abfrage |
| Stammdaten der USV      | ShowDeviceInfo | boolean | true         | Statusvariablen für Hersteller, Modell, Seriennummer, Firmware usw. |
| Einstellungen der USV   | ShowSettings   | boolean | false        | Statusvariablen für die Einstellungen der USV |
| Community zum Schreiben | WriteCommunity | string  |              | Community mit Schreibrecht für den Selbsttest. Ohne sie liest die Instanz nur. |

> [!WARNING]
> Das Abschalten einer der beiden Gruppen (Stammdaten, Einstellungen) löscht deren Statusvariablen.

SNMPv1 und SNMPv2c übertragen die Community unverschlüsselt. Der Schreibzugriff sollte deshalb in der Netzwerkkarte auf die Adresse des Symcon-Systems beschränkt sein.  

**Experteneinstellungen:**

Diese Eigenschaften müssen in der Regel nicht geändert werden. Der Bereich ist aufgeklappt, wenn die USV weder Leistung noch Nennleistung liefert und sie deshalb von Hand eingetragen werden kann.  

| Eigenschaft  | Name         | Typ     | Standardwert | Beschreibung |
| :----------- | :----------- | :------ | :----------- | :----------- |
| Port         | Port         | integer | 161          | UDP-Port der Netzwerkkarte |
| Zeitlimit    | Timeout      | integer | 5            | Zeitlimit in Sekunden für eine Antwort, `1` bis `5`. Darin ist eine Wiederholung der Anfrage enthalten. |
| Nennleistung | NominalPower | integer | 0            | Nennleistung der USV in Watt. Wird nur verwendet, wenn die USV weder die Leistung noch die Nennleistung liefert. `0` = Leistung nicht berechnen. Das Feld ist gesperrt, solange der Wert geliefert wird |

**Eigenschaften per Skript setzen:**

```php
IPS_SetProperty(12345, 'Host', '192.168.1.10');
IPS_SetProperty(12345, 'ReadCommunity', 'meine-community');
IPS_ApplyChanges(12345);
```

Die Schaltfläche `Jetzt abfragen` fragt die USV sofort ab.

Die Schaltfläche `Archivierung für die Graphen einschalten` öffnet eine Auswahl der Messwerte, die die Kachel als Graph zeigen kann und die noch nicht archiviert werden. Vorgewählt sind Eingangsspannung, Auslastung, Leistung, Akkuladung und Restlaufzeit. Für die gewählten Messwerte wird die Archivierung eingeschaltet; abgeschaltet wird sie in der Konsole an der jeweiligen Statusvariable.  

**Status der Instanz:**

| Status | Bedeutung |
| :----- | :-------- |
| 102    | Die Netzwerkkarte hat geantwortet. Hat sie keine Verbindung zur USV, zeigen das die Statusvariablen `STATUS` (`COMMLOST`) und „Verbindung zur USV“. |
| 104    | Es ist kein Host eingetragen |
| 201    | Keine Antwort. Eine falsche Community oder SNMP-Version führt zum selben Ergebnis, weil die Netzwerkkarte solche Anfragen meist nicht beantwortet. `STATUS` wird `COMMLOST` und „Verbindung zur USV“ gestört, die übrigen Statusvariablen behalten ihre Werte. |
| 202    | Ungültige Antwort oder Fehlermeldung der Netzwerkkarte. Die Antwort wird verworfen, die Statusvariablen verhalten sich wie bei 201. |
| 203    | Das Gerät antwortet, kennt aber weder die UPS-MIB noch die PowerNet-MIB. Die Statusvariablen verhalten sich wie bei 201. |
| 204    | Es ist keine Community zum Lesen eingetragen. Die Statusvariablen verhalten sich wie bei 201. |

## 5. Statusvariablen

Die Zustände sind immer vorhanden. Alle übrigen Statusvariablen legt das Modul an, sobald die USV den zugehörigen Wert liefert. Welche es gibt, hängt von der USV und ihrer Netzwerkkarte ab. Die Spalte „MIB“ nennt, woraus ein Wert stammen kann: `RFC` = UPS-MIB (RFC 1628), `APC` = PowerNet-MIB.  

Liefert die USV einen Wert später nicht mehr, bleibt die Statusvariable mit ihrem letzten Wert bestehen.  

Idents, Namen und der Aufbau von `STATUS` entsprechen dem Modul [USV NUT](../UPSNut/README.md).  

**Zustände:**

| Ident          | Name               | Typ     | Beschreibung |
| :------------- | :----------------- | :------ | :----------- |
| STATUS         | Status             | string  | Zustand in der Schreibweise von NUT, z. B. `OL`, `OB` oder `OB LB`. Angezeigt wird der übersetzte Text, z. B. „Auf Batterie, Akku schwach“, „Am Netz“ grün, „Auf Batterie“ orange, bei Störungen (Akku schwach, Akku tauschen, Überlast, keine Verbindung zur USV) rot, alles Übrige ohne Farbe. Seltene Kombinationen erscheinen unverändert und ohne Farbe. `COMMLOST`, solange es keine aktuellen Daten der USV gibt |
| Online         | Am Netz            | boolean | Die USV wird aus dem Netz versorgt |
| OnBattery      | Auf Batterie       | boolean | Die USV versorgt die Verbraucher aus dem Akku |
| BatteryLow     | Akku schwach       | boolean | Der Akku ist fast leer |
| ReplaceBattery | Akku tauschen      | boolean | Die USV meldet, dass der Akku getauscht werden muss |
| Overload       | Überlast           | boolean | Die USV ist überlastet |
| UpsConnection  | Verbindung zur USV | boolean | `false` (Gestört), wenn die Netzwerkkarte keine Verbindung zur USV hat oder die Abfrage fehlschlägt (Status 201 bis 204) |

**Messwerte:**

| Ident              | Name                | Typ     | MIB      | Beschreibung |
| :----------------- | :------------------ | :------ | :------- | :----------- |
| InputVoltage       | Eingangsspannung    | float   | RFC, APC | in Volt, bei mehreren Phasen die erste |
| OutputVoltage      | Ausgangsspannung    | float   | RFC, APC | in Volt, bei mehreren Phasen die erste |
| InputFrequency     | Netzfrequenz        | float   | RFC, APC | in Hertz |
| Load               | Auslastung          | float   | RFC, APC | in Prozent, über die UPS-MIB bei mehreren Phasen die am stärksten belastete |
| Power              | Leistung            | float   | RFC, APC | in Watt, über die UPS-MIB bei mehreren Phasen die Summe. Liefert die USV keine Leistung: Nennleistung × Auslastung. Entsteht nur, wenn die USV die Leistung liefert oder eine Nennleistung bekannt ist. |
| BatteryCharge      | Akkuladung          | float   | RFC, APC | in Prozent |
| Runtime            | Restlaufzeit        | integer | RFC, APC | Dauer in Sekunden, angezeigt als Stunden:Minuten:Sekunden |
| BatteryVoltage     | Akkuspannung        | float   | RFC, APC | in Volt |
| Temperature        | Temperatur          | float   | APC      | in °C |
| BatteryTemperature | Akkutemperatur      | float   | RFC      | in °C |
| OutputFrequency    | Ausgangsfrequenz    | float   | RFC, APC | in Hertz |
| InputCurrent       | Eingangsstrom       | float   | RFC      | in Ampere, bei mehreren Phasen die erste |
| OutputCurrent      | Ausgangsstrom       | float   | RFC, APC | in Ampere, bei mehreren Phasen die erste |
| TestResult         | Ergebnis Selbsttest | string  | RFC, APC | Ergebnis des letzten Selbsttests, siehe folgende Tabelle |
| Alarm              | Alarm               | string  | RFC      | Aktive Alarme der USV als Text, durch Komma getrennt. Leer = kein Alarm. |

**Werte von `TestResult`:**

| Wert    | Anzeige                | Farbe  |
| :------ | :--------------------- | :----- |
| passed  | Bestanden              | keine  |
| warning | Mit Warnung bestanden  | orange |
| failed  | Fehlgeschlagen         | rot    |
| aborted | Abgebrochen            | keine  |
| running | Läuft                  | keine  |
| none    | Kein Test durchgeführt | keine  |
| invalid | Ungültiger Test        | keine  |

**Stammdaten der USV** (abschaltbar):

| Ident                 | Name                   | Typ    | MIB      | Beschreibung |
| :-------------------- | :--------------------- | :----- | :------- | :----------- |
| Manufacturer          | Hersteller             | string | RFC      | `APC`, wenn die USV nur die PowerNet-MIB kennt |
| Model                 | Modell                 | string | RFC, APC | |
| SerialNumber          | Seriennummer           | string | APC      | |
| Firmware              | Firmware               | string | RFC, APC | |
| ManufacturingDate     | Herstellungsdatum      | string | APC      | Text, wie ihn die USV liefert |
| BatteryDate           | Akkudatum              | string | APC      | Text, wie ihn die USV liefert |
| NominalPower          | Nennleistung           | float  | RFC      | in Watt |
| NominalApparentPower  | Nennscheinleistung     | float  | RFC      | in VA |
| NominalInputVoltage   | Nenneingangsspannung   | float  | RFC      | in Volt |
| NominalBatteryVoltage | Nennspannung des Akkus | float  | APC      | in Volt |

**Einstellungen der USV** (abschaltbar):

| Ident         | Name                                  | Typ     | MIB      | Beschreibung |
| :------------ | :------------------------------------ | :------ | :------- | :----------- |
| RuntimeLow    | Meldung Akku schwach bei Restlaufzeit | integer | RFC, APC | Dauer in Sekunden |
| TransferLow   | Untere Umschaltspannung               | float   | RFC, APC | in Volt |
| TransferHigh  | Obere Umschaltspannung                | float   | RFC, APC | in Volt |
| Sensitivity   | Empfindlichkeit                       | string  | APC      | `auto`, `low`, `medium` oder `high`, angezeigt als „Automatisch“, „Niedrig“, „Mittel“ oder „Hoch“ |
| ShutdownDelay | Abschaltverzögerung                   | integer | APC      | Dauer in Sekunden |
| StartDelay    | Einschaltverzögerung                  | integer | APC      | Dauer in Sekunden |

Die Einstellungen werden nur angezeigt, das Modul ändert sie nicht.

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

Der Zustand erscheint farbig: grün am Netz, gelb auf Batterie oder wenn der Akku getauscht werden soll, in der Fehlerfarbe der Visualisierung bei schwachem Akku, Überlast, gestörter Verbindung zur USV oder wenn die Netzwerkkarte nicht erreichbar ist. Treffen mehrere Zustände zu, steht der dringendste oben und die übrigen als Kennzeichen darunter.

Ein Klick auf einen Messwert in der Liste blendet dessen Graph ein oder aus; vorgewählt sind Eingangsspannung und Auslastung. Die Auswahl und der Zeitraum werden je Instanz im Browser gespeichert. Fährt man mit der Maus über einen Graphen, zeigen alle Graphen den Wert zu diesem Zeitpunkt. Der Graph der Restlaufzeit zeigt Minuten.

| Zeitraum | Quelle der Daten |
| :------- | :--------------- |
| 2 Stunden | Zwischenspeicher der Instanz. Er füllt sich mit jeder Abfrage und beginnt nach einem Neustart von Symcon oder einem Update des Moduls von vorn. |
| 2 Tage, 30 Tage, 365 Tage | Archiv von Symcon. Diese Zeiträume zeigen nur Messwerte, deren Statusvariable archiviert wird; sonst steht im Graphen „Nicht archiviert“. |

Das Modul schaltet die Archivierung nicht von selbst ein. Am einfachsten geht das über die Schaltfläche `Archivierung für die Graphen einschalten` in der Konfiguration der Instanz (siehe [4. Einrichten der Instanzen in Symcon](#4-einrichten-der-instanzen-in-symcon)), alternativ in der Konsole an der jeweiligen Statusvariable.

Mit „↻ Stand“ fragt die Kachel die USV sofort ab.

Ist eine Community zum Schreiben eingetragen, zeigt die Kachel zusätzlich die Schaltfläche `Selbsttest starten`. Sie fragt vor dem Senden nach. Lehnt die USV das Kommando ab, erscheint die Meldung als Hinweis in der Kachel.

Die Statusvariablen selbst sind reine Anzeigen und lassen sich nicht bedienen. Die Zustände „Auf Batterie“, „Akku schwach“, „Akku tauschen“ und „Überlast“ sowie eine gestörte Verbindung zur USV erscheinen farbig, ebenso ein Selbsttest mit Warnung oder Fehlschlag.

![Darstellung Liste](imgs/tile_list.png)

### WebFront Visualisierung

Die Statusvariablen erscheinen als Liste mit Wert und Einheit. Zeitspannen wie die Restlaufzeit zeigt das WebFront als Zahl in Sekunden.

![WebFront](imgs/webfront.png)

## 7. PHP-Befehlsreferenz

Alle Funktionen liefern `true`, wenn die Netzwerkkarte geantwortet bzw. das Kommando angenommen hat. Bei `false` wird die Ursache als Fehlermeldung ausgegeben.

```php
bool UPSSNMP_RequestState(integer $InstanzID);
```

Fragt die USV sofort ab und aktualisiert die Statusvariablen. `true` kommt auch, wenn die Netzwerkkarte keine Verbindung zur USV hat; das zeigt die Statusvariable „Verbindung zur USV“.

```php
bool UPSSNMP_StartBatteryTest(integer $InstanzID);
```

Startet den kurzen Selbsttest der USV. Dabei versorgt die USV die Verbraucher kurz aus dem Akku. Benötigt die `Community zum Schreiben`.

Das Ergebnis steht nicht im Rückgabewert, sondern nach einer der nächsten Abfragen in der Statusvariable „Ergebnis Selbsttest“.

```php
bool UPSSNMP_StopBatteryTest(integer $InstanzID);
```

Bricht den laufenden Selbsttest ab. Benötigt die `Community zum Schreiben` und eine USV mit der UPS-MIB (RFC 1628); die PowerNet-MIB von APC kennt dafür kein Kommando, die Funktion meldet dann einen Fehler.

**Beispiel:**

```php
// Selbsttest starten, wenn die USV am Netz ist
if (GetValue(IPS_GetObjectIDByIdent('Online', 12345))) {
    UPSSNMP_StartBatteryTest(12345);
}
```

## 8. Aktionen

**Grundsätzlich können alle bedienbaren Statusvariablen als Ziel einer [`Aktion`](https://www.symcon.de/service/dokumentation/konzepte/automationen/ablaufplaene/aktionen/) mit `Auf Wert schalten` angesteuert werden, so dass hier keine speziellen Aktionen benutzt werden müssen.**

Dieses Modul hat keine bedienbaren Statusvariablen. Für Ablaufpläne, Ereignisse und den Dialog `Instanzfunktionen ausführen` gibt es eigene Aktionen:

| Aktion               | Beschreibung |
| :------------------- | :----------- |
| USV abfragen         | Fragt die USV sofort ab und aktualisiert die Statusvariablen. |
| Selbsttest starten   | Startet den kurzen Selbsttest der USV. |
| Selbsttest abbrechen | Bricht den laufenden Selbsttest der USV ab, nur mit der UPS-MIB (RFC 1628). |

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
