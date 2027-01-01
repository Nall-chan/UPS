<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

include_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/../libs/ApcupsdLib.php';
require_once __DIR__ . '/../libs/NutLib.php';
require_once __DIR__ . '/../libs/SnmpLib.php';
require_once __DIR__ . '/../libs/History.php';

/**
 * Prüfungen des Quelltextes, die weder die Stubs noch Symcon selbst abfangen.
 */
class SourceTest extends TestCase
{
    /**
     * Modul (Ordner und Klasse) => [Prefix, Klasse der Eigenschaften, Namen der Felder].
     *
     * @return array<string, array{0: string, 1: string, 2: class-string, 3: string[]}>
     */
    public static function modules(): array
    {
        return [
            'UPSApcupsd' => ['UPSApcupsd', 'APCUPSD', UPS\Apcupsd\Property::class, array_column(UPS\Apcupsd\Fields::All, 2)],
            'UPSNut'     => ['UPSNut', 'NUT', UPS\NUT\Property::class, array_column(UPS\NUT\Fields::All, 3)],
            'UPSSnmp'    => ['UPSSnmp', 'UPSSNMP', UPS\SNMP\Property::class, array_column(array_filter(UPS\NUT\Fields::All, fn (array $Field): bool => $Field[1] != UPS\NUT\Group::Driver), 3)]
        ];
    }

    /**
     * Symcon legt für jede öffentliche Methode die globale Funktion <Prefix>_<Methode> an.
     * Kollidiert sie mit einer PHP-Funktion, startet kein PHP mehr („failed to fill whole buffer“).
     */
    #[DataProvider('modules')]
    public function testInstanceFunctionsDoNotCollideWithPHP(string $Module, string $Prefix): void
    {
        $Internal = get_defined_functions()['internal'];
        $this->assertSame($Prefix, json_decode(file_get_contents(self::folder($Module) . '/module.json'), true)['prefix']);
        $this->assertFalse(extension_loaded(strtolower($Prefix)));
        foreach (self::reflect($Module)->getMethods(ReflectionMethod::IS_PUBLIC) as $Method) {
            $this->assertNotContains(strtolower($Prefix . '_' . $Method->getName()), $Internal, $Method->getName());
        }
    }

    /**
     * Die Stubs melden immer KR_READY. Der Schutz vor einer Abfrage während des Kernelstarts wird deshalb im Quelltext geprüft.
     */
    public function testNoRequestBeforeKernelReady(): void
    {
        $Source = file_get_contents(__DIR__ . '/../libs/UpsBase.php');
        $this->assertStringContainsString('RegisterMessage(0, IPS_KERNELSTARTED)', $Source);
        $Guard = strpos($Source, 'IPS_GetKernelRunlevel() != KR_READY');
        $this->assertNotFalse($Guard);
        $ApplyChanges = strpos($Source, 'function ApplyChanges');
        $Form = strpos($Source, 'function GetConfigurationForm');
        $this->assertGreaterThan($ApplyChanges, $Guard);
        $this->assertLessThan($Form, $Guard);
        // Die einzige Abfrage in ApplyChanges steht hinter dem Schutz
        $this->assertGreaterThan($Guard, strpos($Source, '$this->StartQuery()', $ApplyChanges));
        // Die Archivsteuerung (fremde Instanz) wird erst nach dem Kernelstart gelesen
        $this->assertMatchesRegularExpression('/function GetArchiveID\(\): int\s*\{\s*if \(IPS_GetKernelRunlevel\(\) != KR_READY\)/', $Source);
        // Das Formular des NUT-Moduls fragt den Server erst nach dem Kernelstart
        $this->assertMatchesRegularExpression(
            '/function ReadUpsList\(\): array\s*\{[^}]*IPS_GetKernelRunlevel\(\) != KR_READY/',
            file_get_contents(self::folder('UPSNut') . '/module.php')
        );
    }

    /**
     * Fehler werden per echo gemeldet (trigger_error hängt eine zweite Meldung an), das Log nur über LogMessage.
     * Die Module legen nichts außerhalb der Instanz an.
     */
    public function testForbiddenCalls(): void
    {
        foreach (self::sourceFiles() as $File) {
            $Source = file_get_contents($File);
            foreach (['trigger_error', 'IPS_LogMessage', 'IPS_Create', 'IPS_Delete', 'IPS_SetProperty', 'IPS_ApplyChanges(', '@$this->'] as $Forbidden) {
                $this->assertStringNotContainsString($Forbidden, $Source, basename($File) . ': ' . $Forbidden);
            }
        }
    }

