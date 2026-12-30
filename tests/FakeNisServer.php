<?php

declare(strict_types=1);

/**
 * Nachbildung des Netzwerkdienstes (NIS) von apcupsd für die Unit-Tests.
 * Läuft als eigener Prozess, lauscht auf einem freien Port von 127.0.0.1 und gibt die Portnummer aus.
 *
 * Aufruf: php FakeNisServer.php <Steuerdatei> [Laufzeit in Sekunden, Standard 60]
 * Die Steuerdatei (JSON) wird bei jeder Verbindung neu gelesen:
 *   status: Zeilen der Antwort auf "status"
 *   events: Zeilen der Antwort auf "events"
 *   mode:   "normal"   vollständige Antwort in einem Stück
 *           "chunked"  vollständige Antwort in Stücken von 7 Bytes mit Pausen
 *           "truncate" Antwort bricht nach der Hälfte ab
 */
$ControlFile = $argv[1];
$Server = stream_socket_server('tcp://127.0.0.1:0', $ErrorCode, $ErrorText);
if ($Server === false) {
    fwrite(STDERR, $ErrorText);
    exit(1);
}
echo explode(':', stream_socket_get_name($Server, false))[1], PHP_EOL;

// Der Prozess beendet sich selbst, falls der Test ihn nicht beendet.
$End = microtime(true) + (int) ($argv[2] ?? 60);
while (microtime(true) < $End) {
    $Client = @stream_socket_accept($Server, 1);
    if ($Client === false) {
        continue;
    }
    stream_set_timeout($Client, 2);
    $Header = fread($Client, 2);
    if (($Header === false) || (strlen($Header) < 2)) {
        fclose($Client);
        continue;
    }
    $Command = fread($Client, unpack('n', $Header)[1]);
    $Control = json_decode(file_get_contents($ControlFile), true);
    $Answer = '';
    foreach ($Control[$Command] ?? [] as $Line) {
        $Answer .= pack('n', strlen($Line) + 1) . $Line . "\n";
    }
    $Answer .= pack('n', 0);
    switch ($Control['mode'] ?? 'normal') {
        case 'chunked':
            foreach (str_split($Answer, 7) as $Index => $Chunk) {
                fwrite($Client, $Chunk);
                fflush($Client);
                if ($Index % 10 == 0) {
                    usleep(2000);
                }
            }
            break;
        case 'truncate':
            fwrite($Client, substr($Answer, 0, intdiv(strlen($Answer), 2)));
            break;
        default:
            fwrite($Client, $Answer);
    }
    fclose($Client);
}
