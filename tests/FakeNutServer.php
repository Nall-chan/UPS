<?php

declare(strict_types=1);

/**
 * Nachbildung des Netzwerkdienstes `upsd` (NUT) für die Unit-Tests.
 * Läuft als eigener Prozess, lauscht auf einem freien Port von 127.0.0.1 und gibt die Portnummer aus.
 *
 * Aufruf: php FakeNutServer.php <Steuerdatei> [Laufzeit in Sekunden, Standard 60]
 * Die Steuerdatei (JSON) wird bei jeder Verbindung neu gelesen:
 *   ups:   { "<Name>": { "desc": "...", "vars": {..}, "rw": [Namen], "cmds": [Namen] } }
 *   users: { "<Benutzer>": "<Passwort>" }  Benutzer, die INSTCMD und SET VAR dürfen
 *   error: Kennung, mit der LIST VAR/RW/CMD antworten (z. B. "DATA-STALE")
 *   mode:  "normal"   vollständige Antworten
 *          "chunked"  Antworten in Stücken von 7 Bytes mit Pausen
 *          "truncate" eine Liste bricht nach der Hälfte ab, die Verbindung wird geschlossen
 * Ausgeführte Kommandos (INSTCMD, SET VAR) werden zeilenweise in <Steuerdatei>.log geschrieben;
 * SET VAR ändert den Wert auch in der Steuerdatei.
 */
$ControlFile = $argv[1];
$Server = stream_socket_server('tcp://127.0.0.1:0', $ErrorCode, $ErrorText);
if ($Server === false) {
    fwrite(STDERR, $ErrorText);
    exit(1);
}
echo explode(':', stream_socket_get_name($Server, false))[1], PHP_EOL;

/**
 * Zerlegt eine Zeile wie der echte Server (Anführungszeichen, Maskierung mit `\`).
 */
function parts(string $Line): array
{
    preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"|(\S+)/', $Line, $Matches, PREG_SET_ORDER);
    $Parts = [];
    foreach ($Matches as $Match) {
        $Parts[] = isset($Match[2]) ? $Match[2] : stripslashes($Match[1]);
    }
    return $Parts;
}

function quote(string $Value): string
{
    return '"' . addcslashes($Value, '"\\') . '"';
}

