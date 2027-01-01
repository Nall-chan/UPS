<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/libs/UpsBase.php';
require_once dirname(__DIR__) . '/libs/NutVariables.php';
require_once dirname(__DIR__) . '/libs/SnmpLib.php';

use UPS\ModuleState;
use UPS\NUT\Fields;
use UPS\NUT\Status;
use UPS\SNMP\Client;
use UPS\SNMP\CommunityV1;
use UPS\SNMP\CommunityV2c;
use UPS\SNMP\ErrorStatusException;
use UPS\SNMP\NotSupportedException;
use UPS\SNMP\NoUpsException;
use UPS\SNMP\ParseException;
use UPS\SNMP\PowerNetMib;
use UPS\SNMP\Property;
use UPS\SNMP\SNMPException;
use UPS\SNMP\TestResult;
use UPS\SNMP\UDPTransport;
use UPS\SNMP\UpsReader;

/**
 * @addtogroup UPS
 * @{
 *
 * @file          module.php
 *
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 *
 * @version       1.03
 */

/**
 * UPSSnmp ist die Klasse für das Symcon-Modul 'UPS SNMP'.
 * Liest den Zustand einer USV mit Netzwerkkarte über SNMP (UPS-MIB nach RFC 1628, PowerNet-MIB von APC) und startet
 * den Selbsttest, wenn eine Community zum Schreiben eingetragen ist. Die Werte führt das Modul unter den Namen der
 * Network UPS Tools, die Statusvariablen gleichen deshalb denen des Moduls UPS NUT.
 *
 * @property array $MissingOIDs  Nur SNMPv1: OIDs, die diese USV nicht kennt. Jede kostet sonst bei jeder Abfrage eine eigene Anfrage.
 * @property int   $MissingSince Zeitpunkt (Unix), seit dem MissingOIDs gilt.
 */
class UPSSnmp extends UPSBase
{
    use \UPS\NUT\FieldVariables;

    /** Werte der Eigenschaft Version, wie im Protokoll. */
    private const VersionV1 = 0;
    private const VersionV2c = 1;

    /** Kommando der Kachel. */
    private const TileTest = 'StartBatteryTest';

    /** Zeit in Sekunden, nach der fehlende OIDs erneut abgefragt werden. */
    private const MissingLifetime = 3600;

    /** Weitere Zustände, die über SNMP vorkommen, mit ihren englischen Texten. */
    private const ExtraStatusTexts = [
        'OL LB RB'       => ['On mains', 'Battery low', 'Replace battery'],
        'OL BYPASS'      => ['On mains', 'Bypass active'],
        'OL BYPASS LB'   => ['On mains', 'Bypass active', 'Battery low'],
        'OL BYPASS RB'   => ['On mains', 'Bypass active', 'Replace battery'],
        'OL BYPASS OVER' => ['On mains', 'Bypass active', 'Overload'],
        'OL RB TRIM'     => ['On mains', 'Replace battery', 'Voltage is reduced'],
        'OL RB BOOST'    => ['On mains', 'Replace battery', 'Voltage is boosted'],
        'OFF'            => ['Output is off'],
        'OFF LB'         => ['Output is off', 'Battery low'],
        'OFF RB'         => ['Output is off', 'Replace battery']
    ];