    /**
     * UPS apcupsd liest nur: genau eine Anfrage je Verbindung.
     * UPS NUT ändert keine Einstellungen der USV (kein SET VAR) und sendet Kommandos nur über RunCommand,
     * das kritische Kommandos ohne Freigabe ablehnt; die Kachel und die Schalter rufen es ohne Freigabe auf.
     */
    public function testReadOnlyAndCommandLock(): void
    {
        $Lib = file_get_contents(__DIR__ . '/../libs/ApcupsdLib.php');
        $this->assertSame(1, substr_count($Lib, 'fwrite('));
        $this->assertStringContainsString('fwrite($Stream, self::EncodeRequest($Command))', $Lib);
        $Apcupsd = file_get_contents(self::folder('UPSApcupsd') . '/module.php');
        $this->assertStringNotContainsString('NutLib', $Apcupsd);
        $this->assertStringNotContainsString('HandleAction', $Apcupsd);

        $Nut = file_get_contents(self::folder('UPSNut') . '/module.php');
        $this->assertStringNotContainsString('SetVariable', $Nut);
        $this->assertSame(1, substr_count($Nut, '->InstantCommand('));
        $this->assertStringContainsString('if (!Commands::IsHarmless($Command) && !$AllowCritical) {', $Nut);
        preg_match_all('/RunCommand\((.*)\);/', $Nut, $Calls);
        $Critical = array_values(array_filter($Calls[1], fn (string $Arguments): bool => !str_ends_with($Arguments, ', false')));
        $this->assertSame(['trim($Command), $Parameter, $this->ReadPropertyBoolean(Property::AllowCritical)'], $Critical);
        // Das Passwort erscheint nie im Debug
        $this->assertDoesNotMatchRegularExpression('/SendDebug\([^;]*Password/', $Nut);
    }

    public function testHarmlessCommands(): void
    {
        foreach (['beeper.enable', 'beeper.disable', 'beeper.mute', 'test.battery.start', 'test.battery.start.quick', 'test.battery.start.deep',
            'test.battery.stop', 'test.panel.start', 'outlet.1.load.off', 'outlet.12.load.on'] as $Command) {
            $this->assertTrue(UPS\NUT\Commands::IsHarmless($Command), $Command);
        }
        foreach (['load.off', 'load.on', 'load.off.delay', 'shutdown.return', 'shutdown.stayoff', 'shutdown.reboot', 'shutdown.stop', 'driver.killpower',
            'driver.reload', 'calibrate.start', 'bypass.start', 'outlet.0.load.off', 'outlet.1.shutdown.return', 'reset.input.minmax', '',
            "beeper.mute\nload.off", 'beeper.mute load.off', 'xbeeper.mute'] as $Command) {
            $this->assertFalse(UPS\NUT\Commands::IsHarmless($Command), json_encode($Command));
        }
        $this->assertSame('outlet.3.load.on', UPS\NUT\Commands::Outlet(3, true));
        $this->assertSame('outlet.3.load.off', UPS\NUT\Commands::Outlet(3, false));
    }

    /**
     * Der Modulname wird nur übersetzt, wenn er als Schlüssel in der locale.json steht; aliases bleibt leer.
     * „Symcon“ oder „IPS“ dürfen nicht im Namen stehen.
     */
    #[DataProvider('modules')]
    public function testModuleName(string $Module): void
    {
        $Json = json_decode(file_get_contents(self::folder($Module) . '/module.json'), true);
        $Library = json_decode(file_get_contents(__DIR__ . '/../library.json'), true);
        $Locale = $this->locale($Module);
        $this->assertArrayHasKey($Json['name'], $Locale);
        $this->assertSame([], $Json['aliases']);
        $this->assertSame($Library['url'], $Json['url']);
        foreach ([$Json['name'], $Locale[$Json['name']], $Library['name']] as $Name) {
            $this->assertDoesNotMatchRegularExpression('/symcon|ips/i', $Name);
        }
    }

