@.claude-rules/symcon-module-rules.md
@STATUS.md

# Diese Library: UPS

- Diese Library zeigt den Zustand einer USV in Symcon an, mit eigener Kachel (Zustand, Messwerte, Verlaufsgraphen).
- Zwei Gerätemodule ohne übergeordnete Instanz; die Verbindung öffnet jedes Modul selbst per `stream_socket_client`:
  - `UPSApcupsd` (Name `UPS apcupsd`, Prefix `APCUPSD`): liest über den Netzwerkdienst (NIS) von apcupsd. Nur lesend, sendet keine Kommandos.
  - `UPSNut` (Name `UPS NUT`, Prefix `NUT`): liest über `upsd` von NUT und steuert (Selbsttest, Piepser, Ausgänge). Kritische Kommandos nur über `NUT_SendCommand` und nur nach Freigabe in der Konfiguration, nie als Bedienung.
- Gemeinsames liegt in `libs/UpsBase.php` (Basisklasse `UPSBase`), `libs/UpsLib.php`, `libs/History.php`, `libs/Tile.php` und `libs/tile/`. Neue Funktionen, die beide Module betreffen, gehören in die Basisklasse.
- Protokoll und Auswertung liegen ohne Symcon-Abhängigkeit in `libs/ApcupsdLib.php` (Namespace `UPS\Apcupsd`) und `libs/NutLib.php` (`UPS\NUT`).
- Aktionen zu den Instanz-Funktionen liegen in `actions/`.
- Quellen:
  - Vorlage mit echter Antwort, Feldliste und Testfällen: `docs/apcupsd-modul-vorlage.md` (nicht im Repo)
  - apcupsd-Quelltext: `include/defines.h` (Statusbits), `src/lib/apcstatus.c` (Statusausgabe), <https://sourceforge.net/p/apcupsd/svn/HEAD/tree/trunk/>
  - NUT: Protokoll <https://networkupstools.org/docs/developer-guide.chunked/net-protocol.html>, Variablen und Kommandos `docs/nut-names.txt` im NUT-Repo
