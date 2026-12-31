<?php

declare(strict_types=1);

/**
 * @package       UPS
 * @file          NutLib.php
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 * @version       1.02
 */

namespace UPS\NUT;

require_once __DIR__ . '/UpsLib.php';

use UPS\Kind;
use UPS\Role;
use UPS\Variable;

/**
 * Der NUT-Server ist nicht erreichbar.
 */
class ConnectException extends \RuntimeException
{
}

/**
 * Die Antwort des NUT-Servers endet vorzeitig (Verbindung weg oder Zeitlimit).
 */
class IncompleteException extends \RuntimeException
{
}

/**
 * Der NUT-Server hat mit `ERR <Kennung>` geantwortet.
 * Die Kennung steht in der Meldung der Ausnahme.
 */
class ServerException extends \RuntimeException
{
    public const AccessDenied = 'ACCESS-DENIED';
    public const UnknownUps = 'UNKNOWN-UPS';
    public const VarNotSupported = 'VAR-NOT-SUPPORTED';
    public const CmdNotSupported = 'CMD-NOT-SUPPORTED';
    public const InvalidArgument = 'INVALID-ARGUMENT';
    public const InstCmdFailed = 'INSTCMD-FAILED';
    public const SetFailed = 'SET-FAILED';
    public const ReadOnly = 'READONLY';
    public const TooLong = 'TOO-LONG';
    public const FeatureNotSupported = 'FEATURE-NOT-SUPPORTED';
    public const FeatureNotConfigured = 'FEATURE-NOT-CONFIGURED';
    public const DataStale = 'DATA-STALE';
    public const DriverNotConnected = 'DRIVER-NOT-CONNECTED';
    public const UsernameRequired = 'USERNAME-REQUIRED';
    public const PasswordRequired = 'PASSWORD-REQUIRED';
    public const InvalidUsername = 'INVALID-USERNAME';
    public const InvalidPassword = 'INVALID-PASSWORD';
    public const UnknownCommand = 'UNKNOWN-COMMAND';

    /**
     * Kennungen, bei denen der Server die USV kennt, aber keine aktuellen Daten vom Treiber hat.
     */
    public const NoData = [self::DataStale, self::DriverNotConnected];

    /**
     * Kennungen, die auf fehlende oder falsche Zugangsdaten hinweisen.
     */
    public const Login = [
        self::AccessDenied,
        self::UsernameRequired,
        self::PasswordRequired,
        self::InvalidUsername,
        self::InvalidPassword
    ];
}

/**
 * Die Wörter aus `ups.status`.
 */
class Status
{
    public const Online = 'OL';
    public const OnBattery = 'OB';
    public const BatteryLow = 'LB';
    public const BatteryHigh = 'HB';
    public const ReplaceBattery = 'RB';
    public const Charging = 'CHRG';
    public const Discharging = 'DISCHRG';
    public const Bypass = 'BYPASS';
    public const Calibration = 'CAL';
    public const Off = 'OFF';
    public const Overload = 'OVER';
    public const Trim = 'TRIM';
    public const Boost = 'BOOST';
    public const ForcedShutdown = 'FSD';
    public const Alarm = 'ALARM';

