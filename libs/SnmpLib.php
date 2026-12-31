<?php

declare(strict_types=1);

/**
 * @package       UPS
 * @file          SnmpLib.php
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 * @version       1.02
 */

namespace UPS\SNMP;

require_once __DIR__ . '/NutLib.php';
require_once __DIR__ . '/SNMP.php';

use UPS\NUT\Fields;
use UPS\NUT\Status;

/**
 * Das Gerät antwortet, kennt aber weder die UPS-MIB noch die PowerNet-MIB.
 */
class NoUpsException extends SNMPException
{
}

/**
 * Die USV kennt das gewünschte Kommando nicht.
 */
class NotSupportedException extends SNMPException
{
}

/**
 * Namen der Eigenschaften des Moduls UPS SNMP.
 */
class Property extends \UPS\Property
{
    public const Version = 'Version';
    public const ReadCommunity = 'ReadCommunity';
    public const WriteCommunity = 'WriteCommunity';
}

/**
 * Ergebnis des letzten Selbsttests: Wert der Statusvariable.
 */
class TestResult
{
    public const Passed = 'passed';
    public const Warning = 'warning';
    public const Failed = 'failed';
    public const Aborted = 'aborted';
    public const Running = 'running';
    public const None = 'none';
    public const Invalid = 'invalid';

    /** Wert => englischer Text */
    public const Texts = [
        self::Passed  => 'Passed',
        self::Warning => 'Passed with warning',
        self::Failed  => 'Failed',
        self::Aborted => 'Aborted',
        self::Running => 'In progress',
        self::None    => 'No test performed',
        self::Invalid => 'Invalid test'
    ];
}

/**
 * UPS-MIB nach RFC 1628, herstellerübergreifend.
 */
class UpsMib
{
    public const BatteryStatus = self::Root . '2.1.0';
    public const OutputSource = self::Root . '4.1.0';
    public const OutputNumLines = self::Root . '4.3.0';
    public const OutputPower = self::Root . '4.4.1.4.';
    public const OutputPercentLoad = self::Root . '4.4.1.5.';
    public const AlarmsPresent = self::Root . '6.1.0';
    public const AlarmDescr = self::Root . '6.2.1.2';
    public const WellKnownAlarms = self::Root . '6.3.';
    public const TestId = self::Root . '7.1.0';
    public const TestSpinLock = self::Root . '7.2.0';
    public const TestResultsSummary = self::Root . '7.3.0';
    public const TestAbort = self::Root . '7.7.2';
    public const TestQuickBattery = self::Root . '7.7.4';

    /**
     * Werte, die nur umgerechnet werden: Name laut NUT => [OID, Faktor, 0 gilt als „nicht unterstützt“].
     * Bei Tabellen ist es die erste Phase.
     */
    public const Values = [
        'ups.mfr'               => [self::Root . '1.1.0', null, false],
        'ups.model'             => [self::Root . '1.2.0', null, false],
        'ups.firmware'          => [self::Root . '1.3.0', null, false],
        'battery.runtime'       => [self::Root . '2.3.0', 60, false],
        'battery.charge'        => [self::Root . '2.4.0', 1, false],
        'battery.voltage'       => [self::Root . '2.5.0', 0.1, true],
        'battery.temperature'   => [self::Root . '2.7.0', 1, true],
        'input.frequency'       => [self::Root . '3.3.1.2.1', 0.1, false],
        'input.voltage'         => [self::Root . '3.3.1.3.1', 1, false],
        'input.current'         => [self::Root . '3.3.1.4.1', 0.1, true],
        'output.frequency'      => [self::Root . '4.2.0', 0.1, false],
        'output.voltage'        => [self::Root . '4.4.1.2.1', 1, false],
        'output.current'        => [self::Root . '4.4.1.3.1', 0.1, false],
        'input.voltage.nominal' => [self::Root . '9.1.0', 1, true],
        'ups.power.nominal'     => [self::Root . '9.5.0', 1, true],
        'ups.realpower.nominal' => [self::Root . '9.6.0', 1, true],
        'battery.runtime.low'   => [self::Root . '9.7.0', 60, true],
        'input.transfer.low'    => [self::Root . '9.9.0', 1, true],
        'input.transfer.high'   => [self::Root . '9.10.0', 1, true]
    ];

