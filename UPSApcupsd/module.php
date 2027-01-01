<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/libs/UpsBase.php';
require_once dirname(__DIR__) . '/libs/ApcupsdLib.php';

use UPS\Apcupsd\Fields;
use UPS\Apcupsd\Group;
use UPS\Apcupsd\NisClient;
use UPS\Apcupsd\Property;
use UPS\Apcupsd\SelfTest;
use UPS\Apcupsd\StatFlag;
use UPS\Apcupsd\StatusData;
use UPS\Kind;
use UPS\ModuleState;
use UPS\Variable;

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
 * UPSApcupsd ist die Klasse für das Symcon-Modul 'UPS apcupsd'.
 * Liest den Zustand einer USV über den Netzwerkdienst (NIS) von apcupsd. Das Modul liest nur und sendet keine Kommandos an die USV.
 */
class UPSApcupsd extends UPSBase
{
    /** Bits aus STATFLAG je Zustand. */
    private const StateFlags = [
        Variable::Online         => StatFlag::Online,
        Variable::OnBattery      => StatFlag::OnBattery,
        Variable::BatteryLow     => StatFlag::BatteryLow,
        Variable::ReplaceBattery => StatFlag::ReplaceBattery,
        Variable::Overload       => StatFlag::Overload
    ];

    /**
     * Interne Funktion des SDK.
     */
    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyInteger(Property::MaxDataAge, 300);
        $this->RegisterPropertyBoolean(Property::ShowDaemonInfo, false);
        $this->RegisterPropertyBoolean(Property::ReadEvents, false);
    }

    protected function GetPrefix(): string
    {
        return 'APCUPSD';
    }

    protected function GetStatusTexts(): array
    {
        return StatFlag::StatusTexts;
    }

    protected function GetDefaultPort(): int
    {
        return NisClient::DefaultPort;
    }

    protected function GetModuleDir(): string
    {
        return __DIR__;
    }

    protected function GetSeries(): array
    {
        return Fields::Series;
    }

    protected function GetArchivePreset(): array
    {
        return Fields::ArchivePreset;
    }

    protected function GetTileRoles(): array
    {
        return Fields::Roles;
    }

    protected function GetErrorStates(): array
    {
        return [
            ModuleState::NotReachable     => 'apcupsd not reachable',
            ModuleState::IncompleteAnswer => 'Incomplete answer from apcupsd'
        ];
    }

    /**
     * Messwerte für die Kachel: die Felder der Gruppe Messwerte, die berechnete Leistung hinter der Auslastung.
     *
     * @return array<string, array{0: string, 1: string}> Ident => [Art, englischer Name]
     */
    protected function GetMeasurements(): array
    {
        $Result = [];
        foreach (Fields::All as $Field => [$Group, $Kind, $Name]) {
            if ($Group != Group::Measurement) {
                continue;
            }
            $Result[$Field] = [$Kind, $Name];
            if ($Field == 'LOADPCT') {
                $Result[Variable::Power] = [Kind::Watt, 'Power'];
            }
        }
        return $Result;
    }

    /**
     * Variablen der Felder entstehen erst, wenn apcupsd das Feld liefert.
     * Vorhandene erhalten hier die aktuelle Darstellung; die einer abgeschalteten Gruppe werden entfernt.
     */
    protected function MaintainVariables(): void
    {
        foreach (array_keys(Fields::All) as $Field) {
            if ($this->FindIDForIdent($Field) > 0) {
                $this->MaintainField($Field, $this->IsFieldEnabled($Field));
            }
        }
        $ReadEvents = $this->ReadPropertyBoolean(Property::ReadEvents);
        $this->MaintainVariable(Variable::LastEvent, $this->Translate('Last event'), VARIABLETYPE_STRING, [], Variable::LastEventPosition, $ReadEvents);
        $this->MaintainVariable(Variable::LastEventTime, $this->Translate('Time of last event'), VARIABLETYPE_INTEGER, $this->DateTimePresentation(), Variable::LastEventPosition + 1, $ReadEvents);
    }

    /**
     * Fragt apcupsd ab, setzt den Status der Instanz und schreibt die Werte in die Statusvariablen.
     *
     * @return bool true wenn apcupsd vollständig geantwortet hat.
     */
    protected function QueryState(): bool
    {
        $Host = trim($this->ReadPropertyString(Property::Host));
        if ($Host == '') {
            echo $this->Translate('No host configured.') . PHP_EOL;
            return false;
        }
        $Port = $this->ReadPropertyInteger(Property::Port);
        $Timeout = $this->GetTimeout();

        $Complete = false;
        try {
            $Lines = NisClient::Query($Host, $Port, NisClient::CommandStatus, $Timeout, $Complete);
        } catch (\RuntimeException $Exception) {
            // Messwerte und Zustände bleiben stehen, den Fehler zeigen Instanzstatus, STATUS und „Verbindung zur USV“
            $this->SendDebug('Connect failed', $Exception->getMessage(), 0);
            $this->SetStatus(ModuleState::NotReachable);
            echo $this->Translate('apcupsd not reachable') . ': ' . $Exception->getMessage() . PHP_EOL;
            return false;
        }
        $this->SendDebug('Status', implode("\n", $Lines), 0);
        if (!$Complete || !StatusData::IsComplete($Lines)) {
            // Unvollständige Antworten werden verworfen
            $this->SetStatus(ModuleState::IncompleteAnswer);
            echo $this->Translate('Incomplete answer from apcupsd.') . PHP_EOL;
            return false;
        }
        $this->SetStatus(ModuleState::Active);
        $this->LastUpdate = time();
        $this->WriteStatus(StatusData::Parse($Lines));

        if ($this->ReadPropertyBoolean(Property::ReadEvents)) {
            $this->ReadEvents($Host, $Port, $Timeout);
        }
        return true;
    }

    /**
     * Schreibt die Felder einer vollständigen Statusantwort in die Statusvariablen.
     *
     * @param array<string, string> $Data Feldname => Wert als Text.
     */
    private function WriteStatus(array $Data): void
    {
        $Flags = isset($Data['STATFLAG']) ? StatusData::ToFlags($Data['STATFLAG']) : null;
        if ($Flags === null) {
            $Flags = isset($Data[Variable::Status]) ? StatusData::FlagsFromStatus($Data[Variable::Status]) : null;
        }
        if ($Flags !== null) {
            $this->WriteStates(array_map(fn (int $Bit): bool => ($Flags & $Bit) != 0, self::StateFlags));
        }
        $this->WriteConnection($Flags, $Data);

        $Sample = [];
        foreach ($Data as $Field => $Text) {
            if (!array_key_exists($Field, Fields::All) || !$this->IsFieldEnabled($Field)) {
                continue; // unbekannte Felder ignorieren
            }
            $Value = $this->ConvertField($Field, $Text);
            if ($Value === null) {
                continue; // kein Wert (N/A): Variable unverändert lassen
            }
            if ($this->FindIDForIdent($Field) == 0) {
                $this->MaintainField($Field, true);
            }
            $this->SetValue($Field, $Value);
            if (isset(Fields::Series[$Field])) {
                $Sample[$Field] = (float) $Value;
            }
        }
        // Die Nennleistung kommt aus dem Feld NOMPOWER, sonst aus der Eigenschaft der Instanz.
        $Power = $this->WritePower(
            isset($Data['LOADPCT']) ? StatusData::ToFloat($Data['LOADPCT']) : null,
            isset($Data['NOMPOWER']) ? StatusData::ToFloat($Data['NOMPOWER']) : null
        );
        if ($Power !== null) {
            $Sample[Variable::Power] = $Power;
        }
        $this->AddSample($Sample);
    }

    /**
     * Setzt die Variablen „Verbindung zur USV“ und „Status“.
     * Gestört ist die Verbindung, wenn apcupsd COMMLOST meldet oder die Daten älter sind als erlaubt.
     *
     * @param int|null              $Flags Bitmaske des Zustands, null wenn unbekannt.
     * @param array<string, string> $Data  Feldname => Wert als Text.
     */
    private function WriteConnection(?int $Flags, array $Data): void
    {
        $Lost = ($Flags !== null) && (($Flags & StatFlag::CommLost) != 0);
        $Reason = 'apcupsd has lost the connection to the UPS.';
        $MaxAge = $this->ReadPropertyInteger(Property::MaxDataAge);
        $DataTime = isset($Data['DATE']) ? StatusData::ToTime($Data['DATE']) : null;
        if (!$Lost && ($MaxAge > 0) && ($DataTime !== null) && ((time() - $DataTime) > $MaxAge)) {
            $Lost = true;
            $Reason = 'apcupsd delivers outdated data.';
        }
        $this->WriteUpsConnection($Lost, $Reason, 'apcupsd has a connection to the UPS again.', $Data[Variable::Status] ?? null);
    }

    /**
     * Liest die Ereignisliste von apcupsd und schreibt das letzte Ereignis in die Statusvariablen.
     * Die Abfrage ist eine optionale Zusatzabfrage, Fehler erscheinen nur im Debug.
     *
     * @param string $Host    Hostname oder IP-Adresse.
     * @param int    $Port    TCP-Port.
     * @param int    $Timeout Zeitlimit in Sekunden.
     */
    private function ReadEvents(string $Host, int $Port, int $Timeout): void
    {
        $Complete = false;
        try {
            $Lines = NisClient::Query($Host, $Port, NisClient::CommandEvents, $Timeout, $Complete);
        } catch (\RuntimeException $Exception) {
            $this->SendDebug('Events failed', $Exception->getMessage(), 0);
            return;
        }
        $this->SendDebug('Events', implode("\n", $Lines), 0);
        if (!$Complete || (count($Lines) == 0)) {
            return;
        }
        $Event = StatusData::ParseEvent($Lines[count($Lines) - 1]);
        $this->SetValue(Variable::LastEvent, $Event['Text']);
        if ($Event['Time'] !== null) {
            $this->SetValue(Variable::LastEventTime, $Event['Time']);
        }
    }

    /**
     * Wandelt den Text eines Feldes in den Wert der Statusvariable.
     *
     * @param string $Field Feldname.
     * @param string $Text  Wert als Text.
     *
     * @return bool|float|int|string|null Der Wert, null wenn das Feld keinen Wert hat.
     */
    private function ConvertField(string $Field, string $Text): mixed
    {
        $Kind = Fields::All[$Field][1];
        if ($Text === StatusData::NotAvailable) {
            return null;
        }
        if (array_key_exists($Kind, Kind::Float)) {
            return StatusData::ToFloat($Text);
        }
        return match ($Kind) {
            Kind::Count                => StatusData::ToInt($Text),
            // apcupsd liefert Zeitspannen je Feld in Minuten (`83.0 Minutes`) oder Sekunden (`180 Seconds`), geführt werden sie in Sekunden
            Kind::Duration             => (($Number = StatusData::ToFloat($Text)) === null) ? null : (int) round($Number * ((stripos($Text, 'min') !== false) ? 60 : 1)),
            Kind::Flags                => StatusData::ToFlags($Text),
            Kind::Time                 => StatusData::ToTime($Text),
            default                    => $Text
        };
    }

    /**
     * Prüft, ob die Gruppe eines Feldes angezeigt wird.
     *
     * @param string $Field Feldname.
     *
     * @return bool true wenn die Variable des Feldes geführt wird.
     */
    private function IsFieldEnabled(string $Field): bool
    {
        $Group = Fields::All[$Field][0];
        if ($Group == Group::Measurement) {
            return true;
        }
        return $this->ReadPropertyBoolean(Group::Properties[$Group]);
    }

    /**
     * Legt die Statusvariable eines Feldes an, aktualisiert ihre Darstellung oder entfernt sie.
     *
     * @param string $Field Feldname, zugleich Ident der Variable.
     * @param bool   $Keep  false entfernt die Variable.
     */
    private function MaintainField(string $Field, bool $Keep): void
    {
        [, $Kind, $Name] = Fields::All[$Field];
        $Position = Variable::FirstFieldPosition + array_search($Field, array_keys(Fields::All));
        if ($Position >= Variable::PowerPosition) {
            $Position++; // Platz für die berechnete Leistung hinter der Auslastung
        }
        $this->MaintainKindVariable($Field, $Name, $Kind, $Position, $Keep, ($Field === 'SELFTEST') ? SelfTest::Texts : []);
    }
}

/* @} */