    /**
     * Übliche Werte und ihre englischen Texte für die Darstellung. Alle anderen Werte erscheinen unverändert.
     * Die Reihenfolge der Wörter hängt vom Treiber ab (usbhid-ups: `OL TRIM`, apcsmart: `TRIM OL`).
     */
    public const Texts = [
        'OL'               => ['On mains'],
        'OL CHRG'          => ['On mains', 'Battery is charging'],
        'OL DISCHRG'       => ['On mains', 'Battery is discharging'],
        'OL LB'            => ['On mains', 'Battery low'],
        'OL CHRG LB'       => ['On mains', 'Battery is charging', 'Battery low'],
        'OL RB'            => ['On mains', 'Replace battery'],
        'OL CHRG RB'       => ['On mains', 'Battery is charging', 'Replace battery'],
        'OL OVER'          => ['On mains', 'Overload'],
        'OL CHRG OVER'     => ['On mains', 'Battery is charging', 'Overload'],
        'OL TRIM'          => ['On mains', 'Voltage is reduced'],
        'OL CHRG TRIM'     => ['On mains', 'Battery is charging', 'Voltage is reduced'],
        'TRIM OL'          => ['On mains', 'Voltage is reduced'],
        'OL BOOST'         => ['On mains', 'Voltage is boosted'],
        'OL CHRG BOOST'    => ['On mains', 'Battery is charging', 'Voltage is boosted'],
        'BOOST OL'         => ['On mains', 'Voltage is boosted'],
        'CAL OL'           => ['On mains', 'Calibration'],
        'CAL OL DISCHRG'   => ['On mains', 'Battery is discharging', 'Calibration'],
        'OB'               => ['On battery'],
        'OB DISCHRG'       => ['On battery'],
        'OB LB'            => ['On battery', 'Battery low'],
        'OB DISCHRG LB'    => ['On battery', 'Battery low'],
        'OB RB'            => ['On battery', 'Replace battery'],
        'OB DISCHRG RB'    => ['On battery', 'Replace battery'],
        'OB LB RB'         => ['On battery', 'Battery low', 'Replace battery'],
        'OB DISCHRG LB RB' => ['On battery', 'Battery low', 'Replace battery'],
        'OB OVER'          => ['On battery', 'Overload'],
        'OB DISCHRG OVER'  => ['On battery', 'Overload'],
        'CAL OB'           => ['On battery', 'Calibration'],
        'CAL OB DISCHRG'   => ['On battery', 'Calibration']
    ];

    /**
     * Zerlegt den Wert von `ups.status` in seine Wörter.
     *
     * @param string $Value Wert, z. B. `OB DISCHRG LB`.
     *
     * @return string[] Die Wörter in Großbuchstaben.
     */
    public static function Words(string $Value): array
    {
        $Words = preg_split('/\s+/', strtoupper(trim($Value)), -1, PREG_SPLIT_NO_EMPTY);
        return ($Words === false) ? [] : $Words;
    }

    /**
     * Prüft, ob ein Wort im Wert von `ups.status` enthalten ist.
     *
     * @param string $Value Wert von `ups.status`.
     * @param string $Word  Gesuchtes Wort.
     *
     * @return bool true, wenn das Wort enthalten ist.
     */
    public static function Has(string $Value, string $Word): bool
    {
        return in_array($Word, self::Words($Value), true);
    }
}

/**
 * Client für den Netzwerkdienst `upsd` der Network UPS Tools, ohne Abhängigkeit zu Symcon.
 * Das Protokoll besteht aus Textzeilen; Werte mit Leerzeichen stehen in Anführungszeichen,
 * darin sind `"` und `\` mit einem `\` maskiert.
 */
class Client
{
    public const DefaultPort = 3493;

    /**
     * @var resource|null Geöffneter Stream.
     */
    private $Stream = null;

    /**
     * @var string Noch nicht ausgewertete Bytes.
     */
    private string $Received = '';

    /**
     * @param string $Host    Hostname oder IP-Adresse.
     * @param int    $Port    TCP-Port.
     * @param int    $Timeout Zeitlimit in Sekunden, je für den Verbindungsaufbau und für jede Antwort.
     */
    public function __construct(private string $Host, private int $Port = self::DefaultPort, private int $Timeout = 3)
    {
    }

    public function __destruct()
    {
        $this->Close();
    }