    /**
     * Jeder Text in Translate('…'), die Namen der Felder und Zustände, die Meldungen im Log
     * und alle Beschriftungen im Formular müssen in der locale.json des Moduls stehen.
     */
    #[DataProvider('modules')]
    public function testAllTextsAreTranslated(string $Module, string $Prefix, string $Properties, array $FieldNames): void
    {
        $Locale = $this->locale($Module);
        $Base = file_get_contents(__DIR__ . '/../libs/UpsBase.php');
        $Source = file_get_contents(self::folder($Module) . '/module.php');
        preg_match_all("/Translate\\('((?:[^'\\\\]|\\\\.)*)'\\)/", $Base . $Source, $Translated);
        $this->assertGreaterThan(5, count($Translated[1]));
        $Texts = $Translated[1];
        // Texte, die über eine Variable an Translate gehen
        preg_match_all("/\\\$Reason = '([^']+)'/", $Source, $Reasons);
        preg_match_all("/WriteUpsConnection\\([^,]+, (?:'([^']*)'|\\\$Reason), '([^']*)', [^;]+\\);/", $Source, $Connection);
        $this->assertNotEmpty($Connection[0]);
        preg_match_all("/=> \\['([^']+)', '([^']+)', '([^']+)', (?:null|true|false), /", $Base, $States);
        $this->assertCount(5, $States[1]);
        preg_match_all("/StatePresentation\\('([^']+)', '([^']+)'/", $Base . $Source, $Captions);
        $this->assertNotEmpty($Captions[1]);
        preg_match_all("/'caption' +=> '([^']+)'/", $Base . $Source, $FormCaptions);
        $this->assertNotEmpty($FormCaptions[1]);
        preg_match_all("/MaintainSwitch\\([^,]+, '([^']+)'/", $Source, $Switches);
        $Texts = array_merge(
            $Texts,
            $Reasons[1],
            $Connection[1],
            $Connection[2],
            $States[1],
            $States[2],
            $States[3],
            $Captions[1],
            $Captions[2],
            $FormCaptions[1],
            $Switches[1],
            $FieldNames,
            ['Power']
        );
        $Form = json_decode(file_get_contents(self::folder($Module) . '/form.json'), true);
        $this->assertIsArray($Form);
        array_walk_recursive($Form, function (mixed $Value, int|string $Key) use (&$Texts): void
        {
            if (($Key === 'caption') || (($Key === 'suffix') && ($Value !== 'W'))) {
                $Texts[] = $Value;
            }
        });
        $Texts = array_values(array_unique(array_filter($Texts, fn (string $Text): bool => $Text !== '')));
        $this->assertSame([], array_values(array_diff($Texts, array_keys($Locale))), 'Fehlende Übersetzungen');
        foreach ($Locale as $Text => $Translation) {
            $this->assertNotSame('', trim($Translation), $Text);
        }
    }

    /**
     * Jede Eigenschaft im Formular ist registriert und umgekehrt.
     */
    #[DataProvider('modules')]
    public function testFormMatchesProperties(string $Module, string $Prefix, string $Properties): void
    {
        $Form = json_decode(file_get_contents(self::folder($Module) . '/form.json'), true);
        $Names = [];
        array_walk_recursive($Form['elements'], function (mixed $Value, int|string $Key) use (&$Names): void
        {
            if (($Key === 'name') && ($Value !== 'ExpertPanel')) { // das Panel ist keine Eigenschaft
                $Names[] = $Value;
            }
        });
        $Constants = array_values((new ReflectionClass($Properties))->getConstants());
        $this->assertEqualsCanonicalizing($Constants, $Names);
        $Source = file_get_contents(__DIR__ . '/../libs/UpsBase.php') . file_get_contents(self::folder($Module) . '/module.php');
        preg_match_all('/RegisterProperty\w+\(Property::(\w+),/', $Source, $Registered);
        $this->assertEqualsCanonicalizing($Constants, $Registered[1]);
        // Jeder Button im Formular ruft eine vorhandene Instanz-Funktion des Moduls
        preg_match_all('/"onClick": "(\w+)_(\w+)\(\$id/', file_get_contents(self::folder($Module) . '/form.json'), $Calls, PREG_SET_ORDER);
        $this->assertNotEmpty($Calls);
        foreach ($Calls as [, $CallPrefix, $Method]) {
            $this->assertSame($Prefix, $CallPrefix);
            $this->assertTrue(self::reflect($Module)->getMethod($Method)->isPublic(), $Method);
        }
    }