    /** upsOutputSource => Wörter wie in `ups.status` (NUT); other(1) sagt nichts aus */
    public const Sources = [
        2 => [Status::Off],
        3 => [Status::Online],
        4 => [Status::Online, Status::Bypass],
        5 => [Status::OnBattery],
        6 => [Status::Online, Status::Boost],
        7 => [Status::Online, Status::Trim]
    ];

    /** upsBatteryStatus: batteryLow, batteryDepleted */
    public const BatteryLow = [3, 4];

    /** upsTestResultsSummary */
    public const TestResults = [
        1 => TestResult::Passed,
        2 => TestResult::Warning,
        3 => TestResult::Failed,
        4 => TestResult::Aborted,
        5 => TestResult::Running,
        6 => TestResult::None
    ];

    public const AlarmBatteryBad = 1;
    public const AlarmOverload = 8;
    public const AlarmCommunicationsLost = 20;

    /** upsWellKnownAlarms: letzte Stelle der OID => englischer Text */
    public const Alarms = [
        self::AlarmBatteryBad         => 'Replace battery',
        2                             => 'On battery',
        3                             => 'Battery low',
        4                             => 'Battery depleted',
        5                             => 'Temperature out of range',
        6                             => 'Input out of range',
        7                             => 'Output out of range',
        self::AlarmOverload           => 'Overload',
        9                             => 'On bypass',
        10                            => 'Bypass out of range',
        11                            => 'Output switched off as requested',
        12                            => 'UPS switched off as requested',
        13                            => 'Battery charger failed',
        14                            => 'Output is off',
        15                            => 'UPS is off',
        16                            => 'Fan failure',
        17                            => 'Fuse failure',
        18                            => 'General fault',
        19                            => 'Self test failed',
        self::AlarmCommunicationsLost => 'No connection to the UPS',
        21                            => 'Waiting for power',
        22                            => 'Shutdown pending',
        23                            => 'Shutdown imminent',
        24                            => 'Self test in progress'
    ];
    private const Root = '1.3.6.1.2.1.33.1.';
}

/**
 * PowerNet-MIB von APC (Zweig upsSmart-UPS / upsBasic, products.hardware.ups).
 */
class PowerNetMib
{
    public const BatteryStatus = self::Root . '2.1.1.0';
    public const BatteryReplace = self::Root . '2.2.4.0';
    public const OutputStatus = self::Root . '4.1.1.0';
    public const TestDiagnostics = self::Root . '7.2.2.0';
    public const TestResult = self::Root . '7.2.3.0';
    public const Sensitivity = self::Root . '5.2.7.0';
    public const CommStatus = self::Root . '8.1.0';
    public const StateFlags = self::Root . '11.1.1.0';

    /** upsAdvBatteryTemperature: Wert für „nicht vorhanden“ */
    public const NoTemperature = 255;

    /** Zeitspannen: Wert für „nicht vorhanden“ */
    public const NoTime = 0xFFFFFFFF;