    /**
     * Zerlegt eine Zeile des Protokolls in ihre Teile.
     *
     * @param string $Line Zeile ohne Zeilenumbruch.
     *
     * @return string[] Die Teile, Anführungszeichen und Maskierung sind entfernt.
     */
    public static function ParseLine(string $Line): array
    {
        $Parts = [];
        $Part = '';
        $InPart = false;
        $Quoted = false;
        $Length = strlen($Line);
        for ($Index = 0; $Index < $Length; $Index++) {
            $Char = $Line[$Index];
            if ($Char === '\\' && $Index + 1 < $Length) {
                $Part .= $Line[++$Index];
                $InPart = true;
            } elseif ($Char === '"') {
                $Quoted = !$Quoted;
                $InPart = true; // auch "" ist ein (leerer) Teil
            } elseif (!$Quoted && ($Char === ' ' || $Char === "\t")) {
                if ($InPart) {
                    $Parts[] = $Part;
                    $Part = '';
                    $InPart = false;
                }
            } else {
                $Part .= $Char;
                $InPart = true;
            }
        }
        if ($InPart) {
            $Parts[] = $Part;
        }
        return $Parts;
    }

    /**
     * Setzt einen Wert in Anführungszeichen und maskiert `"` und `\`.
     *
     * @param string $Value Wert.
     *
     * @return string Der Wert für eine Zeile des Protokolls.
     */
    public static function Quote(string $Value): string
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $Value) . '"';
    }

    /**
     * Prüft einen Namen (USV, Variable, Kommando, Benutzer), der ohne Anführungszeichen gesendet wird.
     *
     * @param string $Name Name.
     *
     * @return bool true, wenn der Name weder leer ist noch Leerraum, Steuerzeichen, `"` oder `\` enthält.
     */
    public static function IsName(string $Name): bool
    {
        return preg_match('/^[^\s"\\\\\x00-\x1F\x7F]+$/', $Name) === 1;
    }

    /**
     * Öffnet die Verbindung. Eine offene Verbindung bleibt bestehen.
     *
     * @throws ConnectException wenn die Verbindung nicht aufgebaut werden kann.
     */
    public function Open(): void
    {
        if ($this->Stream !== null) {
            return;
        }
        $ErrorCode = 0;
        $ErrorText = '';
        // IPv6-Adressen brauchen eckige Klammern
        $Address = (str_contains($this->Host, ':') && !str_starts_with($this->Host, '[')) ? '[' . $this->Host . ']' : $this->Host;
        $Stream = @stream_socket_client('tcp://' . $Address . ':' . $this->Port, $ErrorCode, $ErrorText, $this->Timeout);
        if ($Stream === false) {
            throw new ConnectException(trim($ErrorText) . ' (' . $ErrorCode . ')');
        }
        stream_set_timeout($Stream, $this->Timeout);
        $this->Stream = $Stream;
        $this->Received = '';
    }

    /**
     * Meldet sich ab und schließt die Verbindung.
     */
    public function Close(): void
    {
        if ($this->Stream === null) {
            return;
        }
        @fwrite($this->Stream, "LOGOUT\n");
        @fclose($this->Stream);
        $this->Stream = null;
        $this->Received = '';
    }

    /**
     * Übergibt Benutzer und Passwort. Der Server prüft sie erst beim nächsten Kommando, das Rechte braucht.
     *
     * @param string $User     Benutzer aus `upsd.users`.
     * @param string $Password Passwort.
     *
     * @throws ConnectException|IncompleteException|ServerException
     */
    public function Login(string $User, string $Password): void
    {
        $this->Command('USERNAME ' . self::Quote($User));
        $this->Command('PASSWORD ' . self::Quote($Password));
    }

    /**
     * Liest die USVs des Servers.
     *
     * @throws ConnectException|IncompleteException|ServerException
     *
     * @return array<string, string> Name => Beschreibung.
     */
    public function GetUpsList(): array
    {
        $Result = [];
        foreach ($this->ReadList('UPS') as $Parts) {
            if (count($Parts) >= 2) {
                $Result[$Parts[1]] = $Parts[2] ?? '';
            }
        }
        return $Result;
    }

    /**
     * Liest alle Variablen einer USV.
     *
     * @param string $Ups Name der USV.
     *
     * @throws ConnectException|IncompleteException|ServerException
     *
     * @return array<string, string> Name => Wert.
     */
    public function GetVariables(string $Ups): array
    {
        return $this->ReadPairs('VAR', $Ups);
    }

    /**
     * Liest die änderbaren Variablen einer USV.
     *
     * @param string $Ups Name der USV.
     *
     * @throws ConnectException|IncompleteException|ServerException
     *
     * @return array<string, string> Name => Wert.
     */
    public function GetWritable(string $Ups): array
    {
        return $this->ReadPairs('RW', $Ups);
    }

    /**
     * Liest die Kommandos, die eine USV versteht.
     *
     * @param string $Ups Name der USV.
     *
     * @throws ConnectException|IncompleteException|ServerException
     *
     * @return string[] Namen der Kommandos, z. B. `test.battery.start.quick`.
     */
    public function GetCommands(string $Ups): array
    {
        $Result = [];
        foreach ($this->ReadList('CMD', $Ups) as $Parts) {
            if (count($Parts) >= 3) {
                $Result[] = $Parts[2];
            }
        }
        return $Result;
    }

    /**
     * Führt ein Kommando an der USV aus. Braucht eine Anmeldung mit passenden Rechten.
     *
     * @param string $Ups       Name der USV.
     * @param string $Command   Name des Kommandos.
     * @param string $Parameter Optionaler Parameter des Kommandos.
     *
     * @throws ConnectException|IncompleteException|ServerException
     */
    public function InstantCommand(string $Ups, string $Command, string $Parameter = ''): void
    {
        self::CheckNames($Ups, $Command);
        $this->Command('INSTCMD ' . $Ups . ' ' . $Command . (($Parameter === '') ? '' : ' ' . self::Quote($Parameter)));
    }

    /**
     * Ändert eine Variable der USV. Braucht eine Anmeldung mit passenden Rechten.
     *
     * @param string $Ups   Name der USV.
     * @param string $Name  Name der Variable.
     * @param string $Value Neuer Wert.
     *
     * @throws ConnectException|IncompleteException|ServerException
     */
    public function SetVariable(string $Ups, string $Name, string $Value): void
    {
        self::CheckNames($Ups, $Name);
        $this->Command('SET VAR ' . $Ups . ' ' . $Name . ' ' . self::Quote($Value));
    }

    /**
     * Sendet eine Zeile und liest die einzeilige Antwort.
     *
     * @param string $Line Zeile ohne Zeilenumbruch.
     *
     * @throws ConnectException|IncompleteException|ServerException
     *
     * @return string[] Die Teile der Antwort.
     */
    public function Command(string $Line): array
    {
        $this->Send($Line);
        return $this->ReadAnswer(microtime(true) + $this->Timeout);
    }

    /**
     * Sendet `LIST <Art> [Argumente]` und liest die Zeilen zwischen `BEGIN LIST` und `END LIST`.
     *
     * @param string $Type         Art der Liste (`UPS`, `VAR`, `RW`, `CMD`).
     * @param string ...$Arguments Weitere Argumente, in der Regel der Name der USV.
     *
     * @throws ConnectException|IncompleteException|ServerException
     *
     * @return string[][] Je Zeile die Teile, das erste ist die Art der Zeile.
     */
    public function ReadList(string $Type, string ...$Arguments): array
    {
        self::CheckNames(...$Arguments);
        $this->Send(trim('LIST ' . $Type . ' ' . implode(' ', $Arguments)));
        $Deadline = microtime(true) + $this->Timeout;
        $Parts = $this->ReadAnswer($Deadline);
        if (($Parts[0] ?? '') !== 'BEGIN') {
            throw new IncompleteException('BEGIN LIST');
        }
        $Rows = [];
        while (true) {
            $Parts = $this->ReadAnswer($Deadline);
            if (($Parts[0] ?? '') === 'END') {
                return $Rows;
            }
            $Rows[] = $Parts;
        }
    }

    /**
     * Liest eine Liste aus Zeilen der Form `<Art> <USV> <Name> "<Wert>"`.
     *
     * @param string $Type Art der Liste.
     * @param string $Ups  Name der USV.
     *
     * @return array<string, string> Name => Wert.
     */
    private function ReadPairs(string $Type, string $Ups): array
    {
        $Result = [];
        foreach ($this->ReadList($Type, $Ups) as $Parts) {
            if (count($Parts) >= 3) {
                $Result[$Parts[2]] = $Parts[3] ?? '';
            }
        }
        return $Result;
    }

    /**
     * Sendet eine Zeile.
     *
     * @param string $Line Zeile ohne Zeilenumbruch.
     *
     * @throws ConnectException|IncompleteException
     */
    private function Send(string $Line): void
    {
        $this->Open();
        if (@fwrite($this->Stream, $Line . "\n") === false) {
            throw new IncompleteException('write');
        }
    }

    /**
     * Liest eine Zeile der Antwort und wertet `ERR` aus.
     *
     * @param float $Deadline Zeitpunkt (microtime), nach dem abgebrochen wird.
     *
     * @throws IncompleteException|ServerException
     *
     * @return string[] Die Teile der Zeile.
     */
    private function ReadAnswer(float $Deadline): array
    {
        $Parts = self::ParseLine($this->ReadLine($Deadline));
        if (($Parts[0] ?? '') === 'ERR') {
            throw new ServerException($Parts[1] ?? '');
        }
        return $Parts;
    }

    /**
     * Liest bis zum nächsten Zeilenumbruch. Die Aufteilung in TCP-Pakete spielt keine Rolle.
     *
     * @param float $Deadline Zeitpunkt (microtime), nach dem abgebrochen wird.
     *
     * @throws IncompleteException wenn die Verbindung endet oder das Zeitlimit erreicht ist.
     *
     * @return string Die Zeile ohne Zeilenumbruch.
     */
    private function ReadLine(float $Deadline): string
    {
        while (($Position = strpos($this->Received, "\n")) === false) {
            if (microtime(true) > $Deadline) {
                throw new IncompleteException('timeout');
            }
            $Part = @fread($this->Stream, 4096);
            if (($Part === false) || ($Part === '')) {
                throw new IncompleteException('closed');
            }
            $this->Received .= $Part;
        }
        $Line = substr($this->Received, 0, $Position);
        $this->Received = substr($this->Received, $Position + 1);
        return rtrim($Line, "\r");
    }

    /**
     * Lehnt Namen ab, die die Zeile des Protokolls verändern würden.
     *
     * @param string ...$Names Namen.
     *
     * @throws ServerException mit der Kennung `INVALID-ARGUMENT`.
     */
    private static function CheckNames(string ...$Names): void
    {
        foreach ($Names as $Name) {
            if (!self::IsName($Name)) {
                throw new ServerException(ServerException::InvalidArgument);
            }
        }
    }
}