    /**
     * Jeder Text der Kachel ist übersetzt und als Rückfall ohne Visu hinterlegt.
     */
    #[DataProvider('modules')]
    public function testAllTileTextsAreTranslated(string $Module): void
    {
        $Locale = $this->locale($Module);
        $Script = file_get_contents(__DIR__ . '/../libs/tile/ups.js');
        $Keys = [];
        foreach ([__DIR__ . '/../libs/tile/tile.js', __DIR__ . '/../libs/tile/ups.js'] as $File) {
            preg_match_all('/\b(?:T|note)\(\'([^\']+)\'\)/', file_get_contents($File), $Match);
            $Keys = array_merge($Keys, $Match[1]);
        }
        $this->assertContains('Not archived', $Keys);
        preg_match('/const RANGE_TEXT = \{(.*?)\}/s', $Script, $Match);
        preg_match_all('/\'([^\']+)\': \'([^\']+)\'/', $Match[1], $Ranges);
        $this->assertSame(array_keys(UPS\History::Ranges), $Ranges[1]);
        $Class = self::reflect($Module);
        $Declared = $Class->getMethod('GetTileTextKeys')->invoke($Class->newInstanceWithoutConstructor());
        preg_match('/TileCoreTexts = (\[[^\]]+\]);/', file_get_contents(__DIR__ . '/../libs/Tile.php'), $Match);
        $Core = eval('return ' . $Match[1] . ';');
        $this->assertContains('Cancel', $Core);
        $Keys = array_unique(array_merge($Keys, $Ranges[2], $Declared, $Core));
        $this->assertSame([], array_values(array_diff($Keys, array_keys($Locale))), 'Fehlende Übersetzungen');
        $this->assertSame([], array_values(array_diff($Keys, $Declared, $Core)), 'Text fehlt in GetTileTextKeys');
        // Zustände und Namen der Messwerte kommen als Daten und werden in der Kachel übersetzt
        foreach (['On mains', 'Battery low', 'Connection to UPS disturbed', 'Inactive', 'Load', 'Power'] as $Text) {
            $this->assertContains($Text, $Declared);
        }
        foreach ($Class->getMethod('GetErrorStates')->invoke($Class->newInstanceWithoutConstructor()) as $Text) {
            $this->assertContains($Text, $Declared);
        }
    }

    /**
     * Die Rollen der Kachel und die Graphen verweisen auf Messwerte des Moduls; Graphen gibt es nur für Zahlen.
     */
    #[DataProvider('modules')]
    public function testSeriesAndRoles(string $Module): void
    {
        $Class = self::reflect($Module);
        $Instance = $Class->newInstanceWithoutConstructor();
        $Measurements = $Class->getMethod('GetMeasurements')->invoke($Instance);
        $Series = $Class->getMethod('GetSeries')->invoke($Instance);
        foreach (array_keys($Series) as $Ident) {
            $this->assertArrayHasKey($Ident, $Measurements);
            $Kind = $Measurements[$Ident][0];
            $this->assertTrue(isset(UPS\Kind::Float[$Kind]) || ($Kind == UPS\Kind::Duration), $Ident);
        }
        $this->assertCount(2, array_filter($Series), 'Vorauswahl: Auslastung und Eingangsspannung');
        foreach ($Class->getMethod('GetArchivePreset')->invoke($Instance) as $Ident) {
            $this->assertArrayHasKey($Ident, $Series);
        }
        $Roles = $Class->getMethod('GetTileRoles')->invoke($Instance);
        $this->assertEqualsCanonicalizing(array_values((new ReflectionClass(UPS\Role::class))->getConstants()), array_keys($Roles));
        foreach ($Roles as $Ident) {
            $this->assertArrayHasKey($Ident, $Measurements);
        }
        // Die Kachel nutzt nur diese Rollen
        preg_match_all("/role\\(data, '(\\w+)'\\)/", file_get_contents(__DIR__ . '/../libs/tile/ups.js'), $Used);
        $this->assertSame([], array_values(array_diff($Used[1], array_keys($Roles))));
    }

