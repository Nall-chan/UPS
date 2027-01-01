<?php

declare(strict_types=1);

/**
 * @package       UPS
 * @file          ApcupsdLib.php
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 * @version       1.03
 */

namespace UPS\Apcupsd;

require_once __DIR__ . '/UpsLib.php';

use UPS\Kind;
use UPS\Role;
use UPS\Variable;

/**
 * Namen der Eigenschaften des Moduls UPS apcupsd.
 */
class Property extends \UPS\Property
{
    public const MaxDataAge = 'MaxDataAge';
    public const ShowDaemonInfo = 'ShowDaemonInfo';
    public const ReadEvents = 'ReadEvents';
}

/**
 * Bits des Feldes STATFLAG.
 * Quelle der Werte: apcupsd, include/defines.h (UPS_*), abgeglichen am 2026-12-27.
 */
class StatFlag
{
    public const Calibration = 0x00000001;
    public const Trim = 0x00000002;
    public const Boost = 0x00000004;
    public const Online = 0x00000008;
    public const OnBattery = 0x00000010;
    public const Overload = 0x00000020;
    public const BatteryLow = 0x00000040;
    public const ReplaceBattery = 0x00000080;
    public const CommLost = 0x00000100;
    public const Shutdown = 0x00000200;
    public const Slave = 0x00000400;
    public const SlaveDown = 0x00000800;
    public const Plugged = 0x01000000;
    public const BatteryPresent = 0x04000000;

    /** Wörter des Feldes STATUS und ihr Bit, falls STATFLAG einmal fehlt. */
    public const StatusWords = [
        'CAL'         => self::Calibration,
        'TRIM'        => self::Trim,
        'BOOST'       => self::Boost,
        'ONLINE'      => self::Online,
        'ONBATT'      => self::OnBattery,
        'OVERLOAD'    => self::Overload,
        'LOWBATT'     => self::BatteryLow,
        'REPLACEBATT' => self::ReplaceBattery,
        'COMMLOST'    => self::CommLost,
        'SLAVE'       => self::Slave,
        'SLAVEDOWN'   => self::SlaveDown
    ];

    /** Übliche Werte des Feldes STATUS und ihre englischen Texte für die Darstellung. Alle anderen Werte erscheinen unverändert. */
    public const StatusTexts = [
        'ONLINE'                     => ['On mains'],
        'ONLINE LOWBATT'             => ['On mains', 'Battery low'],
        'ONLINE REPLACEBATT'         => ['On mains', 'Replace battery'],
        'ONLINE OVERLOAD'            => ['On mains', 'Overload'],
        'TRIM ONLINE'                => ['On mains', 'Voltage is reduced'],
        'BOOST ONLINE'               => ['On mains', 'Voltage is boosted'],
        'CAL ONLINE'                 => ['On mains', 'Calibration'],
        'ONBATT'                     => ['On battery'],
        'ONBATT LOWBATT'             => ['On battery', 'Battery low'],
        'ONBATT REPLACEBATT'         => ['On battery', 'Replace battery'],
        'ONBATT LOWBATT REPLACEBATT' => ['On battery', 'Battery low', 'Replace battery'],
        'ONBATT OVERLOAD'            => ['On battery', 'Overload'],
        'ONBATT OVERLOAD LOWBATT'    => ['On battery', 'Overload', 'Battery low'],
        'CAL ONBATT'                 => ['On battery', 'Calibration']
    ];
}

/**
 * Ergebnis des letzten Selbsttests (SELFTEST), Bedeutung laut src/lib/apcstatus.c.
 */
class SelfTest
{
    /** Wert laut apcupsd => englischer Text */
    public const Texts = [
        'OK' => 'Passed',
        'WN' => 'Passed with warning',
        'NG' => 'Failed',
        'BT' => 'Failed, battery capacity too low',
        'IP' => 'In progress',
        'NO' => 'No test performed',
        '??' => 'Unknown'
    ];
}

/**
 * Gruppen der Felder. Messwerte werden immer angezeigt, die übrigen Gruppen sind abschaltbar.
 */
