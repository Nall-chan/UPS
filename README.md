[![SDK](https://img.shields.io/badge/Symcon-PHPModul-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FUPS%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.version&label=Modul%20Version&color=blue)](https://community.symcon.de/t/modul-usv-client-mit-visu-kachel/145378)
[![Symcon Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FUPS%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.compatibility.version&suffix=%3E&label=Symcon%20Version&color=green)](https://www.symcon.de/de/service/dokumentation/installation/migrationen/v80-v81-q3-2025/)  
[![License](https://img.shields.io/badge/License-Custom--NC--SA-green.svg)](#6-lizenz)
[![Check Style](https://github.com/Nall-chan/UPS/workflows/Check%20Style/badge.svg)](https://github.com/Nall-chan/UPS/actions)
[![Run Tests](https://github.com/Nall-chan/UPS/workflows/Run%20Tests/badge.svg)](https://github.com/Nall-chan/UPS/actions)  
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](#3-spenden)
[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](#3-spenden)  

# UPS <!-- omit in toc -->

Library für Symcon, die unterbrechungsfreie Stromversorgungen (USV) über [apcupsd](http://www.apcupsd.org/), [Network UPS Tools (NUT)](https://networkupstools.org/) oder direkt über SNMP einbindet.  

## Inhaltsverzeichnis <!-- omit in toc -->

- [1. Funktionsumfang](#1-funktionsumfang)
- [2. Voraussetzungen](#2-voraussetzungen)
- [3. Software-Installation](#3-software-installation)
- [4. Enthaltene Module](#4-enthaltene-module)
- [5. Anhang](#5-anhang)
  - [1. GUID der Module](#1-guid-der-module)
  - [2. Changelog](#2-changelog)
  - [3. Spenden](#3-spenden)
- [6. Lizenz](#6-lizenz)
- [7. Rechtliche Hinweise](#7-rechtliche-hinweise)

## 1. Funktionsumfang

- Zeigt den Zustand einer USV (am Netz, auf Batterie, Akku schwach, Akku tauschen, Überlast) und ihre Messwerte wie Spannungen, Auslastung, Akkuladung und Restlaufzeit.
- Je ein Modul für die beiden verbreiteten Dienste, die eine USV überwachen (apcupsd und NUT), und eines für USVs mit Netzwerkkarte (SNMP). Die Instanz spricht direkt mit dem Dienst bzw. der Netzwerkkarte, es wird keine weitere Instanz benötigt.
- Unterscheidet, ob der Dienst bzw. die Netzwerkkarte nicht erreichbar ist (Instanz im Fehlerzustand) oder ob nur die Verbindung zur USV fehlt (Statusvariable „Verbindung zur USV“).
- Eigene Kachel für die Kachel-Visualisierung mit Zustand, Akkuladung, Auslastung und Verlaufsgraphen der Messwerte, in allen Modulen gleich.
- Über NUT zusätzlich steuern: Selbsttest, Piepser und schaltbare Ausgänge. Kritische Kommandos (Last abschalten, Herunterfahren) sind gesperrt, bis sie in der Konfiguration freigegeben werden.
- Über SNMP zusätzlich den Selbsttest starten.

|                   | [USV apcupsd](UPSApcupsd/README.md)      | [USV NUT](UPSNut/README.md)                                          | [USV SNMP](UPSSnmp/README.md)                          |
| :---------------- | :--------------------------------------- | :------------------------------------------------------------------- | :----------------------------------------------------- |
| Gegenstelle       | apcupsd, Netzwerkdienst (NIS), Port 3551 | NUT-Server (`upsd`), Port 3493                                       | Netzwerkkarte der USV, SNMPv1 oder SNMPv2c, Port 161   |
| Geeignet für      | USVs, die apcupsd überwacht              | USVs, die ein NUT-Server überwacht                                   | USVs mit UPS-MIB (RFC 1628) oder PowerNet-MIB (APC)    |
| Lesen             | ja                                       | ja                                                                   | ja                                                     |
| Steuern           | nein                                     | Selbsttest, Piepser, Ausgänge; kritische Kommandos nur nach Freigabe | Selbsttest                                             |
| Anzahl der USVs   | eine je apcupsd                          | mehrere je Server, Auswahl in der Instanz                            | eine je Netzwerkkarte                                  |
| Ereignisprotokoll | letztes Ereignis von apcupsd             | nein                                                                 | nein                                                   |

## 2. Voraussetzungen

- Symcon ab Version 8.1
- Ein vom Symcon-System aus erreichbarer apcupsd mit eingeschaltetem Netzwerkdienst, ein NUT-Server oder eine USV mit Netzwerkkarte und SNMP. Einzelheiten stehen in der Dokumentation des jeweiligen Moduls.

## 3. Software-Installation

Im Module Store von Symcon nach `USV Client` suchen (vollständiger Name) und das Modul hinzufügen.  

![Module Store](imgs/install.png)

## 4. Enthaltene Module

- **[USV apcupsd](UPSApcupsd/README.md)**  
  Liest den Zustand und die Messwerte einer USV, die von apcupsd überwacht wird. Das Modul liest nur.
- **[USV NUT](UPSNut/README.md)**  
  Liest den Zustand und die Messwerte einer USV an einem NUT-Server und sendet Kommandos an die USV.
- **[USV SNMP](UPSSnmp/README.md)**  
  Liest den Zustand und die Messwerte einer USV direkt von ihrer Netzwerkkarte und startet den Selbsttest.

## 5. Anhang

### 1. GUID der Module

| Modul       | Typ   | Prefix  | GUID                                   |
| :---------- | :---- | :------ | :------------------------------------- |
| USV apcupsd | Gerät | APCUPSD | {85A59147-A3C6-4086-AFD2-01F3B47A1DED} |
| USV NUT     | Gerät | NUT     | {684704A0-D722-4EE2-AEED-2527BC31ACC4} |
| USV SNMP    | Gerät | UPSSNMP | {9281A600-8E0F-47EA-A5CF-18AE46B33B07} |

### 2. Changelog

**Version 1.03:**  

- **Geändertes Verhalten:**  
  - Kachel: Schmale, hohe Kacheln zeigen alle gewählten Verlaufsgraphen in passender Höhe und darunter die Liste der Messwerte, statt eines einzelnen Graphen über die ganze Höhe.  

**Version 1.02:**  

- **Neue Module:**  
  - [USV SNMP](UPSSnmp/README.md): Liest USVs mit Netzwerkkarte direkt über SNMPv1 oder SNMPv2c (UPS-MIB nach RFC 1628 und PowerNet-MIB von APC) und startet auf Wunsch den Selbsttest.  
- **Geändertes Verhalten:**  
  - USV apcupsd: Die Statusvariable „Ergebnis Selbsttest“ zeigt einen verständlichen Text, z. B. „Bestanden“ statt `OK`, mit Warnung orange, bei einem Fehlschlag rot. Der Wert der Variable bleibt unverändert.  

**Version 1.01:**  

- **Geändertes Verhalten:**  
  - USV apcupsd, USV NUT: Die Statusvariable „Status“ zeigt in beiden Modulen denselben verständlichen Text, z. B. „Am Netz“ statt `ONLINE` bzw. `OL`, im Normalzustand grün, auf Batterie orange, bei Störungen rot. Der Wert der Variable bleibt unverändert.  

**Version 1.00:**  

- Erstes Release  

### 3. Spenden

Schenkungen als Unterstützung für den Autor werden hier akzeptiert:  

PayPal:  
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](https://paypal.me/Nall4chan)  

Wunschliste:  
[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](https://www.amazon.de/hz/wishlist/ls/YU4AI9AQT9F?ref_=wl_share)  

## 6. Lizenz

[Custom NC-SA](LICENSE)  

## 7. Rechtliche Hinweise

Diese Library ist ein privates, unabhängiges Projekt. Es besteht keine Verbindung zum Projekt apcupsd, zum Projekt Network UPS Tools (NUT), zur Schneider Electric SE (Rueil-Malmaison, Frankreich; Marke APC) oder zu einem anderen Hersteller von USVs. Die Library wird von diesen Projekten und Unternehmen weder unterstützt noch geprüft oder freigegeben.

Die Kenntnisse über die Protokolle stammen aus den frei verfügbaren Dokumentationen und Quelltexten von apcupsd und NUT, aus RFC 1628 (UPS-MIB) und aus der von APC veröffentlichten PowerNet-MIB. Quelltext dieser Projekte ist in der Library nicht enthalten.

APC und Smart-UPS sind Marken der Schneider Electric SE, ihrer Tochtergesellschaften oder verbundenen Unternehmen. Alle weiteren genannten Marken gehören ihren jeweiligen Inhabern. Sie werden hier nur verwendet, um die kompatiblen Geräte und Dienste zu bezeichnen.