    /**
     * Werte, die nur umgerechnet werden: Name laut NUT => [OID, Faktor, 0 gilt als „nicht unterstützt“, OID des genaueren Werts in Zehnteln].
     * Zeitspannen (TimeTicks) kommen in Hundertstelsekunden.
     */
    public const Values = [
        'ups.model'               => [self::Root . '1.1.1.0', null, false, null],
        'ups.firmware'            => [self::Root . '1.2.1.0', null, false, null],
        'ups.mfr.date'            => [self::Root . '1.2.2.0', null, false, null],
        'ups.serial'              => [self::Root . '1.2.3.0', null, false, null],
        'battery.date'            => [self::Root . '2.1.3.0', null, false, null],
        'battery.charge'          => [self::Root . '2.2.1.0', 1, false, self::Root . '2.3.1.0'],
        'ups.temperature'         => [self::Root . '2.2.2.0', 1, true, self::Root . '2.3.2.0'],
        'battery.runtime'         => [self::Root . '2.2.3.0', 0.01, false, null],
        'battery.voltage.nominal' => [self::Root . '2.2.7.0', 1, true, null],
        'battery.voltage'         => [self::Root . '2.2.8.0', 1, true, self::Root . '2.3.4.0'],
        'input.voltage'           => [self::Root . '3.2.1.0', 1, false, self::Root . '3.3.1.0'],
        'input.frequency'         => [self::Root . '3.2.4.0', 1, false, self::Root . '3.3.4.0'],
        'output.voltage'          => [self::Root . '4.2.1.0', 1, false, self::Root . '4.3.1.0'],
        'output.frequency'        => [self::Root . '4.2.2.0', 1, false, self::Root . '4.3.2.0'],
        'ups.load'                => [self::Root . '4.2.3.0', 1, false, self::Root . '4.3.3.0'],
        'output.current'          => [self::Root . '4.2.4.0', 1, false, self::Root . '4.3.4.0'],
        Fields::RealPower         => [self::Root . '4.2.8.0', 1, false, null],
        'input.transfer.high'     => [self::Root . '5.2.2.0', 1, true, null],
        'input.transfer.low'      => [self::Root . '5.2.3.0', 1, true, null],
        'battery.runtime.low'     => [self::Root . '5.2.8.0', 0.01, false, null],
        'ups.delay.start'         => [self::Root . '5.2.9.0', 0.01, false, null],
        'ups.delay.shutdown'      => [self::Root . '5.2.10.0', 0.01, false, null]
    ];

    /** upsBasicOutputStatus => Wörter wie in `ups.status` (NUT); alle übrigen Werte sagen nichts über Netz oder Batterie aus */
    public const OutputStates = [
        2  => [Status::Online],
        3  => [Status::OnBattery],
        4  => [Status::Online, Status::Boost],
        5  => [Status::Off],
        6  => [Status::Online, Status::Bypass],
        7  => [Status::Off],
        9  => [Status::Online, Status::Bypass],
        10 => [Status::Online, Status::Bypass],
        11 => [Status::Off],
        12 => [Status::Online, Status::Trim],
        13 => [Status::Online],
        14 => [Status::Online],
        15 => [Status::Online],
        16 => [Status::Online, Status::Bypass],
        17 => [Status::Online, Status::Bypass],
        19 => [Status::Online],
        20 => [Status::Online],
        21 => [Status::Online],
        22 => [Status::Online],
        24 => [Status::Online],
        25 => [Status::Online],
        28 => [Status::Online]
    ];

    /** upsBasicStateOutputState: Stelle im Text (ab 1) => Wort */
    public const Flags = [
        3  => Status::BatteryLow,
        5  => Status::ReplaceBattery,
        9  => Status::Overload,
        10 => Status::Calibration
    ];

    /** upsAdvTestDiagnosticsResults */
    public const TestResults = [
        1 => TestResult::Passed,
        2 => TestResult::Failed,
        3 => TestResult::Invalid,
        4 => TestResult::Running
    ];

    /** upsAdvConfigSensitivity => Wert der Statusvariable */
    public const Sensitivities = [1 => 'auto', 2 => 'low', 3 => 'medium', 4 => 'high'];

    /** Wert der Empfindlichkeit => englischer Text */
    public const SensitivityTexts = ['auto' => 'Automatic', 'low' => 'Low', 'medium' => 'Medium', 'high' => 'High'];
    private const Root = '1.3.6.1.4.1.318.1.1.1.';
}

/**
 * Liest eine USV über SNMP und bildet die Werte auf die Namen und Wörter der Network UPS Tools ab.
 * So nutzt das Modul dieselben Statusvariablen wie das Modul UPS NUT.
 * Werte der PowerNet-MIB (APC) gehen denen der UPS-MIB vor, weil sie genauer sind.
 */
class UpsReader
{
    /** Reihenfolge der Wörter im Status, passend zu Status::Texts */
    private const Order = [
        Status::Calibration, Status::Online, Status::OnBattery, Status::Off, Status::Bypass, Status::BatteryLow,
        Status::ReplaceBattery, Status::Overload, Status::Trim, Status::Boost
    ];