    /**
     * Aktionen der Library: gültiges JSON, für Ereignisse und den Dialog „Instanzfunktionen ausführen“ freigegeben,
     * an ein Modul der Library gebunden und mit einer vorhandenen Instanz-Funktion.
     */
    public function testActions(): void
    {
        $Files = glob(__DIR__ . '/../actions/*.json');
        $this->assertNotEmpty($Files);
        $Modules = [];
        foreach (self::modules() as [$Module, $Prefix]) {
            $Modules[json_decode(file_get_contents(self::folder($Module) . '/module.json'), true)['id']] = [$Module, $Prefix];
        }
        $Ids = [];
        foreach ($Files as $File) {
            $Name = basename($File);
            $Action = json_decode(file_get_contents($File), true);
            $this->assertIsArray($Action, $Name);
            $this->assertMatchesRegularExpression('/^\{[0-9A-F]{8}(-[0-9A-F]{4}){3}-[0-9A-F]{12}\}$/', $Action['id'], $Name);
            $Ids[] = $Action['id'];
            $this->assertSame('target', $Action['category'], $Name);
            $this->assertSame([1], $Action['restrictions']['objectType'], $Name);
            $this->assertEqualsCanonicalizing(['Default', 'TestCommands'], $Action['restrictions']['includeEnvironments'], $Name);
            $this->assertCount(1, $Action['restrictions']['moduleID'], $Name);
            $this->assertArrayHasKey($Action['restrictions']['moduleID'][0], $Modules, $Name);
            [$Module, $Prefix] = $Modules[$Action['restrictions']['moduleID'][0]];
            $this->assertSame(1, preg_match('/^(\w+?)_(\w+)\(\$_IPS\[\'TARGET\'\]/', $Action['action'], $Match), $Name);
            $this->assertSame($Prefix, $Match[1], $Name);
            $Method = self::reflect($Module)->getMethod($Match[2]);
            $this->assertTrue($Method->isPublic(), $Name);
            // Jeder Parameter der Funktion kommt aus dem Formular der Aktion
            preg_match_all('/\$_IPS\[\'(\w+)\'\]/', $Action['action'], $Parameters);
            $this->assertCount($Method->getNumberOfParameters() + 1, $Parameters[1], $Name);
            foreach (array_slice($Parameters[1], 1) as $Parameter) {
                $this->assertStringContainsString("'name' => '" . $Parameter . "'", implode("\n", (array) $Action['form']), $Name);
            }
            // Platzhalter im Text sind Parameter der Aktion
            preg_match_all('/\{(\w+)/', $Action['format'], $Placeholders);
            $this->assertSame([], array_values(array_diff($Placeholders[1], $Parameters[1])), $Name);
            // Alle Texte sind übersetzt
            $Texts = [$Action['caption'], $Action['format'], $Action['description']];
            preg_match_all("/'(?:caption|label)' => '([^']+)'/", implode("\n", (array) $Action['form']), $Captions);
            foreach (array_merge($Texts, $Captions[1]) as $Text) {
                $this->assertArrayHasKey($Text, $Action['locale']['de'], $Name . ': ' . $Text);
            }
        }
        $this->assertSame(count($Ids), count(array_unique($Ids)), 'IDs der Aktionen müssen eindeutig sein');
    }

    /**
     * Farben nur aus den CSS-Variablen der Visu; feste Werte nur im :root (Rückfall und Zustandsfarben).
     */
    public function testNoFixedColorsInTile(): void
    {
        $Css = file_get_contents(__DIR__ . '/../libs/tile/tile.css');
        $Css = preg_replace('/:root\s*\{.*?\n\}/s', '', $Css, 1);
        $this->assertDoesNotMatchRegularExpression('/#[0-9a-f]{3,8}\b|rgba?\(/i', preg_replace('/box-shadow:[^;]+;/', '', $Css));
        $this->assertDoesNotMatchRegularExpression('/#[0-9a-f]{3,8}\b|rgba?\(/i', file_get_contents(__DIR__ . '/../libs/tile/ups.js'));
    }

    /**
     * Regeln aus kachel-html-sdk.md: kein color-scheme an der Seite, Kernel-Konstanten nur per defined(), Zurück-Workaround,
     * erstes Zeichnen erst mit den nachgeschobenen Daten.
     */
    public function testHistoryIsKeptPerMeasurement(): void
    {
        // Symcon sendet jede Antwort an alle offenen Kacheln. Ersetzt eine Antwort die Daten des ganzen Zeitraums,
        // verdrängen sich zwei Kacheln mit verschiedener Auswahl gegenseitig und fragen endlos nach.
        $Js = file_get_contents(__DIR__ . '/../libs/tile/ups.js');
        $this->assertDoesNotMatchRegularExpression('/history\[msg\.range\]\s*=\s*msg\b/', $Js);
        $this->assertStringContainsString('(msg.idents || []).forEach(id => {', $Js);
        // Das Alter der Daten nie aus der Uhr des Servers und der des Browsers berechnen
        $this->assertDoesNotMatchRegularExpression('/now - [\w.\[\]]*stamp/', $Js);
    }