class Group
{
    public const Measurement = 'Measurement';
    public const Device = 'Device';
    public const Settings = 'Settings';
    public const Daemon = 'Daemon';

    /** Gruppe => Eigenschaft, die sie einschaltet */
    public const Properties = [
        self::Device   => Property::ShowDeviceInfo,
        self::Settings => Property::ShowSettings,
        self::Daemon   => Property::ShowDaemonInfo
    ];
}

/**
 * Die ausgewerteten Felder der Statusantwort von apcupsd.
 */
class Fields
{
    /**
     * Feldname (= Ident der Statusvariable) => [Gruppe, Art, Name der Variable (englisch, wird übersetzt)].
     * Die Reihenfolge bestimmt die Position der Variablen.
     * Einheiten laut der Antwort von apcupsd 3.14.14 (Einheit steht als Text hinter dem Wert).
     * ALARMDEL und STESTI liefern je nach Treiber Text ("Always", "14 days", "OFF") und bleiben deshalb Text.
     */
    public const All = [
        'LINEV'     => [Group::Measurement, Kind::Volt, 'Input voltage'],
        'OUTPUTV'   => [Group::Measurement, Kind::Volt, 'Output voltage'],
        'LINEFREQ'  => [Group::Measurement, Kind::Hertz, 'Line frequency'],
        'LOADPCT'   => [Group::Measurement, Kind::Percent, 'Load'],
        // Position 14 ist für die berechnete Leistung reserviert (Variable::PowerPosition)
        'BCHARGE'   => [Group::Measurement, Kind::Percent, 'Battery charge'],
        'TIMELEFT'  => [Group::Measurement, Kind::Duration, 'Runtime left'],
        'BATTV'     => [Group::Measurement, Kind::Volt, 'Battery voltage'],
        'ITEMP'     => [Group::Measurement, Kind::Celsius, 'Temperature'],
        'TONBATT'   => [Group::Measurement, Kind::Duration, 'Time on battery'],
        'CUMONBATT' => [Group::Measurement, Kind::Duration, 'Total time on battery'],
        'NUMXFERS'  => [Group::Measurement, Kind::Count, 'Transfers to battery'],
        'XONBATT'   => [Group::Measurement, Kind::Time, 'Last transfer to battery'],
        'XOFFBATT'  => [Group::Measurement, Kind::Time, 'Last return to mains'],
        'LASTXFER'  => [Group::Measurement, Kind::Text, 'Reason for last transfer'],
        'SELFTEST'  => [Group::Measurement, Kind::Text, 'Self test result'],
        'MAXLINEV'  => [Group::Measurement, Kind::Volt, 'Maximum input voltage'],
        'MINLINEV'  => [Group::Measurement, Kind::Volt, 'Minimum input voltage'],
        'DATE'      => [Group::Measurement, Kind::Time, 'Data timestamp'],

        'MODEL'     => [Group::Device, Kind::Text, 'Model'],
        'UPSNAME'   => [Group::Device, Kind::Text, 'Name'],
        'SERIALNO'  => [Group::Device, Kind::Text, 'Serial number'],
        'FIRMWARE'  => [Group::Device, Kind::Text, 'Firmware'],
        'MANDATE'   => [Group::Device, Kind::Text, 'Manufacturing date'],
        'BATTDATE'  => [Group::Device, Kind::Text, 'Battery date'],
        'NOMPOWER'  => [Group::Device, Kind::Watt, 'Nominal power'],
        'NOMOUTV'   => [Group::Device, Kind::Volt, 'Nominal output voltage'],
        'EXTBATTS'  => [Group::Device, Kind::Count, 'External batteries'],

        'MBATTCHG'  => [Group::Settings, Kind::Percent, 'Shutdown at battery charge'],
        'MINTIMEL'  => [Group::Settings, Kind::Duration, 'Shutdown at runtime left'],
        'MAXTIME'   => [Group::Settings, Kind::Duration, 'Shutdown after time on battery'],
        'LOTRANS'   => [Group::Settings, Kind::Volt, 'Lower transfer voltage'],
        'HITRANS'   => [Group::Settings, Kind::Volt, 'Upper transfer voltage'],
        'SENSE'     => [Group::Settings, Kind::Text, 'Sensitivity'],
        'RETPCT'    => [Group::Settings, Kind::Percent, 'Battery charge for restart'],
        'DWAKE'     => [Group::Settings, Kind::Duration, 'Wake up delay'],
        'DSHUTD'    => [Group::Settings, Kind::Duration, 'Shutdown delay'],
        'DLOWBATT'  => [Group::Settings, Kind::Duration, 'Low battery signal at runtime left'],
        'ALARMDEL'  => [Group::Settings, Kind::Text, 'Alarm delay'],
        'STESTI'    => [Group::Settings, Kind::Text, 'Self test interval'],

        'HOSTNAME'  => [Group::Daemon, Kind::Text, 'Host name'],
        'VERSION'   => [Group::Daemon, Kind::Text, 'Version'],
        'DRIVER'    => [Group::Daemon, Kind::Text, 'Driver'],
        'CABLE'     => [Group::Daemon, Kind::Text, 'Cable'],
        'UPSMODE'   => [Group::Daemon, Kind::Text, 'Mode'],
        'STARTTIME' => [Group::Daemon, Kind::Time, 'Start time'],
        'STATFLAG'  => [Group::Daemon, Kind::Flags, 'Status flags']
    ];