/**
 * Namen der Eigenschaften des Moduls UPS NUT.
 */
class Property extends \UPS\Property
{
    public const UpsName = 'UpsName';
    public const User = 'User';
    public const Password = 'Password';
    public const ShowDriverInfo = 'ShowDriverInfo';
    public const AllowCritical = 'AllowCritical';
}

/**
 * Gruppen der Variablen. Messwerte werden immer angezeigt, die übrigen Gruppen sind abschaltbar.
 */
class Group
{
    public const Measurement = 'Measurement';
    public const Device = 'Device';
    public const Settings = 'Settings';
    public const Driver = 'Driver';

    /** Gruppe => Eigenschaft, die sie einschaltet */
    public const Properties = [
        self::Device   => Property::ShowDeviceInfo,
        self::Settings => Property::ShowSettings,
        self::Driver   => Property::ShowDriverInfo
    ];
}

/**
 * Die ausgewerteten Variablen des NUT-Servers.
 */
class Fields
{
    /** Ident des Schalters für den Piepser (aus `ups.beeper.status`). */
    public const Beeper = 'Beeper';

    /** Präfix der Idents der Ausgänge, gefolgt von der Nummer (aus `outlet.<n>.status`). */
    public const Outlet = 'Outlet_';

    /** Positionen der Schalter hinter den Feldern. */
    public const BeeperPosition = 100;
    public const OutletPosition = 110;

