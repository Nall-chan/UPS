<?php

declare(strict_types=1);

/**
 * @package       UPS
 * @file          UpsBase.php
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 * @version       1.03
 */
eval('declare(strict_types=1);namespace UPS {?>' . file_get_contents(__DIR__ . '/helper/DebugHelper.php') . '}');
eval('declare(strict_types=1);namespace UPS {?>' . file_get_contents(__DIR__ . '/helper/BufferHelper.php') . '}');
eval('declare(strict_types=1);namespace UPS {?>' . file_get_contents(__DIR__ . '/helper/ReplicationHelper.php') . '}');
eval('declare(strict_types=1);namespace UPS {?>' . file_get_contents(__DIR__ . '/helper/VariableHelper.php') . '}');
require_once __DIR__ . '/UpsLib.php';
require_once __DIR__ . '/History.php';
require_once __DIR__ . '/Tile.php';

use UPS\History;
use UPS\Kind;
use UPS\ModuleState;
use UPS\Property;
use UPS\Timer;
use UPS\Variable;

/**
 * Gemeinsame Basis der Module dieser Library: Zustände der USV als Statusvariablen, zyklische Abfrage,
 * Kachel mit Verlaufsdaten und das Einschalten der Archivierung über das Formular.
 * Das Protokoll (apcupsd, NUT, SNMP) setzt das jeweilige Modul in `QueryState()` um.
 *
 * @property bool  $UpsLost    true solange der Dienst keine Verbindung zur USV hat oder veraltete Daten liefert.
 * @property array $Samples    Messwerte der letzten zwei Stunden für die Graphen der Kachel (siehe History::Add).
 * @property int   $LastUpdate Zeitpunkt der letzten vollständigen Antwort des Dienstes (Unix), 0 = noch keine.
 * @property bool|null $PowerDelivered true wenn der Dienst Leistung oder Nennleistung liefert, null = noch nicht bekannt.
 *
 * @method bool SendDebug(string $Message, mixed $Data, int $Format)
 * @method int FindIDForIdent(string $Ident)
 */
abstract class UPSBase extends IPSModuleStrict
{
    use \UPS\DebugHelper;
    use \UPS\BufferHelper;
    use \UPS\ReplicationStandby;
    use \UPS\VariableHelper;
    use \UPS\Tile;

    /** Aktionen der Kachel. */
    protected const TileReload = 'TileReload';
    protected const TileRefresh = 'TileRefresh';
    protected const TileHistory = 'TileHistory';

    /** Aktion der Kachel: Kommando an die USV (nur Module, die steuern können). */
    protected const TileCommand = 'TileCommand';

    /** Aktion des Formulars: Archivierung der gewählten Messwerte einschalten. */
    protected const EnableArchiving = 'EnableArchiving';

    /** Name der Schaltfläche im Formular, deren Popup die Messwerte zur Auswahl stellt. */
    protected const ArchiveButton = 'ArchiveButton';

    /** Name des Panels „Experteneinstellungen“ im Formular. */
    protected const ExpertPanel = 'ExpertPanel';

    /** Präfix der Haken im Popup, gefolgt vom Ident der Statusvariable. */
    protected const ArchiveCheckBox = 'Archive_';

    /** Farbe für Alarmzustände in der Wertanzeige. */
    protected const ColorAlarm = 0xFF0000;

    /** Farbe für Warnzustände in der Wertanzeige. */
    protected const ColorWarning = 0xFF8000;

    /** Farbe für den Normalzustand in der Wertanzeige (Standardgrün der Wertanzeige von Symcon). */
    protected const ColorOk = 0x19D400;

    /** Modul-ID der Archivsteuerung (Verlaufsdaten der Kachel). */
    private const ArchiveControlGuid = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';

    /**
     * Zustände der Kachel nach Dringlichkeit: [Ident, Wert bei dem der Zustand gilt, Text, Rolle (Farbe)].
     * Der erste zutreffende ist der Zustand der USV, die übrigen erscheinen als Kennzeichen.
     */
    private const TileStates = [
        [Variable::UpsConnection, false, 'Connection to UPS disturbed', 'error'],
        [Variable::BatteryLow, true, 'Battery low', 'error'],
        [Variable::Overload, true, 'Overload', 'error'],
        [Variable::OnBattery, true, 'On battery', 'warning'],
        [Variable::ReplaceBattery, true, 'Replace battery', 'warning'],
        [Variable::Online, true, 'On mains', 'ok']
    ];

    /** Texte des Kachel-Skripts (libs/tile/ups.js). */
    private const TileTexts = [
        '2 hours', '2 days', '30 days', '365 days', 'Loading', 'No data', 'Not archived', 'No measurement selected',
        'Last event', 'Updated', 'Chart', 'Measurements', 'Inactive', 'Standby'
    ];

    /**
     * Zustände der USV: Ident => [Name, Text bei true, Text bei false, Wert mit Farbe, Farbe].
     */
    private const States = [
        Variable::Online         => ['On mains', 'Yes', 'No', null, -1],
        Variable::OnBattery      => ['On battery', 'Yes', 'No', true, self::ColorWarning],
        Variable::BatteryLow     => ['Battery low', 'Yes', 'No', true, self::ColorAlarm],
        Variable::ReplaceBattery => ['Replace battery', 'Yes', 'No', true, self::ColorAlarm],
        Variable::Overload       => ['Overload', 'Yes', 'No', true, self::ColorAlarm]
    ];

