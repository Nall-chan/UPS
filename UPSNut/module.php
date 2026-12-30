<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/libs/UpsBase.php';
require_once dirname(__DIR__) . '/libs/NutLib.php';

use UPS\Kind;
use UPS\ModuleState;
use UPS\NUT\Client;
use UPS\NUT\Commands;
use UPS\NUT\ConnectException;
use UPS\NUT\Fields;
use UPS\NUT\Group;
use UPS\NUT\IncompleteException;
use UPS\NUT\Property;
use UPS\NUT\ServerException;
use UPS\NUT\Status;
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
 * @version       1.01
 */

/**
 * UPSNut ist die Klasse für das Symcon-Modul 'UPS NUT'.
 * Liest den Zustand einer USV über den Netzwerkdienst (upsd) der Network UPS Tools und sendet Kommandos an die USV,
 * wenn ein Benutzer des NUT-Servers eingetragen ist.
 *
 * @property array $UpsCommands   Kommandos, die die USV laut NUT-Server versteht.
 * @property bool  $CommandsRead  true sobald die Kommandos einmal gelesen wurden.
 * @property string $CommandsUps  Kennung der USV, zu der die Kommandos gehören (siehe GetUpsKey).
 * @property array $Switchable    Ident der Schalter (Piepser, Ausgänge) => true wenn die Variable eine Aktion hat.
 */
class UPSNut extends UPSBase
{
    /** Wörter aus `ups.status` je Zustand. */
    private const StateWords = [
        Variable::Online         => Status::Online,
        Variable::OnBattery      => Status::OnBattery,
        Variable::BatteryLow     => Status::BatteryLow,
        Variable::ReplaceBattery => Status::ReplaceBattery,
        Variable::Overload       => Status::Overload
    ];

    /** Kommandos, die die Kachel anbietet: Kommando => [Beschriftung, Sicherheitsabfrage]. */
    private const TileCommands = [
        Commands::TestQuick  => ['Start self test', 'Start the self test of the UPS?'],
        Commands::TestStart  => ['Start self test', 'Start the self test of the UPS?'],
        Commands::BeeperMute => ['Mute beeper', 'Mute the beeper of the UPS?']
    ];

    /** Zeitlimit in Sekunden für das Lesen der USVs beim Öffnen des Formulars. */
    private const FormTimeout = 2;

