<?php

declare(strict_types=1);

use UPS\SNMP\BER;
use UPS\SNMP\CommunityV1;
use UPS\SNMP\CommunityV2c;
use UPS\SNMP\ParseException;
use UPS\SNMP\PDU;

require_once __DIR__ . '/../libs/SNMP.php';

/**
 * Nachbildung der Netzwerkkarte einer USV (SNMPv1 und SNMPv2c) für die Unit-Tests.
 * Läuft als eigener Prozess, lauscht auf einem freien UDP-Port von 127.0.0.1 und gibt die Portnummer aus.
 *
 * Aufruf: php FakeSnmpUps.php <Steuerdatei> [Laufzeit in Sekunden, Standard 60]
 * Die Steuerdatei (JSON) wird bei jedem Paket neu gelesen:
 *   values:   { "<OID>": Zahl | Text | "ticks:<Zahl>" | "oid:<OID>" }
 *   versions: beantwortete Versionen (0 = v1, 1 = v2c), Standard beide
 *   maxOids:  mehr OIDs in einer Anfrage ergeben tooBig
 *   setError: error-status für jedes Set, 0 = ausführen
 *   garbage:  true antwortet mit unvollständigen Paketen
 * Community zum Lesen „test-read“, zum Schreiben „test-write“; bei falscher Community folgt keine Antwort.
 * Jede Anfrage (Version, Typ, OIDs, Werte bei Set) steht als JSON-Zeile in <Steuerdatei>.log.
 */
$Server = stream_socket_server('udp://127.0.0.1:0', $ErrorCode, $ErrorText, STREAM_SERVER_BIND);
if ($Server === false) {
    fwrite(STDERR, $ErrorText);
    exit(1);
}
echo explode(':', stream_socket_get_name($Server, false))[1], PHP_EOL;
stream_set_blocking($Server, false);

$Compare = function (string $A, string $B): int
{
    $A = array_map('intval', explode('.', $A));
    $B = array_map('intval', explode('.', $B));
    foreach ($A as $Index => $Number) {
        if (!isset($B[$Index])) {
            return 1;
        }
        if ($Number !== $B[$Index]) {
            return $Number <=> $B[$Index];
        }
    }
    return count($A) <=> count($B);
};

// Der Prozess beendet sich selbst, falls der Test ihn nicht beendet.
$End = microtime(true) + (int) ($argv[2] ?? 60);
while (microtime(true) < $End) {
    $Read = [$Server];
    $Write = $Except = null;
    if (@stream_select($Read, $Write, $Except, 1) < 1) {
        continue;
    }
    $Message = @stream_socket_recvfrom($Server, 65535, 0, $Peer);
    if (!is_string($Message) || ($Message === '')) {
        continue;
    }
    $Control = json_decode(file_get_contents($argv[1]), true);
    $Position = 0;
    [$Version, $Community] = BER::Children(BER::Read($Message, $Position)[1]);
    $Version = ord($Version[1]);
    $Community = $Community[1];
    $Security = ($Version === 0) ? new CommunityV1($Community) : new CommunityV2c($Community);
    try {
        $Request = $Security->Unwrap($Message);
    } catch (ParseException $Exception) {
        continue;
    }
    $OIDs = array_column($Request->VarBinds, 0);
    $IsSet = $Request->Type === PDU::Set;
    file_put_contents(
        $argv[1] . '.log',
        json_encode(['version' => $Version, 'type' => $Request->Type, 'oids' => $OIDs, 'values' => $IsSet ? array_column($Request->VarBinds, 2) : []]) . "\n",
        FILE_APPEND
    );
    if (!in_array($Version, $Control['versions'] ?? [0, 1], true) || ($Community !== ($IsSet ? 'test-write' : 'test-read'))) {
        continue;
    }
    if ($Control['garbage'] ?? false) {
        stream_socket_sendto($Server, substr($Message, 0, 20), 0, $Peer);
        continue;
    }

    $Values = [];
    foreach ($Control['values'] as $OID => $Value) {
        $Values[$OID] = match (true) {
            is_int($Value)                    => [BER::Integer, $Value],
            str_starts_with($Value, 'ticks:') => [BER::TimeTicks, pack('J', (int) substr($Value, 6))],
            str_starts_with($Value, 'oid:')   => [BER::ObjectIdentifier, substr($Value, 4)],
            default                           => [BER::OctetString, $Value]
        };
    }
    uksort($Values, $Compare);
    $Next = function (string $OID) use ($Values, $Compare): array
    {
        foreach ($Values as $Candidate => $Value) {
            if ($Compare((string) $Candidate, $OID) > 0) {
                return [(string) $Candidate, ...$Value];
            }
        }
        return [$OID, BER::EndOfMibView, ''];
    };

    $Response = new PDU(PDU::Response, $Request->RequestID, 0, 0, []);
    if (count($OIDs) > ($Control['maxOids'] ?? 100)) {
        $Response->Status = 1;
    } elseif ($IsSet) {
        $Response->Status = $Control['setError'] ?? 0;
        $Response->Index = min(1, $Response->Status);
    } elseif ($Request->Type === PDU::GetBulk) {
        $Last = $OIDs;
        for ($Row = 0; $Row < $Request->Index; $Row++) {
            foreach ($Last as $Column => $OID) {
                $Response->VarBinds[] = $VarBind = $Next($OID);
                $Last[$Column] = $VarBind[0];
            }
        }
    } else {
        foreach ($OIDs as $Index => $OID) {
            $VarBind = ($Request->Type === PDU::GetNext) ? $Next($OID) : [$OID, ...($Values[$OID] ?? [BER::NoSuchObject, ''])];
            if (($Version === 0) && ($VarBind[1] >= BER::NoSuchObject)) {
                // SNMPv1: Die erste fehlende OID lässt die ganze Anfrage scheitern
                $Response->Status = 2;
                $Response->Index = $Index + 1;
                $Response->VarBinds = [];
                break;
            }
            $Response->VarBinds[] = $VarBind;
        }
    }
    stream_socket_sendto($Server, $Security->Wrap($Response), 0, $Peer);
}