    /**
     * @param Client   $Client  Verbindung zur USV.
     * @param string[] $Missing OIDs, die diese USV nicht kennt und die nicht mehr abgefragt werden.
     */
    public function __construct(private Client $Client, private array $Missing = [])
    {
    }

    /**
     * OIDs, die die USV beim Lesen nicht kannte.
     *
     * @return string[]
     */
    public function GetMissing(): array
    {
        return $this->Missing;
    }

    /**
     * Liest alle Werte der USV.
     *
     * @throws SNMPException    wenn die USV nicht oder fehlerhaft antwortet.
     * @throws NoUpsException wenn das Gerät keine USV ist.
     *
     * @return array<string, string>|null Name laut NUT => Wert als Text, null wenn die Netzwerkkarte keine Verbindung zur USV hat.
     */
    public function Read(): ?array
    {
        $Raw = $this->Client->Get([UpsMib::OutputSource, PowerNetMib::OutputStatus]);
        $HasUpsMib = $Raw[UpsMib::OutputSource] !== null;
        $HasPowerNet = $Raw[PowerNetMib::OutputStatus] !== null;
        if (!$HasUpsMib && !$HasPowerNet) {
            throw new NoUpsException('neither UPS-MIB nor PowerNet-MIB');
        }
        $OIDs = [];
        if ($HasUpsMib) {
            $OIDs = array_merge(
                array_column(UpsMib::Values, 0),
                [UpsMib::BatteryStatus, UpsMib::OutputNumLines, UpsMib::OutputPower . '1', UpsMib::OutputPercentLoad . '1', UpsMib::AlarmsPresent, UpsMib::TestResultsSummary]
            );
        }
        if ($HasPowerNet) {
            $OIDs = array_merge(
                $OIDs,
                array_column(PowerNetMib::Values, 0),
                array_filter(array_column(PowerNetMib::Values, 3)),
                [PowerNetMib::BatteryStatus, PowerNetMib::BatteryReplace, PowerNetMib::TestResult, PowerNetMib::Sensitivity, PowerNetMib::CommStatus, PowerNetMib::StateFlags]
            );
        }
        $Raw += array_fill_keys($OIDs, null);
        $Known = $this->Client->Get(array_values(array_diff($OIDs, $this->Missing)));
        $Raw = array_replace($Raw, $Known);
        $this->Missing = array_values(array_unique(array_merge($this->Missing, array_keys($Known, null, true))));

        $Alarms = $HasUpsMib ? $this->ReadAlarms($Raw[UpsMib::AlarmsPresent]) : null;
        if (($HasPowerNet && ($Raw[PowerNetMib::CommStatus] === 2)) || in_array(UpsMib::AlarmCommunicationsLost, $Alarms ?? [], true)) {
            return null;
        }
        $Result = [];
        if ($HasUpsMib) {
            $Result = $this->ConvertUpsMib($Raw);
            if ($Alarms !== null) {
                $Result['ups.alarm'] = implode(', ', array_map(fn (int $Alarm): string => UpsMib::Alarms[$Alarm], $Alarms));
            }
        }
        if ($HasPowerNet) {
            $Result = array_replace($Result, $this->ConvertPowerNet($Raw));
            $Result['ups.mfr'] ??= 'APC';
        }
        // Nicht unterstützte Werte melden manche Karten als 0
        if (((float) ($Result['ups.load'] ?? 0) > 0) && ((float) ($Result[Fields::RealPower] ?? 0) == 0)) {
            unset($Result[Fields::RealPower]);
        }
        $BatteryNormal = ($Raw[PowerNetMib::BatteryStatus] ?? $Raw[UpsMib::BatteryStatus] ?? null) === 2;
        if ($BatteryNormal && isset($Result['battery.charge']) && ((float) $Result['battery.charge'] == 0)) {
            unset($Result['battery.charge']);
        }
        $Words = $this->GetWords($Raw, $Alarms ?? []);
        if ($Words !== []) {
            $Result[Fields::UpsStatus] = implode(' ', $Words);
        }
        return $Result;
    }