    public function testTallTileShowsChartsAndMeasurements(): void
    {
        // Schmale, hohe Kacheln: alle Graphen mit begrenzter Höhe und darunter die Messwerte
        $Js = file_get_contents(__DIR__ . '/../libs/tile/ups.js');
        $this->assertMatchesRegularExpression('/UPS\.tallHeight = \d+;/', $Js);
        $this->assertStringContainsString("if (size === 'tall') return head() + main;", $Js);
        $this->assertMatchesRegularExpression('/const main = .*charts\(data, 0\).*valueList\(data\);/', $Js);
        $this->assertStringContainsString('h >= UPS.tallHeight', file_get_contents(__DIR__ . '/../libs/tile/tile.js'));
        $this->assertMatchesRegularExpression(
            '/@media \(max-aspect-ratio: 1\/1\) \{.*\.chart \{ flex: 0 1 max\(.*\.group\.channels \{ flex: 1 0 \d+px;/s',
            file_get_contents(__DIR__ . '/../libs/tile/tile.css')
        );
    }

    public function testTileRules(): void
    {
        $Css = file_get_contents(__DIR__ . '/../libs/tile/tile.css');
        preg_match_all('/([^{}]+)\{[^}]*color-scheme[^}]*\}/', $Css, $Match);
        foreach ($Match[1] as $Selector) {
            $this->assertDoesNotMatchRegularExpression('/(^|[\s,])(html|body|:root)\b/', trim($Selector));
        }
        $Js = file_get_contents(__DIR__ . '/../libs/tile/tile.js');
        $this->assertStringNotContainsString('colorScheme', $Js);
        $this->assertStringContainsString("nav.type === 'back_forward'", $Js);
        $this->assertStringContainsString("UPS.act('TileReload', true)", $Js);
        foreach (self::sourceFiles() as $File) {
            $Code = file_get_contents($File);
            $this->assertDoesNotMatchRegularExpression('/(?<![\'"])\bINSTANCE_VISUALIZATION_TYPE_\w+(?![\'"\w])/', $Code, basename($File));
            $this->assertStringNotContainsString('define(', str_replace('defined(', '', $Code), basename($File));
        }
        // Jede Aktion, die die Kachel auslöst, kennt die Basisklasse
        $Base = file_get_contents(__DIR__ . '/../libs/UpsBase.php');
        preg_match_all('/(?:data-act="|UPS\.act\(\')(Tile\w+)/', $Js . file_get_contents(__DIR__ . '/../libs/tile/ups.js'), $Actions);
        $this->assertEqualsCanonicalizing(['TileReload', 'TileRefresh', 'TileHistory', 'TileCommand'], array_values(array_unique($Actions[1])));
        foreach (array_unique($Actions[1]) as $Action) {
            $this->assertStringContainsString("= '" . $Action . "';", $Base);
        }
        // Kommandos der Kachel haben immer eine Sicherheitsabfrage
        $this->assertMatchesRegularExpression('/data-act="TileCommand"[^;]*data-confirm=/s', file_get_contents(__DIR__ . '/../libs/tile/ups.js'));
    }

    private static function folder(string $Module): string
    {
        return __DIR__ . '/../' . $Module;
    }

    private static function reflect(string $Module): ReflectionClass
    {
        require_once self::folder($Module) . '/module.php';
        return new ReflectionClass($Module);
    }

    /**
     * @return string[]
     */
    private static function sourceFiles(): array
    {
        return array_merge(glob(__DIR__ . '/../libs/*.php'), glob(__DIR__ . '/../UPS*/module.php'));
    }

    /**
     * @return array<string, string>
     */
    private function locale(string $Module): array
    {
        $Locale = json_decode(file_get_contents(self::folder($Module) . '/locale.json'), true);
        $this->assertIsArray($Locale);
        return $Locale['translations']['de'];
    }
}
