<?php

declare(strict_types=1);

/**
 * @package       UPS
 * @file          NutVariables.php
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 * @version       1.03
 */

namespace UPS\NUT;

require_once __DIR__ . '/NutLib.php';

use UPS\Kind;
use UPS\Role;
use UPS\Variable;

/**
 * Statusvariablen für Werte, die unter den Namen der Network UPS Tools vorliegen (siehe Fields::All).
 * Gemeinsamer Teil der Module UPS NUT und UPS SNMP, zu verwenden in Klassen, die von UPSBase erben.
 */
trait FieldVariables
{
    protected function GetStatusTexts(): array
    {
        return Status::Texts;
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

    /**
     * Messwerte für die Kachel: die Variablen der Gruppe Messwerte, die Leistung hinter der Auslastung.
     *
     * @return array<string, array{0: string, 1: string}> Ident => [Art, englischer Name]
     */
    protected function GetMeasurements(): array
    {
        $Result = [];
        foreach (Fields::All as [$Ident, $Group, $Kind, $Name]) {
            if ($Group != Group::Measurement) {
                continue;
            }
            $Result[$Ident] = [$Kind, $Name];
            if ($Ident == Fields::Roles[Role::Load]) {
                $Result[Variable::Power] = [Kind::Watt, 'Power'];
            }
        }
        return $Result;
    }

    /**
     * Variablen entstehen erst, wenn der Dienst den Wert liefert.
     * Vorhandene erhalten hier die aktuelle Darstellung; die einer abgeschalteten Gruppe werden entfernt.
     */
    protected function MaintainVariables(): void
    {
        foreach (Fields::All as $Name => [$Ident]) {
            if ($this->FindIDForIdent($Ident) > 0) {
                $this->MaintainField($Name, $this->IsFieldEnabled($Name));
            }
        }
    }

    /**
     * Texte für die festen Werte eines Textfelds, z. B. für das Ergebnis des Selbsttests.
     *
     * @param string $Name Name laut NUT.
     *
     * @return array<string, string> Wert => englischer Text, leer wenn der Wert unverändert erscheint.
     */
    protected function GetFieldTexts(string $Name): array
    {
        return [];
    }

    /**
     * Schreibt die Variablen einer vollständigen Antwort in die Statusvariablen.
     *
     * @param array<string, string> $Data Name laut NUT => Wert als Text.
     */
    protected function WriteData(array $Data): void
    {
        if (isset($Data[Fields::UpsStatus])) {
            $StatusText = $Data[Fields::UpsStatus];
            $this->WriteStates(array_map(fn (string $Word): bool => Status::Has($StatusText, $Word), Fields::StateWords));
        }

        $Sample = [];
        foreach ($Data as $Name => $Text) {
            if (!array_key_exists($Name, Fields::All) || !$this->IsFieldEnabled($Name)) {
                continue; // unbekannte Variablen ignorieren
            }
            $Value = $this->ConvertField($Name, $Text);
            if ($Value === null) {
                continue; // kein auswertbarer Wert: Variable unverändert lassen
            }
            $Ident = Fields::All[$Name][0];
            if ($this->FindIDForIdent($Ident) == 0) {
                $this->MaintainField($Name, true);
            }
            $this->SetValue($Ident, $Value);
            if (is_float($Value) || is_int($Value)) {
                $Sample[$Ident] = (float) $Value;
            }
        }
        // Gemessene Wirkleistung, sonst berechnet aus Auslastung und Nennleistung (ups.realpower.nominal oder Eigenschaft)
        if (is_numeric($Data[Fields::RealPower] ?? null)) {
            $this->SetPowerDelivered(true);
            $Power = $this->WritePowerValue(round((float) $Data[Fields::RealPower], 1));
        } else {
            $Power = $this->WritePower(
                is_numeric($Data['ups.load'] ?? null) ? (float) $Data['ups.load'] : null,
                is_numeric($Data['ups.realpower.nominal'] ?? null) ? (float) $Data['ups.realpower.nominal'] : null
            );
        }
        if ($Power !== null) {
            $Sample[Variable::Power] = $Power;
        }
        $this->AddSample($Sample);
    }

    /**
     * Wandelt den Text eines Werts in den Wert der Statusvariable.
     *
     * @param string $Name Name laut NUT.
     * @param string $Text Wert als Text.
     *
     * @return float|int|string|null Der Wert, null wenn er nicht auswertbar ist.
     */
    private function ConvertField(string $Name, string $Text): mixed
    {
        $Kind = Fields::All[$Name][2];
        $Text = trim($Text);
        if (array_key_exists($Kind, Kind::Float)) {
            return is_numeric($Text) ? (float) $Text * (Fields::All[$Name][4] ?? 1) : null;
        }
        if (array_key_exists($Kind, Kind::Integer) || ($Kind == Kind::Duration)) {
            return is_numeric($Text) ? (int) round((float) $Text) : null;
        }
        return $Text;
    }

    /**
     * Prüft, ob die Gruppe einer Variable angezeigt wird.
     *
     * @param string $Name Name laut NUT.
     *
     * @return bool true wenn die Statusvariable geführt wird.
     */
    private function IsFieldEnabled(string $Name): bool
    {
        $Group = Fields::All[$Name][1];
        if ($Group == Group::Measurement) {
            return true;
        }
        return $this->ReadPropertyBoolean(Group::Properties[$Group]);
    }

    /**
     * Legt die Statusvariable eines Werts an, aktualisiert ihre Darstellung oder entfernt sie.
     *
     * @param string $Name Name laut NUT.
     * @param bool   $Keep false entfernt die Variable.
     */
    private function MaintainField(string $Name, bool $Keep): void
    {
        [$Ident, , $Kind, $Caption] = Fields::All[$Name];
        $Position = Variable::FirstFieldPosition + array_search($Name, array_keys(Fields::All));
        if ($Position >= Variable::PowerPosition) {
            $Position++; // Platz für die Leistung hinter der Auslastung
        }
        $this->MaintainKindVariable($Ident, $Caption, $Kind, $Position, $Keep, $this->GetFieldTexts($Name));
    }
}