    /**
     * Messwerte, die die Kachel als Graph anbietet: Ident => vorgewählt.
     * Die Messwerte der letzten zwei Stunden hält die Instanz selbst vor.
     */
    public const Series = [
        'LINEV'         => true,
        'OUTPUTV'       => false,
        'LINEFREQ'      => false,
        'LOADPCT'       => true,
        Variable::Power => false,
        'BCHARGE'       => false,
        'TIMELEFT'      => false,
        'BATTV'         => false,
        'ITEMP'         => false
    ];

    /** Messwerte, die das Formular zum Einschalten der Archivierung vorwählt. */
    public const ArchivePreset = ['LINEV', 'LOADPCT', Variable::Power, 'BCHARGE', 'TIMELEFT'];

    /** Rolle in der Kachel => Ident. */
    public const Roles = [
        Role::Charge  => 'BCHARGE',
        Role::Load    => 'LOADPCT',
        Role::Runtime => 'TIMELEFT',
        Role::Power   => Variable::Power
    ];
}

/**
 * Lesender Zugriff auf den Netzwerkdienst (NIS) von apcupsd.
 *
 * Anfrage: zwei Bytes Länge (Big Endian), danach das Kommando als Text.
 * Antwort: Datensätze aus zwei Bytes Länge und genau so vielen Bytes Text; ein Datensatz mit Länge 0 beendet die Antwort.
 */
class NisClient
{
    public const DefaultPort = 3551;
    public const CommandStatus = 'status';
    public const CommandEvents = 'events';

    /**
     * Baut die Anfrage für ein Kommando.
     *
     * @param string $Command Kommando, z. B. `status`.
     *
     * @return string Die zu sendenden Bytes.
     */
    public static function EncodeRequest(string $Command): string
    {
        return pack('n', strlen($Command)) . $Command;
    }

    /**
     * Liest die Datensätze einer Antwort anhand der Längenangaben.
     * Ein Zeilenumbruch im Datenstrom trennt keine Datensätze, die Aufteilung in TCP-Pakete spielt keine Rolle.
     *
     * @param resource $Stream   Geöffneter Stream.
     * @param float    $Deadline Zeitpunkt (microtime), nach dem das Lesen abgebrochen wird.
     * @param bool     $Complete Wird true, wenn der abschließende Datensatz mit Länge 0 gelesen wurde.
     *
     * @return string[] Die Texte der Datensätze ohne abschließenden Zeilenumbruch.
     */
    public static function ReadRecords($Stream, float $Deadline, ?bool &$Complete = null): array
    {
        $Complete = false;
        $Records = [];
        while (true) {
            $Header = self::ReadBytes($Stream, 2, $Deadline);
            if ($Header === null) {
                break; // Verbindung weg oder Zeitlimit
            }
            $Length = unpack('n', $Header)[1];
            if ($Length === 0) {
                $Complete = true;
                break;
            }
            $Data = self::ReadBytes($Stream, $Length, $Deadline);
            if ($Data === null) {
                break;
            }
            $Records[] = rtrim($Data, "\r\n");
        }
        return $Records;
    }