    /**
     * Variable des NUT-Servers => [Ident der Statusvariable, Gruppe, Art, Name (englisch, wird übersetzt), Faktor].
     * Die Reihenfolge bestimmt die Position der Variablen.
     * Namen und Einheiten laut NUT-Dokumentation (docs/nut-names.txt); Zeiten liefert NUT in Sekunden,
     * die Laufzeiten werden wie beim Modul UPS apcupsd als Dauer in Sekunden geführt.
     */
    public const All = [
        'input.voltage'           => ['InputVoltage', Group::Measurement, Kind::Volt, 'Input voltage'],
        'output.voltage'          => ['OutputVoltage', Group::Measurement, Kind::Volt, 'Output voltage'],
        'input.frequency'         => ['InputFrequency', Group::Measurement, Kind::Hertz, 'Line frequency'],
        'ups.load'                => ['Load', Group::Measurement, Kind::Percent, 'Load'],
        // Position 14 ist für die Leistung reserviert (Variable::PowerPosition)
        'battery.charge'          => ['BatteryCharge', Group::Measurement, Kind::Percent, 'Battery charge'],
        'battery.runtime'         => ['Runtime', Group::Measurement, Kind::Duration, 'Runtime left'],
        'battery.voltage'         => ['BatteryVoltage', Group::Measurement, Kind::Volt, 'Battery voltage'],
        'ups.temperature'         => ['Temperature', Group::Measurement, Kind::Celsius, 'Temperature'],
        'battery.temperature'     => ['BatteryTemperature', Group::Measurement, Kind::Celsius, 'Battery temperature'],
        'output.frequency'        => ['OutputFrequency', Group::Measurement, Kind::Hertz, 'Output frequency'],
        'input.current'           => ['InputCurrent', Group::Measurement, Kind::Ampere, 'Input current'],
        'output.current'          => ['OutputCurrent', Group::Measurement, Kind::Ampere, 'Output current'],
        'ups.test.result'         => ['TestResult', Group::Measurement, Kind::Text, 'Self test result'],
        'ups.alarm'               => ['Alarm', Group::Measurement, Kind::Text, 'Alarm'],

        'ups.mfr'                 => ['Manufacturer', Group::Device, Kind::Text, 'Manufacturer'],
        'ups.model'               => ['Model', Group::Device, Kind::Text, 'Model'],
        'ups.serial'              => ['SerialNumber', Group::Device, Kind::Text, 'Serial number'],
        'ups.firmware'            => ['Firmware', Group::Device, Kind::Text, 'Firmware'],
        'ups.mfr.date'            => ['ManufacturingDate', Group::Device, Kind::Text, 'Manufacturing date'],
        'battery.date'            => ['BatteryDate', Group::Device, Kind::Text, 'Battery date'],
        'battery.type'            => ['BatteryType', Group::Device, Kind::Text, 'Battery type'],
        'ups.realpower.nominal'   => ['NominalPower', Group::Device, Kind::Watt, 'Nominal power'],
        'ups.power.nominal'       => ['NominalApparentPower', Group::Device, Kind::VoltAmpere, 'Nominal apparent power'],
        'input.voltage.nominal'   => ['NominalInputVoltage', Group::Device, Kind::Volt, 'Nominal input voltage'],
        'battery.voltage.nominal' => ['NominalBatteryVoltage', Group::Device, Kind::Volt, 'Nominal battery voltage'],

        'battery.charge.low'      => ['ChargeLow', Group::Settings, Kind::Percent, 'Low battery signal at battery charge'],
        'battery.runtime.low'     => ['RuntimeLow', Group::Settings, Kind::Duration, 'Low battery signal at runtime left'],
        'input.transfer.low'      => ['TransferLow', Group::Settings, Kind::Volt, 'Lower transfer voltage'],
        'input.transfer.high'     => ['TransferHigh', Group::Settings, Kind::Volt, 'Upper transfer voltage'],
        'input.sensitivity'       => ['Sensitivity', Group::Settings, Kind::Text, 'Sensitivity'],
        'ups.delay.shutdown'      => ['ShutdownDelay', Group::Settings, Kind::Duration, 'Shutdown delay'],
        'ups.delay.start'         => ['StartDelay', Group::Settings, Kind::Duration, 'Start delay'],

        'driver.name'             => ['DriverName', Group::Driver, Kind::Text, 'Driver'],
        'driver.version'          => ['DriverVersion', Group::Driver, Kind::Text, 'Version']
    ];