// Der Prozess beendet sich selbst, falls der Test ihn nicht beendet.
$End = microtime(true) + (int) ($argv[2] ?? 60);
while (microtime(true) < $End) {
    $Client = @stream_socket_accept($Server, 1);
    if ($Client === false) {
        continue;
    }
    stream_set_timeout($Client, 2);
    $Control = json_decode(file_get_contents($ControlFile), true);
    $Mode = $Control['mode'] ?? 'normal';
    $User = null;
    $Password = null;
    $Send = function (string $Answer) use ($Client, $Mode): bool
    {
        if ($Mode === 'chunked') {
            foreach (str_split($Answer, 7) as $Index => $Chunk) {
                fwrite($Client, $Chunk);
                fflush($Client);
                if ($Index % 10 == 0) {
                    usleep(2000);
                }
            }
            return true;
        }
        if (($Mode === 'truncate') && str_starts_with($Answer, 'BEGIN')) {
            fwrite($Client, substr($Answer, 0, intdiv(strlen($Answer), 2)));
            return false;
        }
        fwrite($Client, $Answer);
        return true;
    };
    while (($Line = fgets($Client)) !== false) {
        $Parts = parts(rtrim($Line, "\r\n"));
        $Command = strtoupper($Parts[0] ?? '');
        $Answer = "ERR UNKNOWN-COMMAND\n";
        $Allowed = ($User !== null) && (($Control['users'][$User] ?? null) === $Password);
        switch ($Command) {
            case 'USERNAME':
                $User = $Parts[1] ?? '';
                $Answer = "OK\n";
                break;
            case 'PASSWORD':
                $Password = $Parts[1] ?? '';
                $Answer = "OK\n";
                break;
            case 'LOGOUT':
                fwrite($Client, "OK Goodbye\n");
                break 2;
            case 'VER':
                $Answer = "Network UPS Tools upsd 2.8.5 - fake\n";
                break;
            case 'LIST':
                $Type = strtoupper($Parts[1] ?? '');
                $Name = $Parts[2] ?? '';
                if ($Type === 'UPS') {
                    $Answer = "BEGIN LIST UPS\n";
                    foreach ($Control['ups'] as $UpsName => $Ups) {
                        $Answer .= 'UPS ' . $UpsName . ' ' . quote($Ups['desc'] ?? '') . "\n";
                    }
                    $Answer .= "END LIST UPS\n";
                    break;
                }
                if (!isset($Control['ups'][$Name])) {
                    $Answer = "ERR UNKNOWN-UPS\n";
                    break;
                }
                if (isset($Control['error'])) {
                    $Answer = 'ERR ' . $Control['error'] . "\n";
                    break;
                }
                $Ups = $Control['ups'][$Name];
                $Answer = 'BEGIN LIST ' . $Type . ' ' . $Name . "\n";
                if ($Type === 'VAR' || $Type === 'RW') {
                    foreach ($Ups['vars'] ?? [] as $VarName => $Value) {
                        if ($Type === 'RW' && !in_array($VarName, $Ups['rw'] ?? [], true)) {
                            continue;
                        }
                        $Answer .= $Type . ' ' . $Name . ' ' . $VarName . ' ' . quote((string) $Value) . "\n";
                    }
                } elseif ($Type === 'CMD') {
                    foreach ($Ups['cmds'] ?? [] as $CmdName) {
                        $Answer .= 'CMD ' . $Name . ' ' . $CmdName . "\n";
                    }
                } else {
                    $Answer = "ERR INVALID-ARGUMENT\n";
                    break;
                }
                $Answer .= 'END LIST ' . $Type . ' ' . $Name . "\n";
                break;
            case 'INSTCMD':
                $Ups = $Control['ups'][$Parts[1] ?? ''] ?? null;
                if ($Ups === null) {
                    $Answer = "ERR UNKNOWN-UPS\n";
                } elseif ($User === null) {
                    $Answer = "ERR USERNAME-REQUIRED\n";
                } elseif ($Password === null) {
                    $Answer = "ERR PASSWORD-REQUIRED\n";
                } elseif (!$Allowed) {
                    $Answer = "ERR ACCESS-DENIED\n";
                } elseif (!in_array($Parts[2] ?? '', $Ups['cmds'] ?? [], true)) {
                    $Answer = "ERR CMD-NOT-SUPPORTED\n";
                } else {
                    file_put_contents($ControlFile . '.log', implode(' ', array_slice($Parts, 0, 3)) . (isset($Parts[3]) ? ' ' . quote($Parts[3]) : '') . "\n", FILE_APPEND);
                    $Answer = "OK\n";
                }
                break;
            case 'SET':
                $UpsName = $Parts[2] ?? '';
                $VarName = $Parts[3] ?? '';
                $Ups = $Control['ups'][$UpsName] ?? null;
                if (strtoupper($Parts[1] ?? '') !== 'VAR' || !isset($Parts[4])) {
                    $Answer = "ERR INVALID-ARGUMENT\n";
                } elseif ($Ups === null) {
                    $Answer = "ERR UNKNOWN-UPS\n";
                } elseif ($User === null) {
                    $Answer = "ERR USERNAME-REQUIRED\n";
                } elseif ($Password === null) {
                    $Answer = "ERR PASSWORD-REQUIRED\n";
                } elseif (!$Allowed) {
                    $Answer = "ERR ACCESS-DENIED\n";
                } elseif (!isset($Ups['vars'][$VarName])) {
                    $Answer = "ERR VAR-NOT-SUPPORTED\n";
                } elseif (!in_array($VarName, $Ups['rw'] ?? [], true)) {
                    $Answer = "ERR READONLY\n";
                } else {
                    $Control['ups'][$UpsName]['vars'][$VarName] = $Parts[4];
                    file_put_contents($ControlFile, json_encode($Control));
                    file_put_contents($ControlFile . '.log', 'SET VAR ' . $UpsName . ' ' . $VarName . ' ' . quote($Parts[4]) . "\n", FILE_APPEND);
                    $Answer = "OK\n";
                }
                break;
        }
        if (!$Send($Answer)) {
            break;
        }
    }
    fclose($Client);
}