    /**
     * Interne Funktion des SDK.
     */
    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyString(Property::UpsName, '');
        $this->RegisterPropertyString(Property::User, '');
        $this->RegisterPropertyString(Property::Password, '');
        $this->RegisterPropertyBoolean(Property::ShowDriverInfo, false);
        $this->RegisterPropertyBoolean(Property::AllowCritical, false);
        $this->UpsCommands = [];
        $this->CommandsRead = false;
        $this->CommandsUps = '';
        $this->Switchable = [];
    }

    /**
     * Interne Funktion des SDK.
     */
    public function ApplyChanges(): void
    {
        // Kommandos und Aktionen der Schalter richten sich nach der Konfiguration und werden neu ermittelt.
        $this->UpsCommands = [];
        $this->CommandsRead = false;
        $this->CommandsUps = '';
        $this->Switchable = [];
        parent::ApplyChanges();
    }

    /**
     * Symcon-Instanz-Funktion 'NUT_StartBatteryTest'.
     * Startet den Selbsttest der USV.
     *
     * @param bool $Deep true für den ausführlichen Test (entlädt den Akku), false für den kurzen.
     *
     * @return bool true wenn der NUT-Server das Kommando angenommen hat.
     */
    public function StartBatteryTest(bool $Deep): bool
    {
        $Command = $Deep ? Commands::TestDeep : Commands::TestQuick;
        // USVs ohne die beiden Varianten kennen nur den einfachen Start
        if (!$Deep && $this->CommandsRead && !in_array($Command, $this->UpsCommands) && in_array(Commands::TestStart, $this->UpsCommands)) {
            $Command = Commands::TestStart;
        }
        return $this->RunCommand($Command, '', false);
    }

    /**
     * Symcon-Instanz-Funktion 'NUT_StopBatteryTest'.
     * Bricht den laufenden Selbsttest der USV ab.
     *
     * @return bool true wenn der NUT-Server das Kommando angenommen hat.
     */
    public function StopBatteryTest(): bool
    {
        return $this->RunCommand(Commands::TestStop, '', false);
    }

    /**
     * Symcon-Instanz-Funktion 'NUT_SetBeeper'.
     * Schaltet den Piepser der USV dauerhaft ein oder aus.
     *
     * @param bool $Enabled true = ein.
     *
     * @return bool true wenn der NUT-Server das Kommando angenommen hat.
     */
    public function SetBeeper(bool $Enabled): bool
    {
        if (!$this->RunCommand($Enabled ? Commands::BeeperEnable : Commands::BeeperDisable, '', false)) {
            return false;
        }
        if ($this->FindIDForIdent(Fields::Beeper) > 0) {
            $this->SetValue(Fields::Beeper, $Enabled);
        }
        return true;
    }

    /**
     * Symcon-Instanz-Funktion 'NUT_MuteBeeper'.
     * Schaltet den Piepser der USV für den aktuellen Alarm stumm.
     *
     * @return bool true wenn der NUT-Server das Kommando angenommen hat.
     */
    public function MuteBeeper(): bool
    {
        return $this->RunCommand(Commands::BeeperMute, '', false);
    }

    /**
     * Symcon-Instanz-Funktion 'NUT_SwitchOutlet'.
     * Schaltet einen Ausgang der USV.
     *
     * @param int  $Outlet Nummer des Ausgangs (ab 1).
     * @param bool $State  true = ein.
     *
     * @return bool true wenn der NUT-Server das Kommando angenommen hat.
     */
    public function SwitchOutlet(int $Outlet, bool $State): bool
    {
        if ($Outlet < 1) {
            echo $this->Translate('Invalid outlet number.') . PHP_EOL;
            return false;
        }
        if (!$this->RunCommand(Commands::Outlet($Outlet, $State), '', false)) {
            return false;
        }
        if ($this->FindIDForIdent(Fields::Outlet . $Outlet) > 0) {
            $this->SetValue(Fields::Outlet . $Outlet, $State);
        }
        return true;
    }

    /**
     * Symcon-Instanz-Funktion 'NUT_SendCommand'.
     * Führt ein beliebiges Kommando (INSTCMD) der USV aus. Kommandos, die die Versorgung der angeschlossenen Geräte
     * gefährden (z. B. `load.off`, `shutdown.return`), müssen in der Konfiguration freigegeben sein.
     *
     * @param string $Command   Name des Kommandos laut NUT, z. B. `test.battery.start.quick`.
     * @param string $Parameter Parameter des Kommandos, leer für keinen.
     *
     * @return bool true wenn der NUT-Server das Kommando angenommen hat.
     */
    public function SendCommand(string $Command, string $Parameter): bool
    {
        return $this->RunCommand(trim($Command), $Parameter, $this->ReadPropertyBoolean(Property::AllowCritical));
    }

    protected function GetPrefix(): string
    {
        return 'NUT';
    }

    protected function GetStatusTexts(): array
    {
        return Status::Texts;
    }

    protected function GetDefaultPort(): int
    {
        return Client::DefaultPort;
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
            ModuleState::NotReachable     => 'NUT server not reachable',
            ModuleState::IncompleteAnswer => 'Incomplete answer from NUT server',
            ModuleState::UnknownUps       => 'UPS not found on the NUT server'
        ];
    }

    protected function GetSummaryText(string $Host): string
    {
        $Name = trim($this->ReadPropertyString(Property::UpsName));
        return (($Name == '') ? '' : $Name . '@') . parent::GetSummaryText($Host);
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
            if ($Ident == Fields::Roles[UPS\Role::Load]) {
                $Result[Variable::Power] = [Kind::Watt, 'Power'];
            }
        }
        return $Result;
    }

    /**
     * Kommandos für die Kachel: nur mit Benutzer und nur, was die USV versteht.
     *
     * @return array<int, array{id: string, name: string, confirm: string}>
     */
    protected function GetTileControls(): array
    {
        $Controls = [];
        if (!$this->CanControl()) {
            return $Controls;
        }
        foreach (self::TileCommands as $Command => [$Name, $Confirm]) {
            if (in_array($Command, $this->UpsCommands) && !in_array($Name, array_column($Controls, 'name'))) {
                $Controls[] = ['id' => $Command, 'name' => $Name, 'confirm' => $Confirm];
            }
        }
        return $Controls;
    }

    protected function GetModuleTileTexts(): array
    {
        return array_merge(array_column(self::TileCommands, 0), array_column(self::TileCommands, 1));
    }

    /**
     * Variablen entstehen erst, wenn der NUT-Server den Wert liefert.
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
     * Füllt die Auswahl der USV mit den USVs des NUT-Servers.
     *
     * @param array $Form Formular.
     *
     * @return array Formular.
     */
    protected function ExtendForm(array $Form): array
    {
        $Current = trim($this->ReadPropertyString(Property::UpsName));
        $Options = [['caption' => 'Automatic (first UPS of the server)', 'value' => '']];
        foreach ($this->ReadUpsList() as $Name => $Description) {
            $Options[] = ['caption' => $Name . (($Description == '') ? '' : ' (' . $Description . ')'), 'value' => (string) $Name];
        }
        if (!in_array($Current, array_column($Options, 'value'), true)) {
            $Options[] = ['caption' => $Current, 'value' => $Current];
        }
        $Form['elements'] = $this->SetFormField($Form['elements'], Property::UpsName, 'options', $Options);
        return $Form;
    }

    /**
     * Schalter (Piepser, Ausgänge) und die Kommandos der Kachel.
     *
     * @param string $Ident Ident der Statusvariable bzw. Name der Aktion.
     * @param mixed  $Value Wert.
     *
     * @return bool false wenn die Aktion unbekannt ist.
     */
    protected function HandleAction(string $Ident, mixed $Value): bool
    {
        if ($Ident == self::TileCommand) {
            // Die Kachel löst nur unkritische Kommandos aus. Die Meldung erscheint als Hinweis in der Kachel.
            ob_start();
            try {
                $this->RunCommand((string) $Value, '', false);
            } finally {
                $Message = trim((string) ob_get_clean());
            }
            if ($Message != '') {
                $this->PushTileNotice($Message);
            }
            return true;
        }
        if ($Ident == Fields::Beeper) {
            $this->SetBeeper((bool) $Value);
            return true;
        }
        if (preg_match('/^' . Fields::Outlet . '([1-9][0-9]*)$/', $Ident, $Match) === 1) {
            $this->SwitchOutlet((int) $Match[1], (bool) $Value);
            return true;
        }
        return false;
    }

    /**
     * Fragt den NUT-Server ab, setzt den Status der Instanz und schreibt die Werte in die Statusvariablen.
     *
     * @return bool true wenn der NUT-Server vollständig geantwortet hat.
     */
    protected function QueryState(): bool
    {
        $Host = trim($this->ReadPropertyString(Property::Host));
        if ($Host == '') {
            echo $this->Translate('No host configured.') . PHP_EOL;
            return false;
        }
        $Client = new Client($Host, $this->ReadPropertyInteger(Property::Port), $this->GetTimeout());
        try {
            $Ups = $this->ResolveUps($Client);
            if ($Ups === null) {
                $this->SetStatus(ModuleState::UnknownUps);
                echo $this->Translate('UPS not found on the NUT server') . '.' . PHP_EOL;
                return false;
            }
            $Data = $Client->GetVariables($Ups);
            $Key = $this->GetUpsKey($Ups, $Data);
            if (!$this->CommandsRead || ($this->CommandsUps !== $Key)) {
                $this->ReadCommands($Client, $Ups, $Key);
            }
        } catch (ConnectException $Exception) {
            // Messwerte und Zustände bleiben stehen, den Fehler zeigen Instanzstatus, STATUS und „Verbindung zur USV“
            $this->SendDebug('Connect failed', $Exception->getMessage(), 0);
            $this->SetStatus(ModuleState::NotReachable);
            echo $this->Translate('NUT server not reachable') . ': ' . $Exception->getMessage() . PHP_EOL;
            return false;
        } catch (IncompleteException $Exception) {
            $this->SendDebug('Incomplete', $Exception->getMessage(), 0);
            $this->SetStatus(ModuleState::IncompleteAnswer);
            echo $this->Translate('Incomplete answer from NUT server.') . PHP_EOL;
            return false;
        } catch (ServerException $Exception) {
            return $this->HandleQueryError($Exception->getMessage());
        } finally {
            $Client->Close();
        }
        $this->SendDebug('Variables', json_encode($Data), 0);
        $this->SetStatus(ModuleState::Active);
        $this->LastUpdate = time();
        $StatusText = isset($Data[Fields::UpsStatus]) ? trim($Data[Fields::UpsStatus]) : null;
        $this->WriteUpsConnection(false, '', 'The NUT server has current data from the UPS again.', $StatusText);
        $this->WriteData($Data);
        return true;
    }

    /**
     * Wertet eine Fehlermeldung des NUT-Servers bei der Abfrage aus.
     *
     * @param string $Code Kennung der Meldung.
     *
     * @return bool true wenn der Server erreichbar ist und nur die Daten der USV fehlen.
     */
    private function HandleQueryError(string $Code): bool
    {
        $this->SendDebug('Server error', $Code, 0);
        if (in_array($Code, ServerException::NoData)) {
            // Der Server antwortet, sein Treiber hat aber keine aktuellen Daten der USV: Messwerte und Zustände bleiben stehen.
            $this->SetStatus(ModuleState::Active);
            $this->WriteUpsConnection(true, 'The NUT server has no current data from the UPS.', '', null);
            return true;
        }
        if ($Code == ServerException::UnknownUps) {
            $this->SetStatus(ModuleState::UnknownUps);
            echo $this->Translate('UPS not found on the NUT server') . '.' . PHP_EOL;
            return false;
        }
        $this->SetStatus(ModuleState::IncompleteAnswer);
        echo $this->Translate('The NUT server reports an error') . ': ' . $Code . PHP_EOL;
        return false;
    }

    /**
     * Name der USV: der konfigurierte, sonst die erste USV des Servers.
     *
     * @param Client $Client Verbindung zum NUT-Server.
     *
     * @return string|null Name, null wenn der Server keine USV kennt.
     */
    private function ResolveUps(Client $Client): ?string
    {
        $Name = trim($this->ReadPropertyString(Property::UpsName));
        if ($Name != '') {
            return $Name;
        }
        $Name = array_key_first($Client->GetUpsList());
        return ($Name === null) ? null : (string) $Name;
    }

    /**
     * Kennung der USV. Ändert sie sich, antwortet eine andere USV: unter anderem Namen (automatische Auswahl)
     * oder nach einem Austausch unter demselben.
     *
     * @param string                $Ups  Name der USV.
     * @param array<string, string> $Data Variable des NUT-Servers => Wert als Text.
     *
     * @return string Kennung.
     */
    private function GetUpsKey(string $Ups, array $Data): string
    {
        return (string) json_encode(
            [$Ups, $Data['ups.mfr'] ?? '', $Data['ups.model'] ?? '', $Data['ups.serial'] ?? ''],
            JSON_INVALID_UTF8_SUBSTITUTE
        );
    }

    /**
     * Liest die Kommandos der USV. Optionale Zusatzabfrage, Fehler erscheinen nur im Debug.
     * Die bisherigen gelten dann nicht mehr, sie können zu einer anderen USV gehören.
     *
     * @param Client $Client Verbindung zum NUT-Server.
     * @param string $Ups    Name der USV.
     * @param string $Key    Kennung der USV (siehe GetUpsKey).
     */
    private function ReadCommands(Client $Client, string $Ups, string $Key): void
    {
        $this->UpsCommands = [];
        $this->CommandsRead = false;
        try {
            $this->UpsCommands = $Client->GetCommands($Ups);
            $this->CommandsUps = $Key;
            $this->CommandsRead = true;
            $this->SendDebug('Commands', implode(', ', $this->UpsCommands), 0);
        } catch (ServerException $Exception) {
            $this->SendDebug('Commands failed', $Exception->getMessage(), 0);
        }
    }

    /**
     * Liest die USVs des Servers für das Formular. Fehler werden nicht gemeldet, die Auswahl bleibt dann leer.
     *
     * @return array<string, string> Name => Beschreibung.
     */
    private function ReadUpsList(): array
    {
        $Host = trim($this->ReadPropertyString(Property::Host));
        if (($Host == '') || (IPS_GetKernelRunlevel() != KR_READY)) {
            return [];
        }
        $Client = new Client($Host, $this->ReadPropertyInteger(Property::Port), self::FormTimeout);
        try {
            return $Client->GetUpsList();
        } catch (\RuntimeException $Exception) {
            $this->SendDebug('UPS list failed', $Exception->getMessage(), 0);
            return [];
        } finally {
            $Client->Close();
        }
    }

    /**
     * Schreibt die Variablen einer vollständigen Antwort in die Statusvariablen.
     *
     * @param array<string, string> $Data Variable des NUT-Servers => Wert als Text.
     */
    private function WriteData(array $Data): void
    {
        if (isset($Data[Fields::UpsStatus])) {
            $StatusText = $Data[Fields::UpsStatus];
            $this->WriteStates(array_map(fn (string $Word): bool => Status::Has($StatusText, $Word), self::StateWords));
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
        $this->WriteSwitches($Data);
    }

    /**
     * Schreibt die Schalter: den Piepser und die Ausgänge der USV.
     * Eine Aktion haben sie nur, wenn ein Benutzer eingetragen ist und die USV die Kommandos versteht.
     *
     * @param array<string, string> $Data Variable des NUT-Servers => Wert als Text.
     */
    private function WriteSwitches(array $Data): void
    {
        if (isset($Data[Fields::BeeperStatus])) {
            $Action = $this->HasCommands(Commands::BeeperEnable, Commands::BeeperDisable);
            $this->MaintainSwitch(Fields::Beeper, 'Beeper', Fields::BeeperPosition, $Action);
            $this->SetValue(Fields::Beeper, strtolower(trim($Data[Fields::BeeperStatus])) == 'enabled');
        }
        foreach ($Data as $Name => $Text) {
            if (preg_match('/^outlet\.([1-9][0-9]*)\.status$/', (string) $Name, $Match) !== 1) {
                continue;
            }
            $Outlet = (int) $Match[1];
            $Switchable = in_array(strtolower(trim($Data['outlet.' . $Outlet . '.switchable'] ?? 'yes')), ['yes', '1', 'true']);
            $Action = $Switchable && $this->HasCommands(Commands::Outlet($Outlet, true), Commands::Outlet($Outlet, false));
            $Caption = trim($Data['outlet.' . $Outlet . '.desc'] ?? '');
            $this->MaintainSwitch(
                Fields::Outlet . $Outlet,
                ($Caption == '') ? $this->Translate('Outlet') . ' ' . $Outlet : $Caption,
                Fields::OutletPosition + $Outlet,
                $Action,
                false
            );
            $this->SetValue(Fields::Outlet . $Outlet, strtolower(trim($Text)) == 'on');
        }
    }

    /**
     * Legt einen Schalter an bzw. stellt Darstellung und Aktion um, wenn sich die Bedienbarkeit ändert.
     * Ohne Aktion ist er eine Wertanzeige, weil die Darstellung Schalter eine Aktion voraussetzt.
     *
     * @param string $Ident     Ident der Variable.
     * @param string $Name      Name der Variable.
     * @param int    $Position  Position der Variable.
     * @param bool   $Action    true wenn die Variable bedienbar ist.
     * @param bool   $Translate false wenn der Name schon übersetzt ist bzw. von der USV stammt.
     */
    private function MaintainSwitch(string $Ident, string $Name, int $Position, bool $Action, bool $Translate = true): void
    {
        $Switchable = $this->Switchable;
        if (($this->FindIDForIdent($Ident) > 0) && (($Switchable[$Ident] ?? null) === $Action)) {
            return;
        }
        $Presentation = $Action
            ? ['PRESENTATION' => VARIABLE_PRESENTATION_SWITCH, 'USAGE_TYPE' => 0]
            : $this->StatePresentation('On', 'Off', null, -1);
        $this->MaintainVariable($Ident, $Translate ? $this->Translate($Name) : $Name, VARIABLETYPE_BOOLEAN, $Presentation, $Position, true);
        if ($Action) {
            $this->EnableAction($Ident);
        } else {
            $this->DisableAction($Ident);
        }
        $Switchable[$Ident] = $Action;
        $this->Switchable = $Switchable;
    }

    /**
     * Prüft, ob die Instanz steuern darf und die USV alle genannten Kommandos versteht.
     *
     * @param string ...$Commands Namen der Kommandos.
     *
     * @return bool true wenn alle Kommandos ausführbar sind.
     */
    private function HasCommands(string ...$Commands): bool
    {
        return $this->CanControl() && (count(array_diff($Commands, $this->UpsCommands)) == 0);
    }

    /**
     * Steuern setzt einen Benutzer des NUT-Servers voraus.
     *
     * @return bool true wenn ein Benutzer eingetragen ist.
     */
    private function CanControl(): bool
    {
        return trim($this->ReadPropertyString(Property::User)) != '';
    }

    /**
     * Führt ein Kommando an der USV aus und meldet Fehler an den Aufrufer.
     *
     * @param string $Command       Name des Kommandos.
     * @param string $Parameter     Parameter des Kommandos, leer für keinen.
     * @param bool   $AllowCritical true wenn auch kritische Kommandos erlaubt sind.
     *
     * @return bool true wenn der NUT-Server das Kommando angenommen hat.
     */
    private function RunCommand(string $Command, string $Parameter, bool $AllowCritical): bool
    {
        $Host = trim($this->ReadPropertyString(Property::Host));
        if ($Host == '') {
            echo $this->Translate('No host configured.') . PHP_EOL;
            return false;
        }
        if (!$this->CanControl()) {
            echo $this->Translate('No user configured. Commands need a user of the NUT server.') . PHP_EOL;
            return false;
        }
        if (!Client::IsName($Command)) {
            echo $this->Translate('Invalid command.') . PHP_EOL;
            return false;
        }
        if (!Commands::IsHarmless($Command) && !$AllowCritical) {
            echo $this->Translate('This command is locked. Critical commands must be enabled in the configuration and are only available as instance function.') . PHP_EOL;
            return false;
        }
        if ($this->CommandsRead && !in_array($Command, $this->UpsCommands)) {
            echo $this->Translate('The UPS does not support this command') . ': ' . $Command . PHP_EOL;
            return false;
        }
        $Client = new Client($Host, $this->ReadPropertyInteger(Property::Port), $this->GetTimeout());
        try {
            $Ups = $this->ResolveUps($Client);
            if ($Ups === null) {
                echo $this->Translate('UPS not found on the NUT server') . '.' . PHP_EOL;
                return false;
            }
            $Client->Login(trim($this->ReadPropertyString(Property::User)), $this->ReadPropertyString(Property::Password));
            $Client->InstantCommand($Ups, $Command, $Parameter);
        } catch (ConnectException $Exception) {
            echo $this->Translate('NUT server not reachable') . ': ' . $Exception->getMessage() . PHP_EOL;
            return false;
        } catch (IncompleteException $Exception) {
            echo $this->Translate('Incomplete answer from NUT server.') . PHP_EOL;
            return false;
        } catch (ServerException $Exception) {
            $Code = $Exception->getMessage();
            if (in_array($Code, ServerException::Login)) {
                echo $this->Translate('The NUT server rejects the login or the user lacks the permission for this command.') . PHP_EOL;
            } elseif ($Code == ServerException::CmdNotSupported) {
                echo $this->Translate('The UPS does not support this command') . ': ' . $Command . PHP_EOL;
            } else {
                echo $this->Translate('The NUT server reports an error') . ': ' . $Code . PHP_EOL;
            }
            return false;
        } finally {
            $Client->Close();
        }
        $this->SendDebug('Command', $Command . (($Parameter == '') ? '' : ' ' . $Parameter), 0);
        return true;
    }

    /**
     * Wandelt den Text einer Variable des NUT-Servers in den Wert der Statusvariable.
     *
     * @param string $Name Variable des NUT-Servers.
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
     * @param string $Name Variable des NUT-Servers.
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
     * Legt die Statusvariable einer Variable des NUT-Servers an, aktualisiert ihre Darstellung oder entfernt sie.
     *
     * @param string $Name Variable des NUT-Servers.
     * @param bool   $Keep false entfernt die Variable.
     */
    private function MaintainField(string $Name, bool $Keep): void
    {
        [$Ident, , $Kind, $Caption] = Fields::All[$Name];
        $Position = Variable::FirstFieldPosition + array_search($Name, array_keys(Fields::All));
        if ($Position >= Variable::PowerPosition) {
            $Position++; // Platz für die Leistung hinter der Auslastung
        }
        $this->MaintainKindVariable($Ident, $Caption, $Kind, $Position, $Keep);
    }
}

/* @} */