    /**
     * Startet den kurzen Selbsttest.
     *
     * @throws NotSupportedException wenn die USV ihn nicht anbietet.
     */
    public function StartTest(): void
    {
        if ($this->Client->Get([PowerNetMib::TestDiagnostics])[PowerNetMib::TestDiagnostics] !== null) {
            $this->Client->Set([[PowerNetMib::TestDiagnostics, BER::Integer, 2]]);
            return;
        }
        $this->SetTest(UpsMib::TestQuickBattery);
    }

    /**
     * Bricht den laufenden Selbsttest ab. Das kennt nur die UPS-MIB.
     *
     * @throws NotSupportedException wenn die USV es nicht anbietet.
     */
    public function StopTest(): void
    {
        $this->SetTest(UpsMib::TestAbort);
    }

    /**
     * Löst einen Test der UPS-MIB aus. RFC 1628 verlangt den gelesenen Wert von upsTestSpinLock in derselben Anfrage.
     */
    private function SetTest(string $Test): void
    {
        $Raw = $this->Client->Get([UpsMib::TestSpinLock, UpsMib::TestId]);
        if ($Raw[UpsMib::TestId] === null) {
            throw new NotSupportedException('no upsTestId');
        }
        $VarBinds = [[UpsMib::TestId, BER::ObjectIdentifier, $Test]];
        if ($Raw[UpsMib::TestSpinLock] !== null) {
            array_unshift($VarBinds, [UpsMib::TestSpinLock, BER::Integer, $Raw[UpsMib::TestSpinLock]]);
        }
        $this->Client->Set($VarBinds);
    }

    /**
     * Aktive Alarme der UPS-MIB.
     *
     * @return int[]|null Nummern der bekannten Alarme, null wenn die USV die Alarme nicht liefert.
     */
    private function ReadAlarms(mixed $Present): ?array
    {
        if (!is_int($Present)) {
            return null;
        }
        $Alarms = [];
        if ($Present > 0) {
            foreach ($this->Client->Walk([UpsMib::AlarmDescr])[UpsMib::AlarmDescr] as $OID) {
                if (!is_string($OID) || !str_starts_with($OID, UpsMib::WellKnownAlarms)) {
                    continue;
                }
                $Alarm = (int) substr($OID, strlen(UpsMib::WellKnownAlarms));
                if (isset(UpsMib::Alarms[$Alarm])) {
                    $Alarms[] = $Alarm;
                }
            }
        }
        $Alarms = array_unique($Alarms);
        sort($Alarms);
        return $Alarms;
    }

    /**
     * @param array<string, mixed> $Raw OID => Wert
     *
     * @return array<string, string> Name laut NUT => Wert
     */
    private function ConvertUpsMib(array $Raw): array
    {
        $Result = [];
        foreach (UpsMib::Values as $Name => [$OID, $Factor, $NonZero]) {
            $Result[$Name] = self::Convert($Raw[$OID], $Factor, $NonZero);
        }
        // Mehrere Phasen: Leistung als Summe, Auslastung der am stärksten belasteten Phase
        $Load = [$Raw[UpsMib::OutputPercentLoad . '1']];
        $Power = [$Raw[UpsMib::OutputPower . '1']];
        $Lines = min(3, (int) $Raw[UpsMib::OutputNumLines]);
        if ($Lines > 1) {
            $More = [];
            for ($Line = 2; $Line <= $Lines; $Line++) {
                array_push($More, UpsMib::OutputPercentLoad . $Line, UpsMib::OutputPower . $Line);
            }
            foreach ($this->Client->Get($More) as $OID => $Value) {
                if (str_starts_with($OID, UpsMib::OutputPercentLoad)) {
                    $Load[] = $Value;
                } else {
                    $Power[] = $Value;
                }
            }
        }
        $Load = array_filter($Load, 'is_int');
        $Power = array_filter($Power, 'is_int');
        $Result['ups.load'] = ($Load === []) ? null : (string) max($Load);
        $Result[Fields::RealPower] = ($Power === []) ? null : (string) array_sum($Power);
        $Result['ups.test.result'] = UpsMib::TestResults[(int) $Raw[UpsMib::TestResultsSummary]] ?? null;
        return array_filter($Result, 'is_string');
    }