    /**
     * Öffnet die Verbindung, sendet ein Kommando, liest die Antwort und schließt die Verbindung.
     *
     * @param string $Host     Hostname oder IP-Adresse.
     * @param int    $Port     TCP-Port.
     * @param string $Command  Kommando.
     * @param int    $Timeout  Zeitlimit in Sekunden, je für Verbindungsaufbau und Lesen der gesamten Antwort.
     * @param bool   $Complete Wird true, wenn die Antwort vollständig gelesen wurde.
     *
     * @throws \RuntimeException wenn die Verbindung nicht aufgebaut werden kann.
     *
     * @return string[] Die Texte der Datensätze.
     */
    public static function Query(string $Host, int $Port, string $Command, int $Timeout, ?bool &$Complete = null): array
    {
        $Complete = false;
        $ErrorCode = 0;
        $ErrorText = '';
        // IPv6-Adressen brauchen eckige Klammern
        $Address = (str_contains($Host, ':') && !str_starts_with($Host, '[')) ? '[' . $Host . ']' : $Host;
        $Stream = @stream_socket_client('tcp://' . $Address . ':' . $Port, $ErrorCode, $ErrorText, $Timeout);
        if ($Stream === false) {
            throw new \RuntimeException(trim($ErrorText) . ' (' . $ErrorCode . ')');
        }
        try {
            stream_set_timeout($Stream, $Timeout);
            if (@fwrite($Stream, self::EncodeRequest($Command)) === false) {
                return [];
            }
            return self::ReadRecords($Stream, microtime(true) + $Timeout, $Complete);
        } finally {
            fclose($Stream);
        }
    }

    /**
     * Liest genau die angegebene Anzahl Bytes.
     *
     * @param resource $Stream   Geöffneter Stream.
     * @param int      $Length   Anzahl Bytes.
     * @param float    $Deadline Zeitpunkt (microtime), nach dem abgebrochen wird.
     *
     * @return string|null Die Bytes, null wenn die Verbindung endet oder das Zeitlimit erreicht ist.
     */
    private static function ReadBytes($Stream, int $Length, float $Deadline): ?string
    {
        $Data = '';
        while (strlen($Data) < $Length) {
            if (microtime(true) > $Deadline) {
                return null;
            }
            $Part = @fread($Stream, $Length - strlen($Data));
            if (($Part === false) || ($Part === '')) {
                return null;
            }
            $Data .= $Part;
        }
        return $Data;
    }
}

/**
 * Auswertung der Antworten von apcupsd, ohne Abhängigkeit zu Symcon.
 */
class StatusData
{
    public const FirstField = 'APC';
    public const LastField = 'END APC';
    public const NotAvailable = 'N/A';

    /**
     * Zerlegt die Statuszeilen (`NAME     : Wert`) in Feldname => Wert.
     *
     * @param string[] $Lines Die Datensätze der Antwort auf `status`.
     *
     * @return array<string, string> Feldname => Wert als Text.
     */
    public static function Parse(array $Lines): array
    {
        $Data = [];
        foreach ($Lines as $Line) {
            $Parts = explode(':', $Line, 2);
            if (count($Parts) != 2) {
                continue;
            }
            $Data[trim($Parts[0])] = trim($Parts[1]);
        }
        return $Data;
    }

    /**
     * Prüft, ob die Antwort vollständig ist: erste Zeile `APC`, letzte Zeile `END APC`.
     *
     * @param string[] $Lines Die Datensätze der Antwort auf `status`.
     *
     * @return bool true wenn vollständig.
     */
    public static function IsComplete(array $Lines): bool
    {
        if (count($Lines) < 2) {
            return false;
        }
        $First = array_key_first(self::Parse([$Lines[0]]));
        $Last = array_key_first(self::Parse([$Lines[count($Lines) - 1]]));
        return ($First === self::FirstField) && ($Last === self::LastField);
    }