    /**
     * Messwerte, die die Kachel als Graph anbietet: Ident => vorgewählt.
     */
    public const Series = [
        'InputVoltage'       => true,
        'OutputVoltage'      => false,
        'InputFrequency'     => false,
        'Load'               => true,
        Variable::Power      => false,
        'BatteryCharge'      => false,
        'Runtime'            => false,
        'BatteryVoltage'     => false,
        'Temperature'        => false,
        'BatteryTemperature' => false,
        'OutputFrequency'    => false,
        'InputCurrent'       => false,
        'OutputCurrent'      => false
    ];

    /** Messwerte, die das Formular zum Einschalten der Archivierung vorwählt. */
    public const ArchivePreset = ['InputVoltage', 'Load', Variable::Power, 'BatteryCharge', 'Runtime'];

    /** Zustand der USV => Wort aus `ups.status`. */
    public const StateWords = [
        Variable::Online         => Status::Online,
        Variable::OnBattery      => Status::OnBattery,
        Variable::BatteryLow     => Status::BatteryLow,
        Variable::ReplaceBattery => Status::ReplaceBattery,
        Variable::Overload       => Status::Overload
    ];

    /** Rolle in der Kachel => Ident. */
    public const Roles = [
        Role::Charge  => 'BatteryCharge',
        Role::Load    => 'Load',
        Role::Runtime => 'Runtime',
        Role::Power   => Variable::Power
    ];