    /**
     * Interne Funktion des SDK.
     */
    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyInteger(Property::Version, self::VersionV2c);
        $this->RegisterPropertyString(Property::ReadCommunity, '');
        $this->RegisterPropertyString(Property::WriteCommunity, '');
        $this->MissingOIDs = [];
        $this->MissingSince = 0;
    }

    /**
     * Interne Funktion des SDK.
     */
    public function ApplyChanges(): void
    {
        $this->MissingOIDs = [];
        $this->MissingSince = 0;
        parent::ApplyChanges();
    }

    /**
     * Symcon-Instanz-Funktion 'UPSSNMP_StartBatteryTest'.
     * Startet den kurzen Selbsttest der USV.
     *
     * @return bool true wenn die USV das Kommando angenommen hat.
     */
    public function StartBatteryTest(): bool
    {
        return $this->RunTest(true);
    }

    /**
     * Symcon-Instanz-Funktion 'UPSSNMP_StopBatteryTest'.
     * Bricht den laufenden Selbsttest der USV ab. Das unterstützen nur USVs mit der UPS-MIB (RFC 1628).
     *
     * @return bool true wenn die USV das Kommando angenommen hat.
     */
    public function StopBatteryTest(): bool
    {
        return $this->RunTest(false);
    }

    protected function GetPrefix(): string
    {
        return 'UPSSNMP';
    }

    protected function GetDefaultPort(): int
    {
        return 161;
    }

    protected function GetModuleDir(): string
    {
        return __DIR__;
    }

    protected function GetStatusTexts(): array
    {
        return Status::Texts + self::ExtraStatusTexts;
    }

    protected function GetErrorStates(): array
    {
        return [
            ModuleState::NotReachable     => 'The UPS does not answer',
            ModuleState::IncompleteAnswer => 'Invalid answer from the UPS',
            ModuleState::UnknownUps       => 'The device is not a supported UPS',
            ModuleState::NoCommunity      => 'No read community configured'
        ];
    }

    protected function GetFieldTexts(string $Name): array
    {
        return match ($Name) {
            'ups.test.result'   => TestResult::Texts,
            'input.sensitivity' => PowerNetMib::SensitivityTexts,
            default             => []
        };
    }

    /**
     * Kommandos für die Kachel: nur mit Community zum Schreiben.
     *
     * @return array<int, array{id: string, name: string, confirm: string}>
     */
    protected function GetTileControls(): array
    {
        if ($this->ReadPropertyString(Property::WriteCommunity) == '') {
            return [];
        }
        return [['id' => self::TileTest, 'name' => 'Start self test', 'confirm' => 'Start the self test of the UPS?']];
    }

    protected function GetModuleTileTexts(): array
    {
        return ['Start self test', 'Start the self test of the UPS?'];
    }

    /**
     * Kommando der Kachel. Die Meldung erscheint als Hinweis in der Kachel.
     *
     * @param string $Ident Name der Aktion.
     * @param mixed  $Value Kommando.
     *
     * @return bool false wenn die Aktion unbekannt ist.
     */
    protected function HandleAction(string $Ident, mixed $Value): bool
    {
        if (($Ident != self::TileCommand) || ($Value !== self::TileTest)) {
            return false;
        }
        ob_start();
        try {
            $this->StartBatteryTest();
        } finally {
            $Message = trim((string) ob_get_clean());
        }
        if ($Message != '') {
            $this->PushTileNotice($Message);
        }
        return true;
    }

    /**
     * Fragt die USV ab, setzt den Status der Instanz und schreibt die Werte in die Statusvariablen.
     *
     * @return bool true wenn die USV vollständig geantwortet hat.
     */
    protected function QueryState(): bool
    {
        if (trim($this->ReadPropertyString(Property::Host)) == '') {
            echo $this->Translate('No host configured.') . PHP_EOL;
            return false;
        }
        if ($this->ReadPropertyString(Property::ReadCommunity) == '') {
            $this->SetStatus(ModuleState::NoCommunity);
            echo $this->Translate('No read community configured') . '.' . PHP_EOL;
            return false;
        }
        $RememberMissing = $this->ReadPropertyInteger(Property::Version) == self::VersionV1;
        if ($this->MissingSince < time() - self::MissingLifetime) {
            $this->MissingOIDs = [];
            $this->MissingSince = time();
        }
        try {
            $Reader = new UpsReader($this->CreateClient(), $RememberMissing ? $this->MissingOIDs : []);
            $Data = $Reader->Read();
        } catch (NoUpsException $Exception) {
            $this->SendDebug('No UPS', $Exception->getMessage(), 0);
            $this->SetStatus(ModuleState::UnknownUps);
            echo $this->Translate('The device is not a supported UPS') . '.' . PHP_EOL;
            return false;
        } catch (ParseException | ErrorStatusException $Exception) {
            $this->SendDebug('Invalid answer', $Exception->getMessage(), 0);
            $this->SetStatus(ModuleState::IncompleteAnswer);
            echo $this->Translate('Invalid answer from the UPS') . ': ' . $Exception->getMessage() . PHP_EOL;
            return false;
        } catch (SNMPException $Exception) {
            // Messwerte und Zustände bleiben stehen, den Fehler zeigen Instanzstatus, STATUS und „Verbindung zur USV“
            $this->SendDebug('No answer', $Exception->getMessage(), 0);
            $this->SetStatus(ModuleState::NotReachable);
            echo $this->Translate('The UPS does not answer. Check the host, the SNMP version and the read community.') . PHP_EOL;
            return false;
        }
        $this->SetStatus(ModuleState::Active);
        if ($Data === null) {
            // Die Netzwerkkarte antwortet, hat aber keine Verbindung zur USV: Messwerte und Zustände bleiben stehen.
            $this->WriteUpsConnection(true, 'The network card has no connection to the UPS.', '', null);
            return true;
        }
        if ($RememberMissing) {
            $this->MissingOIDs = $Reader->GetMissing();
        }
        if (($Data['ups.alarm'] ?? '') != '') {
            $Data['ups.alarm'] = implode(', ', array_map(fn (string $Alarm): string => $this->Translate($Alarm), explode(', ', $Data['ups.alarm'])));
        }
        $this->SendDebug('Variables', json_encode($Data), 0);
        $this->LastUpdate = time();
        $this->WriteUpsConnection(false, '', 'The network card is connected to the UPS again.', $Data[Fields::UpsStatus] ?? null);
        $this->WriteData($Data);
        return true;
    }

    /**
     * Verbindung zur USV mit den Zugangsdaten der Konfiguration.
     *
     * @throws SNMPException wenn der Host nicht aufgelöst werden kann.
     */
    private function CreateClient(): Client
    {
        $Class = ($this->ReadPropertyInteger(Property::Version) == self::VersionV1) ? CommunityV1::class : CommunityV2c::class;
        $WriteCommunity = $this->ReadPropertyString(Property::WriteCommunity);
        return new Client(
            new UDPTransport(trim($this->ReadPropertyString(Property::Host)), $this->ReadPropertyInteger(Property::Port)),
            new $Class($this->ReadPropertyString(Property::ReadCommunity)),
            ($WriteCommunity == '') ? null : new $Class($WriteCommunity),
            function (string $Text): void
            {
                $this->SendDebug('SNMP', $Text, 0);
            },
            $this->GetTimeout() / Client::Tries // das Zeitlimit gilt für alle Versuche zusammen
        );
    }

    /**
     * Startet den Selbsttest oder bricht ihn ab und meldet Fehler an den Aufrufer.
     *
     * @param bool $Start false bricht den Test ab.
     *
     * @return bool true wenn die USV das Kommando angenommen hat.
     */
    private function RunTest(bool $Start): bool
    {
        if (!$this->CheckStandby()) {
            return false;
        }
        if (trim($this->ReadPropertyString(Property::Host)) == '') {
            echo $this->Translate('No host configured.') . PHP_EOL;
            return false;
        }
        if ($this->ReadPropertyString(Property::ReadCommunity) == '') {
            echo $this->Translate('No read community configured') . '.' . PHP_EOL;
            return false;
        }
        if ($this->ReadPropertyString(Property::WriteCommunity) == '') {
            echo $this->Translate('No write community configured. The self test needs a community with write access.') . PHP_EOL;
            return false;
        }
        try {
            $Reader = new UpsReader($this->CreateClient());
            if ($Start) {
                $Reader->StartTest();
            } else {
                $Reader->StopTest();
            }
        } catch (NotSupportedException $Exception) {
            echo $this->Translate('The UPS does not support this command') . '.' . PHP_EOL;
            return false;
        } catch (ErrorStatusException $Exception) {
            echo $this->Translate('The UPS rejects the command') . ': ' . $Exception->getMessage() . PHP_EOL;
            return false;
        } catch (ParseException $Exception) {
            echo $this->Translate('Invalid answer from the UPS') . ': ' . $Exception->getMessage() . PHP_EOL;
            return false;
        } catch (SNMPException $Exception) {
            $this->SendDebug('No answer', $Exception->getMessage(), 0);
            echo $this->Translate('The UPS does not answer. Check the host, the SNMP version and both communities.') . PHP_EOL;
            return false;
        }
        return true;
    }
}

/* @} */
