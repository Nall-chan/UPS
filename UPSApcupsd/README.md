[![SDK](https://img.shields.io/badge/Symcon-PHPModul-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FUPS%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.version&label=Modul%20Version&color=blue)](https://community.symcon.de/t/modul-usv-client-mit-visu-kachel/145378)
[![Symcon Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FUPS%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.compatibility.version&suffix=%3E&label=Symcon%20Version&color=green)](https://www.symcon.de/de/service/dokumentation/installation/migrationen/v80-v81-q3-2025/)  
[![License](https://img.shields.io/badge/License-Custom--NC--SA-green.svg)](#10-lizenz)
[![Check Style](https://github.com/Nall-chan/UPS/workflows/Check%20Style/badge.svg)](https://github.com/Nall-chan/UPS/actions)
[![Run Tests](https://github.com/Nall-chan/UPS/workflows/Run%20Tests/badge.svg)](https://github.com/Nall-chan/UPS/actions)  
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](#2-spenden)
[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](#2-spenden)  

# USV apcupsd <!-- omit in toc -->

Modul der [UPS Library](../README.md), das den Zustand einer USV über den Netzwerkdienst von [apcupsd](http://www.apcupsd.org/) anzeigt.  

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

- Liest den Zustand einer USV, die von apcupsd überwacht wird, über dessen Netzwerkdienst (NIS).
- Zeigt den Zustand (am Netz, auf Batterie, Akku schwach, Akku tauschen, Überlast) und die Messwerte wie Spannungen, Auslastung, Akkuladung und Restlaufzeit.
- Unterscheidet, ob apcupsd nicht erreichbar ist (Instanz im Fehlerzustand) oder ob apcupsd die Verbindung zur USV verloren hat (Statusvariable „Verbindung zur USV“).
- Berechnet die abgegebene Leistung aus Nennleistung und Auslastung.
- Optional: Stammdaten und Einstellungen der USV, Angaben zu apcupsd und das letzte Ereignis aus dem Ereignisprotokoll von apcupsd.
- Eigene Kachel für die Kachel-Visualisierung mit Zustand, Akkuladung, Auslastung und Verlaufsgraphen der Messwerte.
- Die Abfrage erfolgt zyklisch im eingestellten Intervall und über `APCUPSD_RequestState`.

> [!NOTE]
> Das Modul liest nur. Es sendet keine Kommandos an die USV und fährt nichts herunter.

## 2. Voraussetzungen

- Symcon ab Version 8.1
- apcupsd mit eingeschaltetem Netzwerkdienst (`NETSERVER on` in der `apcupsd.conf`), der vom Symcon-System aus erreichbar ist (`NISIP`, Standard-Port `3551`)

## 3. Software-Installation

Dieses Modul ist Bestandteil der [UPS Library](../README.md#3-software-installation).  

## 4. Einrichten der Instanzen in Symcon

Unter `Instanz hinzufügen` ist das Modul `USV apcupsd` unter dem Hersteller `apcupsd` zu finden.  

![Instanz hinzufügen](../imgs/create.png)

**Konfigurationsseite:**

![Konfiguration](imgs/config.png)

| Eigenschaft                              | Name           | Typ     | Standardwert | Beschreibung |
| :--------------------------------------- | :------------- | :------ | :----------- | :----------- |
| Host                                     | Host           | string  |              | Hostname oder IP-Adresse des Rechners, auf dem apcupsd läuft. Ohne Eintrag ist die Instanz inaktiv. |
| Abfrageintervall                         | Interval       | integer | 30           | Abstand der Abfragen in Sekunden, `0` = keine zyklische Abfrage |
| Stammdaten der USV                       | ShowDeviceInfo | boolean | true         | Statusvariablen für Modell, Name, Seriennummer, Firmware usw. |
| Einstellungen der USV und Abschaltgrenzen | ShowSettings   | boolean | false        | Statusvariablen für die Einstellungen der USV und die Abschaltgrenzen von apcupsd |
| Angaben zu apcupsd                       | ShowDaemonInfo | boolean | false        | Statusvariablen für Hostname, Version, Treiber usw. von apcupsd |
| Letztes Ereignis von apcupsd             | ReadEvents     | boolean | false        | Liest bei jeder Abfrage zusätzlich das Ereignisprotokoll von apcupsd |

> [!WARNING]
> Das Abschalten einer der vier Gruppen löscht deren Statusvariablen.

**Experteneinstellungen:**

Diese Eigenschaften müssen in der Regel nicht geändert werden. Der Bereich ist aufgeklappt, wenn apcupsd die Nennleistung nicht liefert und sie deshalb von Hand eingetragen werden kann.  

| Eigenschaft                              | Name           | Typ     | Standardwert | Beschreibung |
| :--------------------------------------- | :------------- | :------ | :----------- | :----------- |
| Port                                     | Port           | integer | 3551         | TCP-Port des Netzwerkdienstes von apcupsd |
| Zeitlimit                                | Timeout        | integer | 5            | Zeitlimit in Sekunden für den Verbindungsaufbau und für das Lesen der Antwort, `1` bis `5` |
| Nennleistung                             | NominalPower   | integer | 0            | Nennleistung der USV in Watt. Wird nur verwendet, wenn apcupsd das Feld `NOMPOWER` nicht liefert. `0` = Leistung nicht berechnen. Das Feld ist gesperrt, solange der Wert geliefert wird |
| Maximales Alter der Daten                | MaxDataAge     | integer | 300          | Sind die Daten von apcupsd (Feld `DATE`) älter als diese Zeit in Sekunden, gilt die Verbindung zur USV als gestört. `0` = nicht prüfen |

**Eigenschaften per Skript setzen:**

```php
IPS_SetProperty(12345, 'Host', '192.168.1.10');
IPS_SetProperty(12345, 'NominalPower', 670); // z. B. Smart-UPS 1000
IPS_ApplyChanges(12345);
```

Die Schaltfläche `Jetzt abfragen` fragt apcupsd sofort ab.

Die Schaltfläche `Archivierung für die Graphen einschalten` öffnet eine Auswahl der Messwerte, die die Kachel als Graph zeigen kann und die noch nicht archiviert werden. Vorgewählt sind Eingangsspannung, Auslastung, Leistung, Akkuladung und Restlaufzeit. Für die gewählten Messwerte wird die Archivierung eingeschaltet; abgeschaltet wird sie in der Konsole an der jeweiligen Statusvariable.  

Ein apcupsd überwacht genau eine USV. Für mehrere USVs laufen mehrere apcupsd mit jeweils eigenem Port (`NISPORT` in der `apcupsd.conf`); in Symcon wird dann je USV eine Instanz mit dem zugehörigen Port angelegt.  

**Status der Instanz:**

| Status | Bedeutung |
| :----- | :-------- |
| 102    | apcupsd hat vollständig geantwortet |
| 104    | Es ist kein Host eingetragen |
| 201    | apcupsd nicht erreichbar (Verbindung abgelehnt oder Zeitlimit). `STATUS` wird `COMMLOST` und „Verbindung zur USV“ gestört, die übrigen Statusvariablen behalten ihre Werte. |
| 202    | Unvollständige Antwort von apcupsd. Die Antwort wird verworfen, die Statusvariablen verhalten sich wie bei 201. |

## 5. Statusvariablen

Die Zustände sind immer vorhanden. Alle übrigen Statusvariablen legt das Modul an, sobald apcupsd das zugehörige Feld mit einem Wert liefert; ihr Ident ist der Feldname von apcupsd. Welche Felder es gibt, hängt von der USV und vom Treiber ab (SNMP, USB, seriell).  

Liefert apcupsd ein Feld später nicht mehr oder ohne Wert (`N/A`), bleibt die Variable mit ihrem letzten Wert bestehen.  

**Zustände:**

| Ident          | Name               | Typ     | Beschreibung |
| :------------- | :----------------- | :------ | :----------- |
| STATUS         | Status             | string  | Zustand als Text von apcupsd, z. B. `ONLINE`, `ONBATT` oder `ONBATT LOWBATT`. Angezeigt wird der übersetzte Text, z. B. „Auf Batterie, Akku schwach“, „Am Netz“ grün, „Auf Batterie“ orange, bei Störungen (Akku schwach, Akku tauschen, Überlast, keine Verbindung zur USV) rot, alles Übrige ohne Farbe. Seltene Kombinationen erscheinen unverändert und ohne Farbe. `COMMLOST`, solange es keine aktuellen Daten der USV gibt; das Modul setzt den Wert auch selbst, wenn apcupsd veraltete Daten liefert oder nicht bzw. unvollständig antwortet |
| Online         | Am Netz            | boolean | Die USV wird aus dem Netz versorgt |
| OnBattery      | Auf Batterie       | boolean | Die USV versorgt die Verbraucher aus dem Akku |
| BatteryLow     | Akku schwach       | boolean | Der Akku ist fast leer |
| ReplaceBattery | Akku tauschen      | boolean | Die USV meldet, dass der Akku getauscht werden muss |
| Overload       | Überlast           | boolean | Die USV ist überlastet |
| UpsConnection  | Verbindung zur USV | boolean | `false` (Gestört), wenn apcupsd die Verbindung zur USV verloren hat (`COMMLOST`), veraltete Daten liefert oder nicht bzw. unvollständig antwortet (Status 201 und 202) |

**Messwerte:**

| Ident     | Name                         | Typ     | Beschreibung |
| :-------- | :--------------------------- | :------ | :----------- |
| LINEV     | Eingangsspannung             | float   | in Volt |
| OUTPUTV   | Ausgangsspannung             | float   | in Volt |
| LINEFREQ  | Netzfrequenz                 | float   | in Hertz |
| LOADPCT   | Auslastung                   | float   | in Prozent |
| Power     | Leistung                     | float   | Nennleistung × Auslastung in Watt. Entsteht nur, wenn eine Nennleistung bekannt ist. |
| BCHARGE   | Akkuladung                   | float   | in Prozent |
| TIMELEFT  | Restlaufzeit                 | integer | Dauer in Sekunden, angezeigt als Stunden:Minuten:Sekunden |
| BATTV     | Akkuspannung                 | float   | in Volt |
| ITEMP     | Temperatur                   | float   | in °C |
| TONBATT   | Zeit auf Batterie            | integer | Dauer des aktuellen Ausfalls in Sekunden, angezeigt als Stunden:Minuten:Sekunden |
| CUMONBATT | Zeit auf Batterie gesamt     | integer | Summe seit dem Start von apcupsd, Dauer in Sekunden |
| NUMXFERS  | Wechsel auf Batterie         | integer | Anzahl seit dem Start von apcupsd |
| XONBATT   | Letzter Wechsel auf Batterie | integer | Zeitpunkt. apcupsd liefert das Feld erst nach dem ersten Ausfall. |
| XOFFBATT  | Letzte Rückkehr ans Netz     | integer | Zeitpunkt |
| LASTXFER  | Grund des letzten Wechsels   | string  | Text der USV in englischer Sprache |
| SELFTEST  | Ergebnis Selbsttest          | string  | Wert von apcupsd, angezeigt als Text: `OK` „Bestanden“, `WN` „Mit Warnung bestanden“ (orange), `NG` „Fehlgeschlagen“ (rot), `BT` „Fehlgeschlagen, Akkukapazität zu gering“ (rot), `IP` „Läuft“, `NO` „Kein Test durchgeführt“, `??` „Unbekannt“ |
| MAXLINEV  | Höchste Eingangsspannung     | float   | seit dem Start von apcupsd in Volt |
| MINLINEV  | Niedrigste Eingangsspannung  | float   | seit dem Start von apcupsd in Volt |
| DATE      | Zeitpunkt der Daten          | integer | Zeitpunkt, zu dem apcupsd die USV zuletzt gelesen hat |

**Stammdaten der USV** (abschaltbar):

| Ident    | Name                 | Typ     | Beschreibung |
| :------- | :------------------- | :------ | :----------- |
| MODEL    | Modell               | string  | |
| UPSNAME  | Name                 | string  | |
| SERIALNO | Seriennummer         | string  | |
| FIRMWARE | Firmware             | string  | |
| MANDATE  | Herstellungsdatum    | string  | Text, wie ihn die USV liefert |
| BATTDATE | Akkudatum            | string  | Text, wie ihn die USV liefert |
| NOMPOWER | Nennleistung         | float   | in Watt |
| NOMOUTV  | Nennausgangsspannung | float   | in Volt |
| EXTBATTS | Externe Akkus        | integer | Anzahl |

**Einstellungen der USV und Abschaltgrenzen** (abschaltbar):

| Ident    | Name                                  | Typ     | Beschreibung |
| :------- | :------------------------------------ | :------ | :----------- |
| MBATTCHG | Abschaltung bei Akkuladung            | float   | Grenze von apcupsd in Prozent |
| MINTIMEL | Abschaltung bei Restlaufzeit          | integer | Grenze von apcupsd, Dauer in Sekunden |
| MAXTIME  | Abschaltung nach Zeit auf Batterie    | integer | Grenze von apcupsd, Dauer in Sekunden |
| LOTRANS  | Untere Umschaltspannung               | float   | in Volt |
| HITRANS  | Obere Umschaltspannung                | float   | in Volt |
| SENSE    | Empfindlichkeit                       | string  | |
| RETPCT   | Akkuladung für Wiederanlauf           | float   | in Prozent |
| DWAKE    | Einschaltverzögerung                  | integer | Dauer in Sekunden |
| DSHUTD   | Abschaltverzögerung                   | integer | Dauer in Sekunden |
| DLOWBATT | Meldung Akku schwach bei Restlaufzeit | integer | Dauer in Sekunden |
| ALARMDEL | Alarmverzögerung                      | string  | Text von apcupsd |
| STESTI   | Intervall Selbsttest                  | string  | Text von apcupsd |

**Angaben zu apcupsd** (abschaltbar):

| Ident     | Name        | Typ     | Beschreibung |
| :-------- | :---------- | :------ | :----------- |
| HOSTNAME  | Hostname    | string  | |
| VERSION   | Version     | string  | |
| DRIVER    | Treiber     | string  | |
| CABLE     | Kabel       | string  | |
| UPSMODE   | Betriebsart | string  | |
| STARTTIME | Startzeit   | integer | Zeitpunkt, zu dem apcupsd gestartet wurde |
| STATFLAG  | Statusbits  | integer | Zustand als Bitmaske von apcupsd |

**Letztes Ereignis von apcupsd** (abschaltbar):

| Ident         | Name                              | Typ     | Beschreibung |
| :------------ | :-------------------------------- | :------ | :----------- |
| LastEvent     | Letztes Ereignis                  | string  | Text des letzten Eintrags im Ereignisprotokoll |
| LastEventTime | Zeitpunkt des letzten Ereignisses | integer | Zeitpunkt des Eintrags |

## 6. Visualisierung

### Kachel Visualisierung

Die Instanz bringt eine eigene Kachel mit. Sie passt ihren Inhalt an die Größe an:

- **Klein:** Akkuladung und Zustand der USV.
- **Mittel:** zusätzlich die Restlaufzeit und der Verlaufsgraph eines Messwerts.
- **Schmal und hoch:** Akkuladung, Zustand und Restlaufzeit, darunter die Verlaufsgraphen und die Liste aller Messwerte.
- **Groß und maximiert:** links Akkuladung, Zustand, Auslastung, Restlaufzeit, Leistung und das letzte Ereignis, rechts die Verlaufsgraphen und die Liste aller Messwerte.

![Kachel 7 × 4](imgs/tile_instance_7x4.png)

![Kachel 3 × 2](imgs/tile_instance_3x2.png)

![Kachel 1 × 1](imgs/tile_instance_1x1.png)

Der Zustand erscheint farbig: grün am Netz, gelb auf Batterie oder wenn der Akku getauscht werden soll, in der Fehlerfarbe der Visualisierung bei schwachem Akku, Überlast, gestörter Verbindung zur USV oder wenn apcupsd nicht erreichbar ist. Treffen mehrere Zustände zu, steht der dringendste oben und die übrigen als Kennzeichen darunter.

Ein Klick auf einen Messwert in der Liste blendet dessen Graph ein oder aus; vorgewählt sind Eingangsspannung und Auslastung. Die Auswahl und der Zeitraum werden je Instanz im Browser gespeichert. Fährt man mit der Maus über einen Graphen, zeigen alle Graphen den Wert zu diesem Zeitpunkt. Der Graph der Restlaufzeit zeigt Minuten.

| Zeitraum | Quelle der Daten |
| :------- | :--------------- |
| 2 Stunden | Zwischenspeicher der Instanz. Er füllt sich mit jeder Abfrage und beginnt nach einem Neustart von Symcon oder einem Update des Moduls von vorn. |
| 2 Tage, 30 Tage, 365 Tage | Archiv von Symcon. Diese Zeiträume zeigen nur Messwerte, deren Statusvariable archiviert wird; sonst steht im Graphen „Nicht archiviert“. |

Das Modul schaltet die Archivierung nicht von selbst ein. Am einfachsten geht das über die Schaltfläche `Archivierung für die Graphen einschalten` in der Konfiguration der Instanz (siehe [4. Einrichten der Instanzen in Symcon](#4-einrichten-der-instanzen-in-symcon)), alternativ in der Konsole an der jeweiligen Statusvariable.

Mit „↻ Stand“ fragt die Kachel apcupsd sofort ab.

Die Statusvariablen selbst sind reine Anzeigen und lassen sich nicht bedienen. Die Zustände „Auf Batterie“, „Akku schwach“, „Akku tauschen“ und „Überlast“ sowie eine gestörte Verbindung zur USV erscheinen farbig, ebenso ein Selbsttest mit Warnung oder Fehlschlag.

![Darstellung Liste](imgs/tile_list.png)

### WebFront Visualisierung

Die Statusvariablen erscheinen als Liste mit Wert und Einheit. Zeitspannen wie die Restlaufzeit zeigt das WebFront als Zahl in Sekunden.

![WebFront](imgs/webfront.png)

## 7. PHP-Befehlsreferenz

```php
bool APCUPSD_RequestState(integer $InstanzID);
```

Fragt apcupsd sofort ab und aktualisiert die Statusvariablen.

- `$InstanzID`: ID der Instanz.
- Rückgabe: `true`, wenn apcupsd vollständig geantwortet hat. Bei `false` war apcupsd nicht erreichbar oder die Antwort unvollständig, die Ursache wird als Fehlermeldung ausgegeben.
- Der Zustand der USV steht nicht im Rückgabewert, sondern in den Statusvariablen. `true` kommt auch, wenn apcupsd die Verbindung zur USV verloren hat.

**Beispiel:**

```php
if (APCUPSD_RequestState(12345)) {
    if (GetValue(IPS_GetObjectIDByIdent('OnBattery', 12345))) {
        echo 'Die USV läuft auf Batterie.';
    }
}
```

## 8. Aktionen

**Grundsätzlich können alle bedienbaren Statusvariablen als Ziel einer [`Aktion`](https://www.symcon.de/service/dokumentation/konzepte/automationen/ablaufplaene/aktionen/) mit `Auf Wert schalten` angesteuert werden, so dass hier keine speziellen Aktionen benutzt werden müssen.**

Dieses Modul hat keine bedienbaren Statusvariablen. Für Ablaufpläne, Ereignisse und den Dialog `Instanzfunktionen ausführen` gibt es eine eigene Aktion:

| Aktion       | Beschreibung |
| :----------- | :----------- |
| USV abfragen | Fragt apcupsd sofort ab und aktualisiert die Statusvariablen (entspricht `APCUPSD_RequestState`). |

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