    /** Farben der Statusvariable „Status“ nach Dringlichkeit: Text => Farbe. Der erste zutreffende Text bestimmt die Farbe. */
    private const StatusColors = [
        'No connection to the UPS' => self::ColorAlarm,
        'Battery low'              => self::ColorAlarm,
        'Replace battery'          => self::ColorAlarm,
        'Overload'                 => self::ColorAlarm,
        'On battery'               => self::ColorWarning
    ];

    /** Farben fester Texte (TextPresentation), alle übrigen Texte haben keine Farbe */
    private const TextColors = [
        'Failed'                           => self::ColorAlarm,
        'Failed, battery capacity too low' => self::ColorAlarm,
        'Passed with warning'              => self::ColorWarning
    ];

    /** Grün ist die Statusvariable „Status“ nur, wenn sie ausschließlich diese Texte zeigt. */
    private const StatusOk = ['On mains', 'Battery is charging'];

    /**
     * Interne Funktion des SDK.
     * Registriert die Eigenschaften, die alle Module haben, den Timer und die Buffer.
     */
    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyString(Property::Host, '');
        $this->RegisterPropertyInteger(Property::Port, $this->GetDefaultPort());
        $this->RegisterPropertyInteger(Property::Interval, 30);
        $this->RegisterPropertyInteger(Property::Timeout, 5);
        $this->RegisterPropertyInteger(Property::NominalPower, 0);
        $this->RegisterPropertyBoolean(Property::ShowDeviceInfo, true);
        $this->RegisterPropertyBoolean(Property::ShowSettings, false);
        $this->RegisterTimer(Timer::RequestState, 0, $this->GetPrefix() . '_RequestState($_IPS[\'TARGET\']);');
        $this->UpsLost = false;
        $this->PowerDelivered = null;
        $this->Samples = History::EmptyBuffer;
        $this->LastUpdate = 0;
    }

    /**
     * Interne Funktion des SDK.
     */
    public function ApplyChanges(): void
    {
        $this->SetTimerInterval(Timer::RequestState, 0);
        parent::ApplyChanges();
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        $this->RegisterTile();
        $this->UpsLost = false;
        $this->PowerDelivered = null;
        // Die Messwerte für die Graphen bleiben beim Übernehmen der Konfiguration erhalten.
        if (!is_array($this->Samples)) {
            $this->Samples = History::EmptyBuffer;
        }
        if (!is_int($this->LastUpdate)) {
            $this->LastUpdate = 0;
        }

        // Zustände sind feste Variablen
        $this->RegisterVariableString(Variable::Status, $this->Translate('Status'), $this->StatusPresentation(), 1);
        $Position = 2;
        foreach (self::States as $Ident => $State) {
            $this->RegisterVariableBoolean($Ident, $this->Translate($State[0]), $this->StatePresentation($State[1], $State[2], $State[3], $State[4]), $Position++);
        }
        $this->RegisterVariableBoolean(
            Variable::UpsConnection,
            $this->Translate('Connection to UPS'),
            $this->StatePresentation('OK', 'Disturbed', false, self::ColorAlarm),
            $Position
        );
        if ($this->FindIDForIdent(Variable::Power) > 0) {
            $this->MaintainPower();
        }
        $this->MaintainVariables();

        $Host = trim($this->ReadPropertyString(Property::Host));
        $this->SetSummary(($Host == '') ? '' : $this->GetSummaryText($Host));
        if ($Host == '') {
            $this->SetStatus(ModuleState::Inactive);
            $this->PushTile();
            return;
        }
        $this->SetTimerInterval(Timer::RequestState, max(0, $this->ReadPropertyInteger(Property::Interval)) * 1000);

        // Während des Kernelstarts noch nicht abfragen, das folgt mit IPS_KERNELSTARTED.
        if (IPS_GetKernelRunlevel() != KR_READY) {
            return;
        }
        $this->StartQuery();
    }

    /**
     * Interne Funktion des SDK.
     * Ergänzt das Formular um die Auswahl der Messwerte, deren Archivierung eingeschaltet werden kann.
     * Die Nennleistung ist gesperrt, wenn der Dienst sie liefert; fehlt sie, sind die Experteneinstellungen aufgeklappt.
     *
     * @return string Formular als JSON.
     */
    public function GetConfigurationForm(): string
    {
        $Form = json_decode((string) file_get_contents($this->GetModuleDir() . '/form.json'), true);
        foreach (array_keys($Form['actions']) as $Index) {
            if (($Form['actions'][$Index]['name'] ?? '') == self::ArchiveButton) {
                $Form['actions'][$Index]['popup'] = $this->GetArchivePopup() + $Form['actions'][$Index]['popup'];
            }
        }
        $Form['elements'] = $this->SetFormField($Form['elements'], Property::NominalPower, 'enabled', $this->PowerDelivered !== true);
        $Form['elements'] = $this->SetFormField($Form['elements'], self::ExpertPanel, 'expanded', $this->PowerDelivered === false);
        return (string) json_encode($this->ExtendForm($Form));
    }

    /**
     * Interne Funktion des SDK.
     * Verarbeitet die Aktionen der Kachel und des Formulars, alles Weitere das Modul in `HandleAction()`.
     *
     * @param string $Ident Name der Aktion.
     * @param mixed  $Value Wert der Aktion.
     */
    public function RequestAction(string $Ident, mixed $Value): void
    {
        switch ($Ident) {
            case self::TileReload:
                $this->PushTile();
                return;
            case self::TileHistory:
                $this->PushHistory((string) $Value);
                return;
            case self::EnableArchiving:
                $this->EnableArchiving((string) $Value);
                return;
            case self::TileRefresh:
                // Die Meldung einer fehlgeschlagenen Abfrage erscheint als Hinweis in der Kachel:
                // Eine Fehlermeldung der Visu läge über der Kachel und wäre dort nicht bedienbar.
                ob_start();
                try {
                    $this->RequestState();
                } finally {
                    $Message = trim((string) ob_get_clean());
                }
                if ($Message != '') {
                    $this->PushTileNotice($Message);
                }
                return;
        }
        if (!$this->HandleAction($Ident, $Value)) {
            echo $this->Translate('Unknown action') . ': ' . $Ident . PHP_EOL;
        }
    }

    /**
     * Interne Funktion des SDK.
     *
     * @param int   $TimeStamp Zeitpunkt der Nachricht.
     * @param int   $SenderID  Absender der Nachricht.
     * @param int   $Message   Nachrichten-ID.
     * @param array $Data      Daten der Nachricht.
     */
    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if (($Message == IPS_KERNELSTARTED) && (trim($this->ReadPropertyString(Property::Host)) != '')) {
            $this->StartQuery();
        }
    }

    /**
     * Symcon-Instanz-Funktion '<Prefix>_RequestState'.
     * Fragt den Dienst sofort ab und schreibt die Werte in die Statusvariablen.
     *
     * @return bool true wenn der Dienst vollständig geantwortet hat, sonst false. Der Zustand der USV steht in den Statusvariablen.
     */
    public function RequestState(): bool
    {
        if (!$this->CheckStandby()) {
            return false;
        }
        $Result = $this->QueryState();
        if (isset($this->GetErrorStates()[$this->GetStatus()])) {
            // Den Grund melden Instanzstatus und Fehlermeldung, hier folgt kein eigener Eintrag im Log.
            $this->SetValue(Variable::Status, Variable::CommLost);
            $this->SetValue(Variable::UpsConnection, false);
        }
        $this->PushTile();
        return $Result;
    }

    /**
     * Prefix der Instanz-Funktionen des Moduls.
     */
    abstract protected function GetPrefix(): string;

    /**
     * Standardport des Dienstes.
     */
    abstract protected function GetDefaultPort(): int;

    /**
     * Ordner des Moduls (mit form.json).
     */
    abstract protected function GetModuleDir(): string;

    /**
     * Übliche Werte der Statusvariable „Status“ mit ihren Texten für die Darstellung.
     *
     * @return array<string, string[]> Wert laut Dienst => englische Texte
     */
    abstract protected function GetStatusTexts(): array;

    /**
     * Fragt den Dienst ab, setzt den Status der Instanz und schreibt die Werte in die Statusvariablen.
     *
     * @return bool true wenn der Dienst vollständig geantwortet hat.
     */
    abstract protected function QueryState(): bool;

    /**
     * Legt die Statusvariablen des Moduls an, aktualisiert ihre Darstellung oder entfernt sie (Aufruf aus ApplyChanges).
     */
    abstract protected function MaintainVariables(): void;

    /**
     * Messwerte für die Kachel, in der Reihenfolge der Anzeige.
     *
     * @return array<string, array{0: string, 1: string}> Ident => [Art (Kind), englischer Name]
     */
    abstract protected function GetMeasurements(): array;

    /**
     * Messwerte, die die Kachel als Graph anbietet.
     *
     * @return array<string, bool> Ident => vorgewählt
     */
    abstract protected function GetSeries(): array;

    /**
     * Messwerte, die das Formular zum Einschalten der Archivierung vorwählt.
     *
     * @return string[] Idents
     */
    abstract protected function GetArchivePreset(): array;

    /**
     * Zuordnung der Rollen der Kachel (UPS\Role) zu den Idents des Moduls.
     *
     * @return array<string, string> Rolle => Ident
     */
    abstract protected function GetTileRoles(): array;

    /**
     * Zustände der Kachel aus dem Fehlerstatus der Instanz.
     *
     * @return array<int, string> Status => englischer Text
     */
    abstract protected function GetErrorStates(): array;

    /**
     * Verarbeitet die Aktionen des Moduls.
     *
     * @param string $Ident Name der Aktion.
     * @param mixed  $Value Wert der Aktion.
     *
     * @return bool false wenn das Modul die Aktion nicht kennt.
     */
    protected function HandleAction(string $Ident, mixed $Value): bool
    {
        return false;
    }

    /**
     * Ergänzt das Formular um die dynamischen Teile des Moduls.
     *
     * @param array $Form Formular.
     *
     * @return array Formular.
     */
    protected function ExtendForm(array $Form): array
    {
        return $Form;
    }

    /**
     * Setzt einen Parameter eines Formularfelds, auch in Zeilen und Panels.
     *
     * @param array  $Items     Elemente des Formulars.
     * @param string $Name      Name des Felds.
     * @param string $Parameter Name des Parameters.
     * @param mixed  $Value     Wert des Parameters.
     *
     * @return array Elemente des Formulars.
     */
    protected function SetFormField(array $Items, string $Name, string $Parameter, mixed $Value): array
    {
        foreach ($Items as $Index => $Item) {
            if (($Item['name'] ?? '') == $Name) {
                $Items[$Index][$Parameter] = $Value;
            }
            if (isset($Item['items'])) {
                $Items[$Index]['items'] = $this->SetFormField($Item['items'], $Name, $Parameter, $Value);
            }
        }
        return $Items;
    }

    /**
     * Merkt sich, ob der Dienst Leistung oder Nennleistung liefert, und passt ein geöffnetes Formular bei einem Wechsel an.
     *
     * @param bool $Delivered true wenn die Eigenschaft Nennleistung nicht gebraucht wird.
     */
    protected function SetPowerDelivered(bool $Delivered): void
    {
        if ($this->PowerDelivered === $Delivered) {
            return;
        }
        $this->PowerDelivered = $Delivered;
        $this->UpdateFormField(Property::NominalPower, 'enabled', !$Delivered);
        if (!$Delivered) {
            $this->UpdateFormField(self::ExpertPanel, 'expanded', true);
        }
    }

    /**
     * Prüft vor jeder Anfrage an den Dienst, ob dieses System senden darf, und meldet dem Aufrufer, wenn nicht.
     *
     * @return bool false auf dem Slave einer Replikation im StandBy.
     */
    protected function CheckStandby(): bool
    {
        if ($this->IsReplicationStandby()) {
            echo $this->Translate('This system is in standby, no request is sent.') . PHP_EOL;
            return false;
        }
        return true;
    }

    /**
     * Zusammenfassung der Instanz.
     *
     * @param string $Host Hostname oder IP-Adresse.
     *
     * @return string Text
     */
    protected function GetSummaryText(string $Host): string
    {
        return $Host . ':' . $this->ReadPropertyInteger(Property::Port);
    }

    /**
     * Kommandos, die die Kachel als Schaltflächen anbietet.
     *
     * @return array<int, array{id: string, name: string, confirm: string}> Kommando, englische Beschriftung und Sicherheitsabfrage
     */
    protected function GetTileControls(): array
    {
        return [];
    }

    /**
     * Weitere englische Texte des Moduls für die Kachel.
     *
     * @return string[] Texte
     */
    protected function GetModuleTileTexts(): array
    {
        return [];
    }

    /**
     * Zeitlimit der Abfrage in Sekunden.
     */
    protected function GetTimeout(): int
    {
        return min(5, max(1, $this->ReadPropertyInteger(Property::Timeout)));
    }

    /**
     * Schreibt die Zustände der USV.
     *
     * @param array<string, bool> $States Ident (Variable::States) => Zustand.
     */
    protected function WriteStates(array $States): void
    {
        foreach (array_keys(self::States) as $Ident) {
            if (isset($States[$Ident])) {
                $this->SetValue($Ident, $States[$Ident]);
            }
        }
    }

    /**
     * Setzt die Variablen „Verbindung zur USV“ und „Status“ und meldet Wechsel der Verbindung im Log.
     *
     * @param bool        $Lost       true wenn der Dienst keine aktuellen Daten der USV hat.
     * @param string      $Reason     Englische Meldung für den Verlust.
     * @param string      $Restored   Englische Meldung für die Rückkehr.
     * @param string|null $StatusText Zustand als Text laut Dienst, null wenn er ihn nicht liefert.
     */
    protected function WriteUpsConnection(bool $Lost, string $Reason, string $Restored, ?string $StatusText): void
    {
        $this->SetValue(Variable::UpsConnection, !$Lost);
        if ($Lost) {
            $StatusText = Variable::CommLost;
        } elseif (($StatusText === null) && ($this->GetValue(Variable::Status) == Variable::CommLost)) {
            $StatusText = ''; // Daten sind wieder da, der Zustand ist aber nicht bekannt
        }
        if ($StatusText !== null) {
            $this->SetValue(Variable::Status, $StatusText);
        }
        if ($Lost && !$this->UpsLost) {
            $this->LogMessage($this->Translate($Reason), KL_WARNING);
        }
        if (!$Lost && $this->UpsLost) {
            $this->LogMessage($this->Translate($Restored), KL_NOTIFY);
        }
        $this->UpsLost = $Lost;
    }

    /**
     * Schreibt die Leistung, berechnet aus Nennleistung und Auslastung.
     *
     * @param float|null $Load    Auslastung in Prozent.
     * @param float|null $Nominal Nennleistung in Watt laut Dienst, null: Eigenschaft der Instanz.
     *
     * @return float|null Die Leistung in Watt, null wenn sie nicht berechnet werden kann.
     */
    protected function WritePower(?float $Load, ?float $Nominal): ?float
    {
        $this->SetPowerDelivered($Nominal !== null);
        if ($Nominal === null) {
            $Nominal = (float) $this->ReadPropertyInteger(Property::NominalPower);
        }
        if (($Load === null) || ($Nominal <= 0)) {
            return null;
        }
        return $this->WritePowerValue(round($Nominal * $Load / 100, 1));
    }

    /**
     * Schreibt die Leistung.
     *
     * @param float $Power Leistung in Watt.
     *
     * @return float Die Leistung.
     */
    protected function WritePowerValue(float $Power): float
    {
        if ($this->FindIDForIdent(Variable::Power) == 0) {
            $this->MaintainPower();
        }
        $this->SetValue(Variable::Power, $Power);
        return $Power;
    }

    /**
     * Ergänzt den Puffer der Graphen um die Messwerte einer Abfrage.
     *
     * @param array<string, float> $Sample Ident => Wert.
     */
    protected function AddSample(array $Sample): void
    {
        $Sample = array_intersect_key($Sample, $this->GetSeries());
        foreach ($Sample as $Ident => $Value) {
            $Sample[$Ident] = round($Value * $this->GetChartFactor((string) $Ident), 3);
        }
        $this->Samples = History::Add($this->Samples, time(), $Sample);
    }

    /**
     * Legt eine Statusvariable passend zur Art des Wertes an, aktualisiert ihre Darstellung oder entfernt sie.
     *
     * @param string $Ident    Ident der Variable.
     * @param string $Name     Englischer Name (wird übersetzt).
     * @param string $Kind     Art des Wertes (Kind).
     * @param int    $Position Position der Variable.
     * @param bool   $Keep     false entfernt die Variable.
     * @param array<string, string> $Texts Nur Text: Wert => englischer Text für die Anzeige. Andere Werte erscheinen unverändert.
     */
    protected function MaintainKindVariable(string $Ident, string $Name, string $Kind, int $Position, bool $Keep, array $Texts = []): void
    {
        if (array_key_exists($Kind, Kind::Float)) {
            $Type = VARIABLETYPE_FLOAT;
            $Presentation = $this->NumberPresentation(Kind::Float[$Kind][0], Kind::Float[$Kind][1]);
        } elseif (array_key_exists($Kind, Kind::Integer)) {
            $Type = VARIABLETYPE_INTEGER;
            $Presentation = $this->NumberPresentation(Kind::Integer[$Kind], 0);
        } elseif ($Kind == Kind::Duration) {
            $Type = VARIABLETYPE_INTEGER;
            $Presentation = $this->DurationPresentation();
        } elseif ($Kind == Kind::Time) {
            $Type = VARIABLETYPE_INTEGER;
            $Presentation = $this->DateTimePresentation();
        } else {
            $Type = VARIABLETYPE_STRING;
            $Presentation = ($Texts === []) ? [] : $this->TextPresentation($Texts);
        }
        $this->MaintainVariable($Ident, $this->Translate($Name), $Type, $Presentation, $Position, $Keep);
    }

    /**
     * Daten der Kachel: Zustand der USV, Kennzeichen, Messwerte und Zeiträume der Graphen.
     *
     * @return array Daten
     */
    protected function GetTileData(): array
    {
        $Status = $this->GetStatus();
        $Errors = $this->GetErrorStates();
        $Flags = [];
        if ($Status == ModuleState::Inactive) {
            $State = ['key' => 'Inactive', 'role' => 'neutral'];
        } elseif ($Status == ModuleState::Standby) {
            $State = ['key' => 'Standby', 'role' => 'neutral'];
        } elseif (isset($Errors[$Status])) {
            // Ohne aktuelle Antwort sind die Zustände der Statusvariablen nicht mehr belegt.
            $State = ['key' => $Errors[$Status], 'role' => 'error'];
        } elseif ($this->LastUpdate == 0) {
            $State = ['key' => 'No data', 'role' => 'neutral'];
        } else {
            foreach (self::TileStates as [$Ident, $Active, $Text, $Role]) {
                if ($this->GetValue($Ident) === $Active) {
                    $Flags[] = ['key' => $Text, 'role' => $Role];
                }
            }
            // Ohne bekannten Zustand der Text des Dienstes (z. B. beim Kalibrieren)
            $State = array_shift($Flags) ?? ['key' => (string) $this->GetValue(Variable::Status), 'role' => 'neutral'];
            $Flags = array_values(array_filter($Flags, fn (array $Flag): bool => $Flag['role'] != 'ok'));
        }

        $Values = [];
        foreach ($this->GetMeasurements() as $Ident => [$Kind, $Name]) {
            $this->AddTileValue($Values, (string) $Ident, $Name, $Kind);
        }

        $Event = null;
        $EventID = $this->FindIDForIdent(Variable::LastEvent);
        $EventTimeID = $this->FindIDForIdent(Variable::LastEventTime);
        if (($EventID > 0) && ($EventTimeID > 0) && ($this->GetValue(Variable::LastEvent) != '')) {
            $Event = ['text' => (string) $this->GetValue(Variable::LastEvent), 'time' => $this->GetFormattedValue($EventTimeID)];
        }

        $Ranges = [];
        foreach (array_keys(History::Ranges) as $Range) {
            $Ranges[] = ['key' => $Range, 'refresh' => History::GetCacheSeconds($Range, $this->ReadPropertyInteger(Property::Interval))];
        }
        return [
            'state'    => $State,
            'flags'    => $Flags,
            'values'   => $Values,
            'roles'    => $this->GetTileRoles(),
            'controls' => $this->GetTileControls(),
            'event'    => $Event,
            'updated'  => $this->LastUpdate,
            'ranges'   => $Ranges
        ];
    }

    /**
     * Englische Texte der Kachel: die des Skripts, die Zustände und die Namen der Messwerte.
     *
     * @return string[] Texte
     */
    protected function GetTileTextKeys(): array
    {
        $Texts = array_merge(
            self::TileTexts,
            array_column(self::TileStates, 2),
            array_values($this->GetErrorStates()),
            array_column($this->GetMeasurements(), 1),
            $this->GetModuleTileTexts()
        );
        return array_values(array_unique($Texts));
    }

    /**
     * Pfad zum Skript der Kachel.
     *
     * @return string Dateiname
     */
    protected function GetTileScriptFile(): string
    {
        return __DIR__ . '/tile/ups.js';
    }

    /**
     * Wertanzeige für Zahlen mit Einheit.
     *
     * @param string $Suffix Einheit mit führendem Leerzeichen.
     * @param int    $Digits Nachkommastellen.
     *
     * @return array Parameter der Darstellung.
     */
    protected function NumberPresentation(string $Suffix, int $Digits): array
    {
        return [
            'PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
            'SUFFIX'       => $Suffix,
            'DIGITS'       => $Digits
        ];
    }

    /**
     * Wertanzeige für einen Zustand (Boolean ohne Aktion) mit Text je Wert und optionaler Farbe für einen der Werte.
     *
     * @param string    $CaptionTrue  Text bei true (wird übersetzt).
     * @param string    $CaptionFalse Text bei false (wird übersetzt).
     * @param bool|null $ColorValue   Wert, der farbig erscheint, null für keinen.
     * @param int       $Color        Farbe für diesen Wert.
     *
     * @return array Parameter der Darstellung.
     */
    protected function StatePresentation(string $CaptionTrue, string $CaptionFalse, ?bool $ColorValue, int $Color): array
    {
        $Options = [];
        foreach ([false => $CaptionFalse, true => $CaptionTrue] as $Value => $Caption) {
            $Colored = ($ColorValue !== null) && ((bool) $Value === $ColorValue);
            $Options[] = [
                'Value'       => (bool) $Value,
                'Caption'     => $this->Translate($Caption),
                'IconActive'  => false,
                'IconValue'   => '',
                'ColorActive' => $Colored,
                'ColorValue'  => $Colored ? $Color : -1
            ];
        }
        return [
            'PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
            'OPTIONS'      => json_encode($Options)
        ];
    }

    /**
     * Wertanzeige für den Zustand als Text: Der Wert bleibt, wie der Dienst ihn liefert, die Anzeige ist übersetzt und farbig.
     * Werte ohne eigenen Eintrag erscheinen unverändert.
     *
     * @return array Parameter der Darstellung.
     */
    protected function StatusPresentation(): array
    {
        $Options = [];
        foreach ($this->GetStatusTexts() + [Variable::CommLost => ['No connection to the UPS']] as $Value => $Texts) {
            $Colors = array_intersect_key(self::StatusColors, array_flip($Texts));
            if (array_diff($Texts, self::StatusOk) === []) {
                $Colors = [self::ColorOk];
            }
            $Options[] = [
                'Value'       => (string) $Value,
                'Caption'     => implode(', ', array_map(fn (string $Text): string => $this->Translate($Text), $Texts)),
                'IconActive'  => false,
                'IconValue'   => '',
                'ColorActive' => $Colors !== [],
                'ColorValue'  => ($Colors === []) ? -1 : reset($Colors)
            ];
        }
        return [
            'PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
            'OPTIONS'      => json_encode($Options)
        ];
    }

    /**
     * Wertanzeige für feste Texte: Der Wert bleibt, die Anzeige ist übersetzt.
     *
     * @param array<string, string> $Texts Wert => englischer Text.
     *
     * @return array Parameter der Darstellung.
     */
    protected function TextPresentation(array $Texts): array
    {
        $Options = [];
        foreach ($Texts as $Value => $Text) {
            $Color = self::TextColors[$Text] ?? -1;
            $Options[] = [
                'Value'       => (string) $Value,
                'Caption'     => $this->Translate($Text),
                'IconActive'  => false,
                'IconValue'   => '',
                'ColorActive' => $Color !== -1,
                'ColorValue'  => $Color
            ];
        }
        return [
            'PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
            'OPTIONS'      => json_encode($Options)
        ];
    }

    /**
     * Darstellung der Zeitpunkte (Datum und Uhrzeit mit Sekunden).
     *
     * @return array Parameter der Darstellung.
     */
    protected function DateTimePresentation(): array
    {
        return [
            'PRESENTATION'    => VARIABLE_PRESENTATION_DATE_TIME,
            'DATE'            => 1,
            'MONTH_TEXT'      => false,
            'DAY_OF_THE_WEEK' => false,
            'TIME'            => 2
        ];
    }

    /**
     * Darstellung einer Dauer in Sekunden als Stunden, Minuten und Sekunden.
     *
     * @return array Parameter der Darstellung.
     */
    protected function DurationPresentation(): array
    {
        return [
            'PRESENTATION'   => VARIABLE_PRESENTATION_DURATION,
            'COUNTDOWN_TYPE' => 0,
            'FORMAT'         => 2,
            'MILLISECONDS'   => false
        ];
    }

    /**
     * Erste Abfrage nach dem Übernehmen der Konfiguration bzw. nach dem Kernelstart.
     * Auf dem Slave einer Replikation im StandBy wird nichts gesendet. Beim Befördern ruft Symcon ApplyChanges
     * für alle Instanzen im Status 106 auf, den Timer führt es bis dahin nicht aus.
     */
    private function StartQuery(): void
    {
        if ($this->IsReplicationStandby()) {
            $this->SetStatus(ModuleState::Standby);
            $this->PushTile();
            return;
        }
        $this->RequestState();
    }

    /**
     * Faktor, mit dem der Wert einer Statusvariable in die Graphen eingeht: Dauern (Sekunden) erscheinen in Minuten.
     *
     * @param string $Ident Ident der Statusvariable.
     *
     * @return float Faktor.
     */
    private function GetChartFactor(string $Ident): float
    {
        return (($this->GetMeasurements()[$Ident][0] ?? '') == Kind::Duration) ? 1 / 60 : 1.0;
    }

    /**
     * Legt die Statusvariable der Leistung an bzw. aktualisiert ihre Darstellung.
     */
    private function MaintainPower(): void
    {
        $this->MaintainKindVariable(Variable::Power, 'Power', Kind::Watt, Variable::PowerPosition, true);
    }

    /**
     * Ergänzt die Messwerte der Kachel um eine vorhandene Statusvariable.
     *
     * @param array  $Values Liste der Messwerte.
     * @param string $Ident  Ident der Statusvariable.
     * @param string $Name   Englischer Name (wird in der Kachel übersetzt).
     * @param string $Kind   Art des Wertes (Kind).
     */
    private function AddTileValue(array &$Values, string $Ident, string $Name, string $Kind): void
    {
        $VariableID = $this->FindIDForIdent($Ident);
        if ($VariableID == 0) {
            return;
        }
        $Series = $this->GetSeries();
        $Entry = [
            'id'    => $Ident,
            'name'  => $Name,
            'text'  => $this->GetFormattedValue($VariableID),
            'chart' => isset($Series[$Ident]),
            'on'    => $Series[$Ident] ?? false
        ];
        if (array_key_exists($Kind, Kind::Float)) {
            $Entry['value'] = (float) $this->GetValue($Ident);
            $Entry['suffix'] = trim(Kind::Float[$Kind][0]);
            $Entry['digits'] = Kind::Float[$Kind][1];
        } elseif ($Kind == Kind::Duration) {
            // Graphen zeigen die Dauer in Minuten, die Liste den formatierten Text
            $Entry['value'] = round((int) $this->GetValue($Ident) / 60, 1);
            $Entry['suffix'] = 'min';
            $Entry['digits'] = 1;
        }
        $Values[] = $Entry;
    }

    /**
     * Liefert die Archivsteuerung. Fremde Instanzen sind erst nach dem Kernelstart lesbar.
     *
     * @return int ID der Instanz, 0 wenn sie (noch) nicht verfügbar ist.
     */
    private function GetArchiveID(): int
    {
        if (IPS_GetKernelRunlevel() != KR_READY) {
            return 0;
        }
        return IPS_GetInstanceListByModuleID(self::ArchiveControlGuid)[0] ?? 0;
    }

    /**
     * Messwerte der Graphen, die es bei dieser USV gibt und die noch nicht archiviert werden.
     *
     * @return array<string, array{0: int, 1: string}> Ident => [ID der Variable, englischer Name]
     */
    private function GetArchiveCandidates(): array
    {
        $ArchiveID = $this->GetArchiveID();
        $Measurements = $this->GetMeasurements();
        $Candidates = [];
        foreach (array_keys($this->GetSeries()) as $Ident) {
            $VariableID = $this->FindIDForIdent((string) $Ident);
            if (($ArchiveID == 0) || ($VariableID == 0) || AC_GetLoggingStatus($ArchiveID, $VariableID)) {
                continue;
            }
            $Candidates[$Ident] = [$VariableID, $Measurements[$Ident][1] ?? (string) $Ident];
        }
        return $Candidates;
    }

    /**
     * Inhalt des Popups „Archivierung für die Graphen einschalten“: ein Haken je Messwert und die Schaltfläche zum Einschalten.
     *
     * @return array Felder `items` und ggf. `buttons` des Popups.
     */
    private function GetArchivePopup(): array
    {
        $Candidates = $this->GetArchiveCandidates();
        if (count($Candidates) == 0) {
            return ['items' => [['type' => 'Label', 'caption' => 'There is no measurement left whose archiving could be enabled.']]];
        }
        $Items = [[
            'type'    => 'Label',
            'caption' => 'The charts for 2 days, 30 days and 365 days show the archived values. Archiving is switched off again in the console.'
        ]];
        $Selected = [];
        foreach ($Candidates as $Ident => [, $Name]) {
            $Items[] = [
                'type'    => 'CheckBox',
                'name'    => self::ArchiveCheckBox . $Ident,
                'caption' => $Name,
                'value'   => in_array($Ident, $this->GetArchivePreset())
            ];
            $Selected[] = "'" . $Ident . "' => $" . self::ArchiveCheckBox . $Ident;
        }
        // Die Meldung schließt das Popup (Präfix MESSAGE:), sie erscheint nur, wenn die Aktion ohne Fehler lief.
        $OnClick = 'if (IPS_RequestAction($id, \'' . self::EnableArchiving . '\', implode(\',\', array_keys(array_filter([' . implode(', ', $Selected) . '])))))'
            . ' { echo ' . var_export('MESSAGE:' . $this->Translate('Archiving enabled.'), true) . '; }';
        return [
            'items'   => $Items,
            'buttons' => [['caption' => 'Enable archiving', 'onClick' => $OnClick]]
        ];
    }

    /**
     * Schaltet die Archivierung der gewählten Messwerte ein. Der Nutzer löst das über das Formular aus.
     * Bereits archivierte und unbekannte Messwerte werden übergangen; abgeschaltet wird nichts.
     *
     * @param string $Idents Idents der Statusvariablen, durch Komma getrennt.
     */
    private function EnableArchiving(string $Idents): void
    {
        $ArchiveID = $this->GetArchiveID();
        $Candidates = $this->GetArchiveCandidates();
        $Count = 0;
        foreach (explode(',', $Idents) as $Ident) {
            if (isset($Candidates[$Ident])) {
                AC_SetLoggingStatus($ArchiveID, $Candidates[$Ident][0], true);
                $Count++;
            }
        }
        if ($Count == 0) {
            echo $this->Translate('No measurement selected.') . PHP_EOL;
            return;
        }
        // Das Popup bietet danach nur noch die übrigen Messwerte an
        $this->ReloadForm();
    }

    /**
     * Formatierter Wert einer Statusvariable laut ihrer Darstellung.
     * Der Rückfall auf den Rohwert gilt für die Test-Stubs, die die Wertanzeige nicht formatieren.
     *
     * @param int $VariableID ID der Variable.
     *
     * @return string Text
     */
    private function GetFormattedValue(int $VariableID): string
    {
        try {
            return GetValueFormatted($VariableID);
        } catch (\Throwable $Exception) {
            return (string) GetValue($VariableID);
        }
    }

    /**
     * Sendet die Verlaufsdaten eines Zeitraums an die Kachel.
     * Der kürzeste Zeitraum kommt aus dem Puffer der Instanz, die längeren aus dem Archiv.
     * Messwerte, deren Variable nicht archiviert wird, meldet die Antwort unter `unlogged`.
     *
     * @param string $Request Anfrage der Kachel („Zeitraum|Ident,Ident“).
     */
    private function PushHistory(string $Request): void
    {
        $Parsed = History::ParseRequest($Request, array_map('strval', array_keys($this->GetSeries())));
        if ($Parsed === null) {
            $this->PushTileNotice($this->Translate('Unknown period'));
            return;
        }
        [$Range, $Idents] = $Parsed;
        $Now = time();
        $From = $Now - History::Ranges[$Range]['Seconds'];
        $Source = History::Ranges[$Range]['Source'];
        $Unlogged = [];
        if ($Source == History::SourceBuffer) {
            $Data = History::FromBuffer($this->Samples, $From, $Idents);
        } else {
            $ArchiveID = $this->GetArchiveID();
            $Rows = [];
            foreach ($Idents as $Ident) {
                $VariableID = $this->FindIDForIdent($Ident);
                if ($VariableID == 0) {
                    continue;
                }
                try {
                    if (($ArchiveID == 0) || !AC_GetLoggingStatus($ArchiveID, $VariableID)) {
                        $Unlogged[] = $Ident;
                        continue;
                    }
                    $List = @AC_GetAggregatedValues($ArchiveID, $VariableID, $Source, $From, 0, 0);
                } catch (\Throwable $Exception) {
                    // Optionale Zusatzabfrage: Fehler nur im Debug
                    $this->SendDebug('Archive failed', $Ident . ': ' . $Exception->getMessage(), 0);
                    $List = [];
                }
                $Factor = $this->GetChartFactor($Ident);
                $Rows[$Ident] = array_map(function ($Row) use ($Factor)
                {
                    if (is_array($Row) && is_numeric($Row['Avg'] ?? null)) {
                        $Row['Avg'] *= $Factor;
                    }
                    return $Row;
                }, is_array($List) ? $List : []);
            }
            $Data = History::FromArchive($Rows, $From);
        }
        $this->PushTileMessage('history', [
            'range'    => $Range,
            'stamp'    => $Now,
            'from'     => $From,
            'idents'   => $Idents,
            'unlogged' => $Unlogged,
            'time'     => $Data['Time'],
            'values'   => (object) $Data['Values']
        ]);
    }
}
