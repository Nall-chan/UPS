<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UPS\SNMP\PDU;

include_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/PresentationSchema.php';
require_once __DIR__ . '/../libs/SnmpLib.php';

/**
 * Prüft die Instanz UPS SNMP gegen eine Nachbildung der Netzwerkkarte (tests/FakeSnmpUps.php, eigener Prozess auf 127.0.0.1).
 * Die Werte in tests/fixtures/snmp_*.json sind nach den MIBs zusammengestellt, keine Mitschnitte.
 */
class SnmpModuleTest extends TestCase
{
    private const Apc = '1.3.6.1.4.1.318.1.1.1.';
    private const Rfc = '1.3.6.1.2.1.33.1.';

    /** @var resource|null Prozess der nachgebildeten Netzwerkkarte. */
    private static $Process = null;

    private static int $Port = 0;

    private static string $ControlFile = '';

    /** @var array<int, array{0: int, 1: string}> Während des Tests gemeldete PHP-Fehler. */
    private array $Errors = [];

    public static function setUpBeforeClass(): void
    {
        self::$ControlFile = tempnam(sys_get_temp_dir(), 'snm');
        file_put_contents(self::$ControlFile, '{"values":{}}');
        self::$Process = proc_open(
            [PHP_BINARY, __DIR__ . '/FakeSnmpUps.php', self::$ControlFile],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $Pipes
        );
        self::$Port = (int) fgets($Pipes[1]);
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$Process)) {
            proc_terminate(self::$Process);
            proc_close(self::$Process);
        }
        @unlink(self::$ControlFile);
        @unlink(self::$ControlFile . '.log');
    }

    public function setUp(): void
    {
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/CoreStubs/library.json');
        parent::setUp();
        $this->assertGreaterThan(0, self::$Port, 'FakeSnmpUps läuft nicht');
        @unlink(self::$ControlFile . '.log');
        $this->Errors = [];
        set_error_handler(function (int $Severity, string $Message): bool
        {
            if ((error_reporting() & $Severity) != 0) {
                $this->Errors[] = [$Severity, $Message];
            }
            return true;
        });
    }

    public function tearDown(): void
    {
        restore_error_handler();
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function versions(): array
    {
        return ['v1' => [0], 'v2c' => [1]];
    }

    /**
     * APC-Karte: Werte der PowerNet-MIB gehen vor, die UPS-MIB füllt die Lücken.
     */
    #[DataProvider('versions')]
    public function testApc(int $Version): void
    {
        $this->serve('snmp_apc');
        [$Iid, $Output] = $this->createInstance(['Version' => $Version, 'ShowSettings' => true, 'NominalPower' => 670]);
        $this->assertSame('', $Output);
        $this->assertSame([], $this->Errors, print_r($this->Errors, true));
        $this->assertSame(102, IPS_GetInstance($Iid)['InstanceStatus']);
        foreach ([
            'STATUS'                => 'OL',
            'Online'                => true,
            'OnBattery'             => false,
            'BatteryLow'            => false,
            'ReplaceBattery'        => false,
            'Overload'              => false,
            'UpsConnection'         => true,
            'InputVoltage'          => 231.8,
            'InputFrequency'        => 50.0, // der genauere Wert ist 0: nicht unterstützt
            'OutputVoltage'         => 230.0,
            'Load'                  => 24.7,
            'BatteryCharge'         => 100.0,
            'Runtime'               => 4980,
            'BatteryVoltage'        => 27.3,
            'Temperature'           => 21.4,
            'BatteryTemperature'    => 21.0,
            'TestResult'            => 'passed',
            'Alarm'                 => '',
            'Manufacturer'          => 'American Power Conversion',
            'Model'                 => 'Smart-UPS 1000 RM',
            'Firmware'              => '671.16.I',
            'SerialNumber'          => 'AS0000000000',
            'BatteryDate'           => '05/01/20',
            'NominalInputVoltage'   => 230.0,
            'NominalBatteryVoltage' => 24.0,
            'TransferLow'           => 208.0,
            'TransferHigh'          => 253.0,
            'Sensitivity'           => 'high',
            'RuntimeLow'            => 120,
            'ShutdownDelay'         => 90,
            'Power'                 => 165.5 // aus der Nennleistung der Konfiguration, die USV meldet 0 W bzw. -1
        ] as $Ident => $Value) {
            $this->assertSame($Value, $this->value($Iid, $Ident), $Ident);
        }
        // Nicht unterstützte Werte legen nichts an
        foreach (['StartDelay', 'NominalPower', 'NominalApparentPower', 'InputCurrent'] as $Ident) {
            $this->assertSame(0, (int) @IPS_GetObjectIDByIdent($Ident, $Iid), $Ident);
        }
        $Log = $this->log();
        $this->assertSame([$Version], array_values(array_unique(array_column($Log, 'version'))));
        $this->assertNotContains(PDU::Set, array_column($Log, 'type'));

        // Mit v1 kostet jede fehlende OID eine Anfrage: Ab der zweiten Abfrage werden sie nicht mehr angefragt
        @unlink(self::$ControlFile . '.log');
        $this->assertTrue(IPS\InstanceManager::getInstanceInterface($Iid)->RequestState());
        $this->assertLessThanOrEqual(7, count($this->log()));
        $this->assertSame(231.8, $this->value($Iid, 'InputVoltage'));
    }

    /**
     * USV nur mit UPS-MIB: drei Phasen, Alarme, laufender Test, Batteriebetrieb.
     */
    #[DataProvider('versions')]
    public function testRfc1628(int $Version): void
    {
        $this->serve('snmp_rfc1628');
        [$Iid, $Output] = $this->createInstance(['Version' => $Version, 'ShowSettings' => true]);
        $this->assertSame('', $Output);
        $this->assertSame([], $this->Errors, print_r($this->Errors, true));
        foreach ([
            'STATUS'         => 'OB LB RB',
            'Online'         => false,
            'OnBattery'      => true,
            'BatteryLow'     => true,
            'ReplaceBattery' => true,
            'InputVoltage'   => 0.0,
            'InputFrequency' => 49.9,
            'BatteryVoltage' => 218.4,
            'Runtime'        => 360,
            'RuntimeLow'     => 300,
            'OutputCurrent'  => 4.5,
            'Load'           => 37.0,
            'Power'          => 2500.0,
            'NominalPower'   => 9000.0,
            'TestResult'     => 'running',
            'Alarm'          => 'Replace battery, On battery'
        ] as $Ident => $Value) {
            $this->assertSame($Value, $this->value($Iid, $Ident), $Ident);
        }
        $this->assertSame(0, (int) @IPS_GetObjectIDByIdent('BatteryTemperature', $Iid)); // 0 °C: nicht vorhanden
        $this->assertContains(($Version == 0) ? PDU::GetNext : PDU::GetBulk, array_column($this->log(), 'type'));
    }

    /**
     * Zustände der APC-Karte.
     */
    public function testApcStates(): void
    {
        [$Iid] = $this->createApc();
        $Flags = fn (int ...$Set): string => implode('', array_map(fn (int $Position): string => in_array($Position, $Set) ? '1' : '0', range(1, 64)));
        foreach ([
            ['OB', ['4.1.1.0' => 3]],
            ['OB LB', ['4.1.1.0' => 3, '2.1.1.0' => 3]],
            ['OL RB', ['2.2.4.0' => 2]],
            ['OL TRIM', ['4.1.1.0' => 12]],
            ['OL BOOST', ['4.1.1.0' => 4]],
            ['OL BYPASS', ['4.1.1.0' => 9]],
            ['OFF', ['4.1.1.0' => 7]],
            ['OL', ['4.1.1.0' => 1]], // unbekannt: Zustand der UPS-MIB
            ['OL OVER', ['11.1.1.0' => $Flags(4, 9)]],
            ['CAL OB', ['4.1.1.0' => 3, '11.1.1.0' => $Flags(2, 10)]],
            ['OL', ['11.1.1.0' => 'UNKNOWN']]
        ] as [$Expected, $Changes]) {
            $this->serve('snmp_apc', [], self::prefixed($Changes));
            $this->assertTrue(IPS\InstanceManager::getInstanceInterface($Iid)->RequestState());
            $this->assertSame($Expected, $this->value($Iid, 'STATUS'));
        }
    }

    /**
     * Die Netzwerkkarte antwortet, hat aber keine Verbindung zur USV.
     */
    public function testCommunicationLost(): void
    {
        [$Iid] = $this->createApc();
        $this->serve('snmp_apc', [], self::prefixed(['8.1.0' => 2, '2.3.1.0' => 10]));
        $this->assertTrue(IPS\InstanceManager::getInstanceInterface($Iid)->RequestState());
        $this->assertSame(102, IPS_GetInstance($Iid)['InstanceStatus']);
        $this->assertSame('COMMLOST', $this->value($Iid, 'STATUS'));
        $this->assertFalse($this->value($Iid, 'UpsConnection'));
        $this->assertSame(100.0, $this->value($Iid, 'BatteryCharge'));
        $this->serve('snmp_apc');
        IPS\InstanceManager::getInstanceInterface($Iid)->RequestState();
        $this->assertSame('OL', $this->value($Iid, 'STATUS'));
        $this->assertTrue($this->value($Iid, 'UpsConnection'));
    }

    public function testErrors(): void
    {
        $this->serve('snmp_apc');
        [$Iid, $Output] = $this->createInstance(['ReadCommunity' => '']);
        $this->assertSame(204, IPS_GetInstance($Iid)['InstanceStatus']);
        $this->assertSame('No read community configured.' . PHP_EOL, $Output);
        $this->assertSame('COMMLOST', $this->value($Iid, 'STATUS'));
        $this->assertSame([], $this->log());

        // Falsche Community und falsche Version: keine Antwort, höchstens das eingestellte Zeitlimit
        foreach ([[['ReadCommunity' => 'other'], []], [['Version' => 1], ['versions' => [0]]]] as [$Config, $Control]) {
            $this->serve('snmp_apc', $Control);
            $Start = microtime(true);
            [$Iid, $Output] = $this->createInstance($Config);
            $this->assertLessThan(2.0, microtime(true) - $Start);
            $this->assertSame(201, IPS_GetInstance($Iid)['InstanceStatus']);
            $this->assertStringStartsWith('The UPS does not answer.', $Output);
        }
        $this->serve('snmp_apc', ['garbage' => true]);
        [$Iid, $Output] = $this->createInstance([]);
        $this->assertContains(IPS_GetInstance($Iid)['InstanceStatus'], [201, 202]);
        $this->assertNotSame('', $Output);

        foreach ([0, 1] as $Version) {
            file_put_contents(self::$ControlFile, '{"values":{"1.3.6.1.2.1.1.2.0":"oid:1.3.6.1.4.1.8072.3.2.10"}}');
            [$Iid, $Output] = $this->createInstance(['Version' => $Version]);
            $this->assertSame(203, IPS_GetInstance($Iid)['InstanceStatus']);
            $this->assertSame('The device is not a supported UPS.' . PHP_EOL, $Output);
        }
    }

    /**
     * Ältere Karten vertragen nur wenige OIDs je Anfrage.
     */
    #[DataProvider('versions')]
    public function testSmallPackets(int $Version): void
    {
        $this->serve('snmp_apc', ['maxOids' => 2]);
        [$Iid, $Output] = $this->createInstance(['Version' => $Version]);
        $this->assertSame('', $Output);
        $this->assertSame(231.8, $this->value($Iid, 'InputVoltage'));
        $this->assertSame('OL', $this->value($Iid, 'STATUS'));
    }

    #[DataProvider('versions')]
    public function testSelfTest(int $Version): void
    {
        // Ohne Community zum Schreiben: keine Anfrage und keine Schaltfläche
        [$Iid] = $this->createApc(['Version' => $Version]);
        @unlink(self::$ControlFile . '.log');
        $this->assertSame([false, 'No write community configured. The self test needs a community with write access.'], $this->call($Iid, 'StartBatteryTest'));
        $this->assertSame([], $this->log());
        $this->assertSame([], $this->tile($Iid)['controls']);

        // APC: upsAdvTestDiagnostics, kein Abbruch
        [$Iid] = $this->createApc(['Version' => $Version, 'WriteCommunity' => 'test-write']);
        $this->assertSame(['StartBatteryTest'], array_column($this->tile($Iid)['controls'], 'id'));
        @unlink(self::$ControlFile . '.log');
        $this->assertSame([true, ''], $this->call($Iid, 'StartBatteryTest'));
        $this->assertSame([[[self::Apc . '7.2.2.0'], [2]]], $this->sets());
        $this->assertSame([false, 'The UPS does not support this command.'], $this->call($Iid, 'StopBatteryTest'));
        $this->assertCount(1, $this->sets());
        // Schaltfläche der Kachel, andere Kommandos nimmt die Aktion nicht an
        ob_start();
        IPS\InstanceManager::getInstanceInterface($Iid)->RequestAction('TileCommand', 'StartBatteryTest');
        $this->assertSame('', ob_get_clean());
        $this->assertCount(2, $this->sets());
        ob_start();
        IPS\InstanceManager::getInstanceInterface($Iid)->RequestAction('TileCommand', 'load.off');
        $this->assertStringStartsWith('Unknown action', ob_get_clean());
        $this->assertCount(2, $this->sets());

        // UPS-MIB: gelesener Wert von upsTestSpinLock und Kennung des Tests in einer Anfrage
        $this->serve('snmp_rfc1628');
        @unlink(self::$ControlFile . '.log');
        $this->assertSame([true, ''], $this->call($Iid, 'StartBatteryTest'));
        $this->assertSame([true, ''], $this->call($Iid, 'StopBatteryTest'));
        $OIDs = [self::Rfc . '7.2.0', self::Rfc . '7.1.0'];
        $this->assertSame([[$OIDs, [41, self::Rfc . '7.7.4']], [$OIDs, [41, self::Rfc . '7.7.2']]], $this->sets());

        // Ablehnung und falsche Community zum Schreiben; Set wird nie wiederholt
        $this->serve('snmp_apc', ['setError' => 4]);
        $this->assertSame([false, 'The UPS rejects the command: readOnly'], $this->call($Iid, 'StartBatteryTest'));
        [$Iid] = $this->createApc(['Version' => $Version, 'WriteCommunity' => 'wrong']);
        @unlink(self::$ControlFile . '.log');
        [$Result, $Output] = $this->call($Iid, 'StartBatteryTest');
        $this->assertFalse($Result);
        $this->assertStringContainsString('both communities', $Output);
        $this->assertCount(1, $this->sets());
    }

    /**
     * Alle Texte, die über Tabellen an Translate gehen, stehen in der locale.json.
     */
    public function testTableTextsAreTranslated(): void
    {
        [$Iid] = $this->createApc();
        $Locale = json_decode(file_get_contents(__DIR__ . '/../UPSSnmp/locale.json'), true)['translations']['de'];
        $Interface = IPS\InstanceManager::getInstanceInterface($Iid);
        $Texts = array_merge(
            array_values(UPS\SNMP\TestResult::Texts),
            array_values(UPS\SNMP\PowerNetMib::SensitivityTexts),
            array_values(UPS\SNMP\UpsMib::Alarms),
            ...array_values((new ReflectionMethod($Interface, 'GetStatusTexts'))->invoke($Interface))
        );
        $this->assertSame([], array_values(array_diff($Texts, array_keys($Locale))));
        foreach (UPS\SNMP\UpsMib::Alarms as $Text) {
            $this->assertStringNotContainsString(',', $Text); // Trennzeichen der Liste
        }
        $this->assertSame([], array_values(array_diff(
            array_merge(array_values(UPS\SNMP\UpsMib::TestResults), array_values(UPS\SNMP\PowerNetMib::TestResults)),
            array_keys(UPS\SNMP\TestResult::Texts)
        )));
    }

    /**
     * Farben des Selbsttests: nur Warnung und Fehlschlag; die Empfindlichkeit hat keine.
     */
    public function testTestResultColors(): void
    {
        $this->serve('snmp_apc');
        [$Iid] = $this->createInstance(['ShowSettings' => true]);
        $Colors = [];
        foreach (['TestResult', 'Sensitivity'] as $Ident) {
            $Presentation = IPS_GetVariable(IPS_GetObjectIDByIdent($Ident, $Iid))['VariablePresentation'];
            foreach (json_decode($Presentation['OPTIONS'], true) as $Option) {
                $this->assertSame($Option['ColorValue'] !== -1, $Option['ColorActive']);
                if ($Option['ColorActive']) {
                    $Colors[$Ident][$Option['Value']] = $Option['ColorValue'];
                }
            }
        }
        $this->assertSame(['TestResult' => ['warning' => 0xFF8000, 'failed' => 0xFF0000]], $Colors);
    }

    /**
     * Darstellungen aller Variablen nach der SDK-Doku.
     */
    public function testPresentations(): void
    {
        foreach (['snmp_apc', 'snmp_rfc1628'] as $Fixture) {
            $this->serve($Fixture);
            [$Iid] = $this->createInstance(['ShowSettings' => true, 'NominalPower' => 500]);
            foreach (IPS_GetChildrenIDs($Iid) as $VariableID) {
                $Variable = IPS_GetVariable($VariableID);
                $Presentation = $Variable['VariablePresentation'];
                if ($Presentation !== []) {
                    PresentationSchema::Check($this, IPS_GetObject($VariableID)['ObjectIdent'], $Variable['VariableType'], $Presentation);
                }
            }
        }
    }

    /**
     * @return array<string, int|string> vollständige OID => Wert
     */
    private static function prefixed(array $Values): array
    {
        return array_combine(array_map(fn (string $OID): string => self::Apc . $OID, array_keys($Values)), array_values($Values));
    }

    private function serve(string $Fixture, array $Control = [], array $Changes = []): void
    {
        $Values = json_decode(file_get_contents(__DIR__ . '/fixtures/' . $Fixture . '.json'), true);
        file_put_contents(self::$ControlFile, json_encode($Control + ['values' => array_replace($Values, $Changes)]));
    }

    /**
     * @return array{0: int, 1: string} Instanz-ID und Ausgabe beim Anlegen.
     */
    private function createApc(array $Config = []): array
    {
        $this->serve('snmp_apc');
        return $this->createInstance($Config);
    }

    /**
     * @return array{0: int, 1: string} Instanz-ID und Ausgabe beim Anlegen.
     */
    private function createInstance(array $Config): array
    {
        ob_start();
        $Iid = IPS_CreateInstance(json_decode(file_get_contents(__DIR__ . '/../UPSSnmp/module.json'), true)['id']);
        IPS_SetConfiguration($Iid, json_encode($Config + ['Host' => '127.0.0.1', 'Port' => self::$Port, 'Timeout' => 1, 'ReadCommunity' => 'test-read']));
        IPS_ApplyChanges($Iid);
        return [$Iid, ob_get_clean()];
    }

    /**
     * @return array{0: bool, 1: string} Ergebnis und Meldung.
     */
    private function call(int $Iid, string $Method): array
    {
        ob_start();
        $Result = IPS\InstanceManager::getInstanceInterface($Iid)->{$Method}();
        return [$Result, trim(ob_get_clean())];
    }

    private function tile(int $Iid): array
    {
        $Interface = IPS\InstanceManager::getInstanceInterface($Iid);
        return (new ReflectionMethod($Interface, 'GetTileData'))->invoke($Interface);
    }

    private function value(int $Iid, string $Ident): mixed
    {
        return GetValue(IPS_GetObjectIDByIdent($Ident, $Iid));
    }

    /**
     * @return array<int, array> Anfragen an die Nachbildung.
     */
    private function log(): array
    {
        $Lines = @file(self::$ControlFile . '.log', FILE_IGNORE_NEW_LINES);
        return array_map(fn (string $Line): array => json_decode($Line, true), $Lines ?: []);
    }

    /**
     * @return array<int, array{0: string[], 1: array}> OIDs und Werte der Set-Anfragen.
     */
    private function sets(): array
    {
        return array_values(array_map(
            fn (array $Entry): array => [$Entry['oids'], $Entry['values']],
            array_filter($this->log(), fn (array $Entry): bool => $Entry['type'] === PDU::Set)
        ));
    }
}