    /** Variable des NUT-Servers mit der gemessenen Wirkleistung in Watt. */
    public const RealPower = 'ups.realpower';

    /** Variable des NUT-Servers mit dem Zustand der USV. */
    public const UpsStatus = 'ups.status';

    /** Variable des NUT-Servers mit dem Zustand des Piepsers (`enabled`, `disabled`, `muted`). */
    public const BeeperStatus = 'ups.beeper.status';
}

/**
 * Die Kommandos (INSTCMD), die das Modul kennt.
 */
class Commands
{
    public const BeeperEnable = 'beeper.enable';
    public const BeeperDisable = 'beeper.disable';
    public const BeeperMute = 'beeper.mute';
    public const TestQuick = 'test.battery.start.quick';
    public const TestDeep = 'test.battery.start.deep';
    public const TestStart = 'test.battery.start';
    public const TestStop = 'test.battery.stop';

    /**
     * Kommandos, die die Versorgung der angeschlossenen Geräte nicht gefährden: Piepser, Selbsttest und
     * einzelne Ausgänge (ab Nummer 1; Ausgang 0 steht für alle Ausgänge).
     * Alles andere (Last abschalten, Herunterfahren, Kalibrieren, Bypass, Treiber) gilt als kritisch.
     */
    private const Harmless = '/^(beeper\.(enable|disable|mute|on|off)|test\.battery\.(start(\.quick|\.deep)?|stop)|test\.panel\.(start|stop)|outlet\.[1-9][0-9]*\.load\.(on|off))$/';

    /**
     * Prüft, ob ein Kommando ohne Freigabe für kritische Kommandos ausgeführt werden darf.
     *
     * @param string $Command Name des Kommandos.
     *
     * @return bool true für Piepser, Selbsttest und einzelne Ausgänge.
     */
    public static function IsHarmless(string $Command): bool
    {
        return preg_match(self::Harmless, $Command) === 1;
    }

    /**
     * Kommando, das einen Ausgang schaltet.
     *
     * @param int  $Outlet Nummer des Ausgangs (ab 1).
     * @param bool $State  true = ein.
     *
     * @return string Name des Kommandos.
     */
    public static function Outlet(int $Outlet, bool $State): string
    {
        return 'outlet.' . $Outlet . '.load.' . ($State ? 'on' : 'off');
    }
}