    /**
     * @param array<string, mixed> $Raw OID => Wert
     *
     * @return array<string, string> Name laut NUT => Wert
     */
    private function ConvertPowerNet(array $Raw): array
    {
        $Result = [];
        foreach (PowerNetMib::Values as $Name => [$OID, $Factor, $NonZero, $Precise]) {
            $Value = $Raw[$OID];
            if (($Value === PowerNetMib::NoTime) || (($Name === 'ups.temperature') && ($Value === PowerNetMib::NoTemperature))) {
                continue;
            }
            // Der genauere Wert fehlt bei älteren Karten oder ist dort 0
            if (($Precise !== null) && is_int($Raw[$Precise]) && ($Raw[$Precise] > 0)) {
                $Result[$Name] = self::Convert($Raw[$Precise], 0.1, $NonZero);
                continue;
            }
            $Result[$Name] = self::Convert($Value, $Factor, $NonZero);
        }
        $Result['ups.test.result'] = PowerNetMib::TestResults[(int) $Raw[PowerNetMib::TestResult]] ?? null;
        $Result['input.sensitivity'] = PowerNetMib::Sensitivities[(int) $Raw[PowerNetMib::Sensitivity]] ?? null;
        return array_filter($Result, 'is_string');
    }

    /**
     * Wert als Text, wie ihn ein NUT-Server liefern würde.
     *
     * @param mixed          $Value   Wert aus der Antwort, null wenn nicht vorhanden.
     * @param float|int|null $Factor  Faktor, null für Text.
     * @param bool           $NonZero 0 bedeutet „nicht unterstützt“.
     */
    private static function Convert(mixed $Value, float|int|null $Factor, bool $NonZero): ?string
    {
        if ($Factor === null) {
            if (!is_string($Value)) {
                return null;
            }
            $Value = mb_check_encoding($Value, 'UTF-8') ? $Value : mb_convert_encoding($Value, 'UTF-8', 'ISO-8859-1');
            $Value = trim(preg_replace('/[\x00-\x1F]+/', ' ', $Value));
            return ($Value === '') ? null : $Value;
        }
        // Negative Zahlen bedeuten „nicht unterstützt“
        if (!is_int($Value) || ($Value < 0) || ($NonZero && ($Value === 0))) {
            return null;
        }
        return (string) round($Value * $Factor, 2);
    }

    /**
     * Zustand als Wörter wie in `ups.status` (NUT).
     *
     * @param array<string, mixed> $Raw    OID => Wert
     * @param int[]                $Alarms Aktive Alarme der UPS-MIB
     *
     * @return string[]
     */
    private function GetWords(array $Raw, array $Alarms): array
    {
        $Words = PowerNetMib::OutputStates[(int) $Raw[PowerNetMib::OutputStatus]] ?? UpsMib::Sources[(int) $Raw[UpsMib::OutputSource]] ?? [];
        if (in_array($Raw[UpsMib::BatteryStatus] ?? null, UpsMib::BatteryLow, true) || (($Raw[PowerNetMib::BatteryStatus] ?? null) === 3)) {
            $Words[] = Status::BatteryLow;
        }
        if (in_array(UpsMib::AlarmBatteryBad, $Alarms, true) || (($Raw[PowerNetMib::BatteryReplace] ?? null) === 2)) {
            $Words[] = Status::ReplaceBattery;
        }
        if (in_array(UpsMib::AlarmOverload, $Alarms, true)) {
            $Words[] = Status::Overload;
        }
        $Flags = (string) ($Raw[PowerNetMib::StateFlags] ?? '');
        if (preg_match('/^[01]{10,}/', $Flags) === 1) { // sonst „UNKNOWN“
            foreach (PowerNetMib::Flags as $Position => $Word) {
                if ($Flags[$Position - 1] === '1') {
                    $Words[] = $Word;
                }
            }
        }
        return array_values(array_intersect(self::Order, $Words));
    }
}