    /**
     * Wandelt einen Wert mit Einheit (`233.0 Volts`) in eine Zahl.
     *
     * @param string $Value Wert als Text.
     *
     * @return float|null Die Zahl, null bei `N/A` oder wenn der Text nicht mit einer Zahl beginnt.
     */
    public static function ToFloat(string $Value): ?float
    {
        $Number = explode(' ', trim($Value), 2)[0];
        return is_numeric($Number) ? (float) $Number : null;
    }

    /**
     * Wandelt einen Wert mit Einheit (`360 Seconds`) in eine ganze Zahl.
     *
     * @param string $Value Wert als Text.
     *
     * @return int|null Die Zahl, null bei `N/A` oder wenn der Text nicht mit einer Zahl beginnt.
     */
    public static function ToInt(string $Value): ?int
    {
        $Number = self::ToFloat($Value);
        return ($Number === null) ? null : (int) round($Number);
    }

    /**
     * Wandelt das Feld STATFLAG (`0x05000008`) in eine Zahl.
     *
     * @param string $Value Wert als Text.
     *
     * @return int|null Die Bitmaske, null wenn der Text keine Hexadezimalzahl ist.
     */
    public static function ToFlags(string $Value): ?int
    {
        if (!preg_match('/^0x([0-9a-f]{1,8})$/i', trim($Value), $Match)) {
            return null;
        }
        return (int) hexdec($Match[1]);
    }

    /**
     * Bildet die Bitmaske aus den Wörtern des Feldes STATUS, falls STATFLAG fehlt.
     *
     * @param string $Status Wert des Feldes STATUS, z. B. `ONBATT LOWBATT`.
     *
     * @return int Die Bitmaske.
     */
    public static function FlagsFromStatus(string $Status): int
    {
        $Flags = str_contains($Status, 'SHUTTING DOWN') ? StatFlag::Shutdown : 0;
        foreach (preg_split('/\s+/', trim($Status)) as $Word) {
            $Flags |= StatFlag::StatusWords[$Word] ?? 0;
        }
        return $Flags;
    }

    /**
     * Wandelt eine Zeitangabe von apcupsd in einen Unix-Zeitstempel.
     * apcupsd 3.14.14 liefert `2026-12-27 10:00:56 +0100`, ältere Versionen `Sun Dec 27 10:00:56 CET 2026`.
     *
     * @param string $Value Wert als Text.
     *
     * @return int|null Der Zeitstempel, null bei `N/A` oder unbekanntem Format.
     */
    public static function ToTime(string $Value): ?int
    {
        $Value = trim($Value);
        if (($Value === '') || ($Value === self::NotAvailable)) {
            return null;
        }
        $Time = strtotime($Value);
        if ($Time === false) {
            // Altes Format: die Zeitzone steht vor dem Jahr, PHP erwartet sie am Ende
            if (preg_match('/^(\w{3} \w{3} +\d+ [\d:]+) (\S+) (\d{4})$/', $Value, $Match)) {
                $Time = strtotime($Match[1] . ' ' . $Match[3] . ' ' . $Match[2]);
            }
        }
        return (($Time === false) || ($Time <= 0)) ? null : $Time;
    }

    /**
     * Zerlegt eine Zeile der Antwort auf `events` (Zeitstempel, zwei Leerzeichen, Text).
     *
     * @param string $Line Eine Zeile.
     *
     * @return array{Time: int|null, Text: string} Zeitstempel (null wenn nicht erkannt) und Text.
     */
    public static function ParseEvent(string $Line): array
    {
        $Line = trim($Line);
        if (preg_match('/^(.+?)\s{2,}(.+)$/', $Line, $Match)) {
            $Time = self::ToTime($Match[1]);
            if ($Time !== null) {
                return ['Time' => $Time, 'Text' => $Match[2]];
            }
        }
        return ['Time' => null, 'Text' => $Line];
    }
}
