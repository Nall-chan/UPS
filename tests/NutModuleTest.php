<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

include_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/PresentationSchema.php';

/**
 * Prüft die Instanz UPS NUT gegen eine Nachbildung von upsd (tests/FakeNutServer.php, eigener Prozess auf 127.0.0.1).
 * Die Daten stammen von einer echten Antwort (upsd 2.8.5, Treiber usbhid-ups, Belkin 1200 VA).
 * Benutzer, Kommandos mit Anmeldung und Ausgänge sind nur gegen die Nachbildung geprüft.
 */
class NutModuleTest extends TestCase
{
    private const ModuleID = '{684704A0-D722-4EE2-AEED-2527BC31ACC4}';

    private const Ups = 'belkin';

    /** @var resource|null Prozess des nachgebildeten Dienstes. */
    private static $Process = null;

    private static int $Port = 0;

    private static string $ControlFile = '';

    /** @var array<int, array{0: int, 1: string}> Während des Tests gemeldete PHP-Fehler. */
    private array $Errors = [];

    public static function setUpBeforeClass(): void
    {
        self::$ControlFile = tempnam(sys_get_temp_dir(), 'nut');
        file_put_contents(self::$ControlFile, '{"ups":{}}');
        self::$Process = proc_open(
            [PHP_BINARY, __DIR__ . '/FakeNutServer.php', self::$ControlFile],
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
        $this->assertGreaterThan(0, self::$Port, 'FakeNutServer läuft nicht');
        @unlink(self::$ControlFile . '.log');
        $this->Errors = [];
        set_error_handler(function (int $Severity, string $Message): bool
        {
            if ((error_reporting() & $Severity) == 0) {
                return true; // mit @ unterdrückt
            }
            $this->Errors[] = [$Severity, $Message];
            return true;
        });
    }

    public function tearDown(): void
    {
        restore_error_handler();
        parent::tearDown();
    }

    public function testNormalOperation(): void
    {
        $this->serve();
        [$Iid, $Output] = $this->createInstance(['UpsName' => self::Ups, 'NominalPower' => 700]);
        $this->assertSame('', $Output);
        $this->assertSame([], $this->Errors, print_r($this->Errors, true));
        $this->assertSame(102, IPS_GetInstance($Iid)['InstanceStatus']);
        $this->assertSame('belkin@127.0.0.1:' . self::$Port, IPS_GetInstance($Iid)['InstanceSummary'] ?? IPS_GetObject($Iid)['ObjectSummary']);

        $this->assertSame('OL', $this->value($Iid, 'STATUS'));
        $this->assertTrue($this->value($Iid, 'Online'));
        $this->assertFalse($this->value($Iid, 'OnBattery'));
        $this->assertFalse($this->value($Iid, 'BatteryLow'));
        $this->assertFalse($this->value($Iid, 'ReplaceBattery'));
        $this->assertFalse($this->value($Iid, 'Overload'));
        $this->assertTrue($this->value($Iid, 'UpsConnection'));
        $this->assertSame(224.9, $this->value($Iid, 'InputVoltage'));
        $this->assertSame(50.1, $this->value($Iid, 'InputFrequency'));
        $this->assertSame(100.0, $this->value($Iid, 'BatteryCharge'));
        // battery.runtime kommt in Sekunden und wird in Minuten geführt
        $this->assertSame(120, $this->value($Iid, 'Runtime'));
        $this->assertSame(27.3, $this->value($Iid, 'BatteryVoltage'));
        $this->assertSame(0.0, $this->value($Iid, 'Load'));
        $this->assertSame(0.0, $this->value($Iid, 'Power'));
        $this->assertSame('No test initiated', $this->value($Iid, 'TestResult'));
        $this->assertSame('Belkin', $this->value($Iid, 'Manufacturer'));
        $this->assertSame(1200.0, $this->value($Iid, 'NominalApparentPower'));
        // Ohne Benutzer ist der Piepser nur eine Anzeige
        $this->assertTrue($this->value($Iid, 'Beeper'));
        $this->assertFalse(HasAction(IPS_GetObjectIDByIdent('Beeper', $Iid)));
        // Abgeschaltete Gruppen und unbekannte Variablen legen nichts an
        foreach (['TransferLow', 'DriverName', 'Temperature', 'Outlet_1'] as $Ident) {
            $this->assertSame(0, (int) @IPS_GetObjectIDByIdent($Ident, $Iid), $Ident);
        }
    }

    public function testFirstUpsIsUsedWithoutName(): void
    {
        $this->serve();
        [$Iid, $Output] = $this->createInstance([]);
        $this->assertSame('', $Output);
        $this->assertSame(102, IPS_GetInstance($Iid)['InstanceStatus']);
        $this->assertSame('OL', $this->value($Iid, 'STATUS'));
        // Die Belkin liefert weder Leistung noch Nennleistung
        $this->assertSame([true, true], $this->expertPanel($Iid));
    }

    public function testUnknownUps(): void
    {
        $this->serve();
        [$Iid, $Output] = $this->createInstance(['UpsName' => 'other']);
        $this->assertSame(203, IPS_GetInstance($Iid)['InstanceStatus']);
        $this->assertStringContainsString('UPS not found on the NUT server', $Output);
        $this->assertSame('COMMLOST', $this->value($Iid, 'STATUS'));
        $this->assertFalse($this->value($Iid, 'UpsConnection'));

        file_put_contents(self::$ControlFile, '{"ups":{}}');
        [$Iid, $Output] = $this->createInstance([]);
        $this->assertSame(203, IPS_GetInstance($Iid)['InstanceStatus']);
        $this->assertStringContainsString('UPS not found on the NUT server', $Output);
    }

    /**
     * Echte Antwort einer zweiten USV (Eaton 5E 900 G2): gemessene Leistung, Ausgang ohne Schaltkommandos, kein Selbsttest.
     */
    public function testEaton(): void
    {
        copy(__DIR__ . '/fixtures/nut_eaton.json', self::$ControlFile);
        [$Iid, $Output] = $this->createInstance(['UpsName' => 'eaton', 'User' => 'admin']);
        $this->assertSame('', $Output);
        $this->assertSame([], $this->Errors, print_r($this->Errors, true));
        $this->assertSame(102, IPS_GetInstance($Iid)['InstanceStatus']);
        $this->assertSame(228.0, $this->value($Iid, 'InputVoltage'));
        $this->assertSame(3.0, $this->value($Iid, 'Load'));
        $this->assertSame(17.0, $this->value($Iid, 'Power'));
        $this->assertSame(480.0, $this->value($Iid, 'NominalPower'));
        $this->assertSame(16621, $this->value($Iid, 'Runtime'));
        $this->assertTrue($this->value($Iid, 'Outlet_1'));
        $this->assertFalse(HasAction(IPS_GetObjectIDByIdent('Outlet_1', $Iid)));
        $this->assertTrue(HasAction(IPS_GetObjectIDByIdent('Beeper', $Iid)));
        foreach (['BatteryVoltage', 'InputFrequency', 'TestResult'] as $Ident) {
            $this->assertSame(0, (int) @IPS_GetObjectIDByIdent($Ident, $Iid), $Ident);
        }
        $this->assertSame(['beeper.mute'], array_column($this->tileData($Iid)['controls'], 'id'));
        $this->assertSame([false, false], $this->expertPanel($Iid));
    }

    /**
     * Antwortet eine andere USV, gelten deren Kommandos, ohne dass die Konfiguration übernommen wird.
     */
    public function testCommandsFollowTheUps(): void
    {
        $this->serve();
        [$Iid] = $this->createInstance(['User' => 'admin']);
        $this->assertContains('test.battery.start.quick', array_column($this->tileData($Iid)['controls'], 'id'));

        // Automatische Auswahl: Der Server führt jetzt eine andere USV
        copy(__DIR__ . '/fixtures/nut_eaton.json', self::$ControlFile);
        $this->assertSame([true, ''], $this->call($Iid, 'RequestState'));
        $this->assertSame(['beeper.mute'], array_column($this->tileData($Iid)['controls'], 'id'));

        // Austausch unter demselben Namen, die neue USV versteht keine Kommandos für den Piepser
        $Control = json_decode(file_get_contents(__DIR__ . '/fixtures/nut_eaton.json'), true);
        $Control['ups']['eaton']['vars']['ups.serial'] = 'OTHER';
        $Control['ups']['eaton']['cmds'] = ['load.off'];
        file_put_contents(self::$ControlFile, json_encode($Control));
        $this->assertSame([true, ''], $this->call($Iid, 'RequestState'));
        $this->assertSame([], $this->tileData($Iid)['controls']);
        $this->assertFalse(HasAction(IPS_GetObjectIDByIdent('Beeper', $Iid)));
        $this->assertSame([], $this->Errors, print_r($this->Errors, true));
    }

    public function testNotReachableKeepsValues(): void
    {
        $this->serve();
        [$Iid] = $this->createInstance([]);
        $Socket = stream_socket_server('tcp://127.0.0.1:0');
        $ClosedPort = (int) explode(':', stream_socket_get_name($Socket, false))[1];
        fclose($Socket);
        IPS_SetProperty($Iid, 'Port', $ClosedPort);
        ob_start();
        IPS_ApplyChanges($Iid);
        $Output = ob_get_clean();
        $this->assertSame(201, IPS_GetInstance($Iid)['InstanceStatus']);
        $this->assertStringContainsString('NUT server not reachable', $Output);
        $this->assertSame('COMMLOST', $this->value($Iid, 'STATUS'));
        $this->assertFalse($this->value($Iid, 'UpsConnection'));
        $this->assertTrue($this->value($Iid, 'Online'));
        $this->assertSame(224.9, $this->value($Iid, 'InputVoltage'));
        $this->assertSame([], $this->Errors, print_r($this->Errors, true));
        $this->assertSame('NUT server not reachable', $this->tileData($Iid)['state']['key']);
    }

    public function testTruncatedAnswer(): void
    {
        $this->serve();
        [$Iid] = $this->createInstance(['UpsName' => self::Ups]);
        $this->serve(['mode' => 'truncate']);
        [$Result, $Output] = $this->call($Iid, 'RequestState');
        $this->assertFalse($Result);
        $this->assertSame(202, IPS_GetInstance($Iid)['InstanceStatus']);
        $this->assertStringContainsString('Incomplete answer from NUT server.', $Output);
        $this->assertSame(224.9, $this->value($Iid, 'InputVoltage'));
        $this->assertSame('COMMLOST', $this->value($Iid, 'STATUS'));
        $this->assertFalse($this->value($Iid, 'UpsConnection'));

        // Die nächste vollständige Antwort stellt beide Variablen wieder her
        $this->serve();
        $this->assertSame([true, ''], $this->call($Iid, 'RequestState'));
        $this->assertSame('OL', $this->value($Iid, 'STATUS'));
        $this->assertTrue($this->value($Iid, 'UpsConnection'));
    }

    public function testChunkedAnswer(): void
    {
        $this->serve(['mode' => 'chunked']);
        [$Iid, $Output] = $this->createInstance([]);
        $this->assertSame('', $Output);
        $this->assertSame(102, IPS_GetInstance($Iid)['InstanceStatus']);
        $this->assertSame(224.9, $this->value($Iid, 'InputVoltage'));
    }

    /**
     * Der Server ist erreichbar, sein Treiber hat aber keine Daten der USV: Instanz aktiv, Verbindung zur USV gestört.
     */
    public function testStaleData(): void
    {
        $this->serve();
        [$Iid] = $this->createInstance(['UpsName' => self::Ups]);
        $this->serve(['error' => 'DATA-STALE']);
        [$Result, $Output] = $this->call($Iid, 'RequestState');
        $this->assertTrue($Result);
        $this->assertSame('', $Output);
        $this->assertSame(102, IPS_GetInstance($Iid)['InstanceStatus']);
        $this->assertSame('COMMLOST', $this->value($Iid, 'STATUS'));
        $this->assertFalse($this->value($Iid, 'UpsConnection'));
        $this->assertSame(224.9, $this->value($Iid, 'InputVoltage'));
        $this->assertSame('Connection to UPS disturbed', $this->tileData($Iid)['state']['key']);

        $this->serve();
        [$Result] = $this->call($Iid, 'RequestState');
        $this->assertTrue($Result);
        $this->assertTrue($this->value($Iid, 'UpsConnection'));
        $this->assertSame('OL', $this->value($Iid, 'STATUS'));
    }

    public function testOnBattery(): void
    {
        $this->serve([], ['ups.status' => 'OB DISCHRG LB', 'battery.charge' => '12', 'ups.load' => '40', 'ups.realpower.nominal' => '700']);
        [$Iid] = $this->createInstance([]);
        $this->assertSame('OB DISCHRG LB', $this->value($Iid, 'STATUS'));
        $this->assertFalse($this->value($Iid, 'Online'));
        $this->assertTrue($this->value($Iid, 'OnBattery'));
        $this->assertTrue($this->value($Iid, 'BatteryLow'));
        $this->assertSame(280.0, $this->value($Iid, 'Power'));
        $Data = $this->tileData($Iid);
        $this->assertSame(['key' => 'Battery low', 'role' => 'error'], $Data['state']);
        $this->assertSame([['key' => 'On battery', 'role' => 'warning']], $Data['flags']);

        // Gemessene Wirkleistung hat Vorrang vor der berechneten
        $this->serve([], ['ups.load' => '40', 'ups.realpower.nominal' => '700', 'ups.realpower' => '301.4']);
        $this->call($Iid, 'RequestState');
        $this->assertSame(301.4, $this->value($Iid, 'Power'));
    }

    public function testStatusPresentation(): void
    {
        $this->serve();
        [$Iid] = $this->createInstance([]);
        $this->assertSame('OL', $this->value($Iid, 'STATUS'));
        $Presentation = IPS_GetVariable(IPS_GetObjectIDByIdent('STATUS', $Iid))['VariablePresentation'];
        PresentationSchema::Check($this, 'STATUS', VARIABLETYPE_STRING, $Presentation);
        $Captions = array_column(json_decode($Presentation['OPTIONS'], true), 'Caption', 'Value');
        $this->assertSame(array_merge(array_keys(UPS\NUT\Status::Texts), ['COMMLOST']), array_keys($Captions));
        $Locale = json_decode(file_get_contents(__DIR__ . '/../UPSNut/locale.json'), true)['translations']['de'];
        $Words = (new ReflectionClass(UPS\NUT\Status::class))->getConstants();
        foreach (UPS\NUT\Status::Texts as $Value => $Texts) {
            $this->assertSame([], array_diff(explode(' ', $Value), array_filter($Words, 'is_string')), $Value);
            foreach ($Texts as $Text) {
                $this->assertArrayHasKey($Text, $Locale, $Value);
            }
        }
        $this->assertArrayHasKey('No connection to the UPS', $Locale);
        $this->assertSame($Captions['OB LB'], $Captions['OB DISCHRG LB']);
        $Options = array_column(json_decode($Presentation['OPTIONS'], true), null, 'Value');
        foreach (['OL' => 0x19D400, 'OL CHRG' => 0x19D400, 'OL DISCHRG' => -1, 'CAL OL' => -1, 'OL CHRG TRIM' => -1, 'OL OVER' => 0xFF0000, 'OB DISCHRG' => 0xFF8000, 'OB DISCHRG LB' => 0xFF0000, 'COMMLOST' => 0xFF0000] as $Value => $Color) {
            $this->assertSame($Color, $Options[$Value]['ColorValue'], $Value);
            $this->assertSame($Color !== -1, $Options[$Value]['ColorActive'], $Value);
        }
    }

    public function testGroupsAndPresentations(): void
    {
        $this->serve([], ['ups.temperature' => '31.5', 'ups.realpower.nominal' => '700']);
        [$Iid] = $this->createInstance(['ShowSettings' => true, 'ShowDriverInfo' => true]);
        $Locale = json_decode(file_get_contents(__DIR__ . '/../UPSNut/locale.json'), true)['translations']['de'];
        $ByIdent = [];
        foreach (UPS\NUT\Fields::All as [$Ident, , , $Name]) {
            $ByIdent[$Ident] = $Name;
        }
        $this->assertCount(count(UPS\NUT\Fields::All), $ByIdent, 'Idents müssen eindeutig sein');
        $Positions = [];
        foreach (IPS_GetChildrenIDs($Iid) as $Vid) {
            $Object = IPS_GetObject($Vid);
            $Variable = IPS_GetVariable($Vid);
            $Ident = $Object['ObjectIdent'];
            $Positions[] = $Object['ObjectPosition'];
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_]+$/', $Ident);
            if (isset($ByIdent[$Ident])) {
                $this->assertArrayHasKey($ByIdent[$Ident], $Locale, $Ident);
            }
            $Presentation = $Variable['VariablePresentation'];
            if ($Presentation === []) {
                $this->assertSame(VARIABLETYPE_STRING, $Variable['VariableType'], $Ident);
                continue;
            }
            PresentationSchema::Check($this, $Ident, $Variable['VariableType'], $Presentation);
        }
        $this->assertSame(count($Positions), count(array_unique($Positions)), 'Positionen müssen eindeutig sein');
        $this->assertSame(187.0, $this->value($Iid, 'TransferLow'));
        $this->assertSame(20, $this->value($Iid, 'ShutdownDelay'));
        $this->assertSame('usbhid-ups', $this->value($Iid, 'DriverName'));
        $this->assertSame(31.5, $this->value($Iid, 'Temperature'));

        // Abschalten einer Gruppe entfernt ihre Variablen
        IPS_SetProperty($Iid, 'ShowSettings', false);
        IPS_ApplyChanges($Iid);
        $this->assertSame(0, (int) @IPS_GetObjectIDByIdent('TransferLow', $Iid));
        $this->assertGreaterThan(0, IPS_GetObjectIDByIdent('DriverName', $Iid));
    }

    public function testFormListsUpsUnits(): void
    {
        $this->serve();
        [$Iid] = $this->createInstance(['UpsName' => 'old']);
        $Form = json_decode(IPS_GetConfigurationForm($Iid), true);
        $Select = array_values(array_filter($Form['elements'], fn (array $Element): bool => ($Element['name'] ?? '') == 'UpsName'));
        $this->assertCount(1, $Select);
        $this->assertSame(['', self::Ups, 'old'], array_column($Select[0]['options'], 'value'));
        $this->assertSame('belkin (Belkin 1200 VA)', $Select[0]['options'][1]['caption']);
        // Das Passwort ist ein verdecktes Feld
        $this->assertStringContainsString('"type":"PasswordTextBox","name":"Password"', json_encode($Form));
    }

    public function testCommandsNeedUser(): void
    {
        $this->serve(['users' => ['admin' => 'secret']]);
        [$Iid] = $this->createInstance([]);
        [$Result, $Output] = $this->call($Iid, 'StartBatteryTest', false);
        $this->assertFalse($Result);
        $this->assertStringContainsString('No user configured.', $Output);
        $this->assertSame('', $this->log());
        $this->assertSame([], $this->tileData($Iid)['controls']);
    }

    public function testCommands(): void
    {
        $this->serve(['users' => ['admin' => 'secret']]);
        [$Iid] = $this->createInstance(['UpsName' => self::Ups, 'User' => 'admin', 'Password' => 'secret']);
        $this->assertSame([true, ''], $this->call($Iid, 'StartBatteryTest', false));
        $this->assertSame([true, ''], $this->call($Iid, 'StartBatteryTest', true));
        $this->assertSame([true, ''], $this->call($Iid, 'StopBatteryTest'));
        $this->assertSame([true, ''], $this->call($Iid, 'MuteBeeper'));
        $this->assertSame([true, ''], $this->call($Iid, 'SendCommand', 'beeper.on', ''));
        $this->assertSame(
            "INSTCMD belkin test.battery.start.quick\nINSTCMD belkin test.battery.start.deep\nINSTCMD belkin test.battery.stop\n"
            . "INSTCMD belkin beeper.mute\nINSTCMD belkin beeper.on\n",
            $this->log()
        );
        // Die Kachel bietet Selbsttest und Stummschalten an
        $this->assertSame(['test.battery.start.quick', 'beeper.mute'], array_column($this->tileData($Iid)['controls'], 'id'));
    }

    public function testWrongPassword(): void
    {
        $this->serve(['users' => ['admin' => 'secret']]);
        [$Iid] = $this->createInstance(['User' => 'admin', 'Password' => 'wrong']);
        [$Result, $Output] = $this->call($Iid, 'MuteBeeper');
        $this->assertFalse($Result);
        $this->assertStringContainsString('The NUT server rejects the login', $Output);
        $this->assertSame('', $this->log());
        // Lesen geht auch mit falschem Passwort
        $this->assertSame(102, IPS_GetInstance($Iid)['InstanceStatus']);
    }

    /**
     * Kritische Kommandos gehen nur über NUT_SendCommand und nur mit Freigabe, nie über die Kachel.
     */
    public function testCriticalCommandsAreLocked(): void
    {
        $this->serve(['users' => ['admin' => 'secret']]);
        [$Iid] = $this->createInstance(['User' => 'admin', 'Password' => 'secret']);
        foreach (['load.off', 'shutdown.return', 'shutdown.stayoff', 'driver.killpower', 'load.off.delay', 'shutdown.reboot'] as $Command) {
            [$Result, $Output] = $this->call($Iid, 'SendCommand', $Command, '');
            $this->assertFalse($Result, $Command);
            $this->assertStringContainsString('This command is locked.', $Output, $Command);
        }
        $this->assertSame('', $this->log());

        IPS_SetProperty($Iid, 'AllowCritical', true);
        IPS_ApplyChanges($Iid);
        ob_start();
        $this->intf($Iid)->RequestAction('TileCommand', 'load.off');
        ob_end_clean();
        $this->assertSame('', $this->log(), 'Die Kachel darf kein kritisches Kommando auslösen');
        $this->assertSame([true, ''], $this->call($Iid, 'SendCommand', 'load.off.delay', '30'));
        $this->assertSame("INSTCMD belkin load.off.delay \"30\"\n", $this->log());
    }

    public function testInvalidAndUnsupportedCommands(): void
    {
        $this->serve(['users' => ['admin' => 'secret']]);
        [$Iid] = $this->createInstance(['User' => 'admin', 'Password' => 'secret', 'AllowCritical' => true]);
        [$Result, $Output] = $this->call($Iid, 'SendCommand', "beeper.mute\nINSTCMD belkin load.off", '');
        $this->assertFalse($Result);
        $this->assertStringContainsString('Invalid command.', $Output);
        [$Result, $Output] = $this->call($Iid, 'SwitchOutlet', 1, false);
        $this->assertFalse($Result);
        $this->assertStringContainsString('The UPS does not support this command', $Output);
        [$Result, $Output] = $this->call($Iid, 'SwitchOutlet', 0, false);
        $this->assertFalse($Result);
        $this->assertStringContainsString('Invalid outlet number.', $Output);
        $this->assertSame('', $this->log());
    }

    public function testBeeperSwitch(): void
    {
        $this->serve(['users' => ['admin' => 'secret']]);
        [$Iid] = $this->createInstance(['User' => 'admin', 'Password' => 'secret']);
        $Vid = IPS_GetObjectIDByIdent('Beeper', $Iid);
        $this->assertTrue(HasAction($Vid));
        $this->assertSame(VARIABLE_PRESENTATION_SWITCH, IPS_GetVariable($Vid)['VariablePresentation']['PRESENTATION']);
        PresentationSchema::Check($this, 'Beeper', VARIABLETYPE_BOOLEAN, IPS_GetVariable($Vid)['VariablePresentation']);
        ob_start();
        $this->intf($Iid)->RequestAction('Beeper', false);
        $this->assertSame('', ob_get_clean());
        $this->assertFalse(GetValue($Vid));
        $this->assertSame("INSTCMD belkin beeper.disable\n", $this->log());

        // Ohne Benutzer wird aus dem Schalter wieder eine Anzeige
        IPS_SetProperty($Iid, 'User', '');
        IPS_ApplyChanges($Iid);
        $this->assertFalse(HasAction($Vid));
        $this->assertSame(VARIABLE_PRESENTATION_VALUE_PRESENTATION, IPS_GetVariable($Vid)['VariablePresentation']['PRESENTATION']);
    }

    /**
     * Ausgänge laut NUT-Dokumentation (outlet.<n>.status, .switchable, .desc); nicht an einer echten USV geprüft.
     */
    public function testOutlets(): void
    {
        $Vars = ['outlet.1.status' => 'on', 'outlet.1.switchable' => 'yes', 'outlet.1.desc' => 'Server', 'outlet.2.status' => 'off', 'outlet.2.switchable' => 'no'];
        $Commands = ['outlet.1.load.on', 'outlet.1.load.off', 'outlet.2.load.on', 'outlet.2.load.off'];
        $this->serve(['users' => ['admin' => 'secret']], $Vars, $Commands);
        [$Iid] = $this->createInstance(['User' => 'admin', 'Password' => 'secret']);
        $First = IPS_GetObjectIDByIdent('Outlet_1', $Iid);
        $Second = IPS_GetObjectIDByIdent('Outlet_2', $Iid);
        $this->assertSame('Server', IPS_GetName($First));
        $this->assertTrue(GetValue($First));
        $this->assertTrue(HasAction($First));
        $this->assertFalse(GetValue($Second));
        $this->assertFalse(HasAction($Second));
        ob_start();
        $this->intf($Iid)->RequestAction('Outlet_1', false);
        $this->assertSame('', ob_get_clean());
        $this->assertFalse(GetValue($First));
        $this->assertSame([true, ''], $this->call($Iid, 'SwitchOutlet', 1, true));
        $this->assertSame("INSTCMD belkin outlet.1.load.off\nINSTCMD belkin outlet.1.load.on\n", $this->log());
    }

    public function testTileAndArchive(): void
    {
        $this->serve([], ['ups.load' => '25', 'ups.realpower.nominal' => '700']);
        [$Iid] = $this->createInstance([]);
        $Data = $this->tileData($Iid);
        $this->assertSame(['key' => 'On mains', 'role' => 'ok'], $Data['state']);
        $this->assertSame(['charge' => 'BatteryCharge', 'load' => 'Load', 'runtime' => 'Runtime', 'power' => 'Power'], $Data['roles']);
        $Ids = array_column($Data['values'], 'id');
        $this->assertSame(['InputVoltage', 'OutputVoltage', 'InputFrequency', 'Load', 'Power'], array_slice($Ids, 0, 5));
        $On = array_column(array_filter($Data['values'], fn (array $Value): bool => $Value['on']), 'id');
        $this->assertSame(['InputVoltage', 'Load'], array_values($On));
        // Puffer der Graphen enthält nur Messwerte mit Graph
        $Intf = $this->intf($Iid);
        $Samples = unserialize((new ReflectionMethod($Intf, 'GetBuffer'))->invoke($Intf, 'Samples'));
        $this->assertSame([], array_diff(array_keys($Samples['Values']), array_keys(UPS\NUT\Fields::Series)));
        $this->assertSame([175.0], $Samples['Values']['Power']);

        IPS_CreateInstance('{43192F0B-135B-4CE7-A0A7-1475603F3060}');
        $Form = json_decode(IPS_GetConfigurationForm($Iid), true);
        $Buttons = array_values(array_filter($Form['actions'], fn (array $Action): bool => ($Action['name'] ?? '') == 'ArchiveButton'));
        $Checked = [];
        foreach ($Buttons[0]['popup']['items'] as $Item) {
            if (($Item['type'] == 'CheckBox') && $Item['value']) {
                $Checked[] = $Item['name'];
            }
        }
        $this->assertSame(['Archive_InputVoltage', 'Archive_Load', 'Archive_Power', 'Archive_BatteryCharge', 'Archive_Runtime'], $Checked);
        $this->assertStringContainsString('UPS_CONFIG', $Intf->GetVisualizationTile());
    }

    /**
     * Schreibt die Steuerdatei des Servers: die echte Antwort der Belkin, ergänzt um die Angaben des Tests.
     *
     * @param array<string, mixed>  $Extra    Weitere Angaben (mode, users, error).
     * @param array<string, string> $Vars     Zusätzliche oder geänderte Variablen der USV.
     * @param string[]              $Commands Zusätzliche Kommandos der USV.
     */
    private function serve(array $Extra = [], array $Vars = [], array $Commands = []): void
    {
        $Control = json_decode(file_get_contents(__DIR__ . '/fixtures/nut_belkin.json'), true);
        $Control['ups'][self::Ups]['vars'] = $Vars + $Control['ups'][self::Ups]['vars'];
        $Control['ups'][self::Ups]['cmds'] = array_merge($Control['ups'][self::Ups]['cmds'], $Commands);
        file_put_contents(self::$ControlFile, json_encode($Control + $Extra));
    }

    /**
     * @param array<string, mixed> $Configuration Zusätzliche Eigenschaften.
     *
     * @return array{0: int, 1: string} Instanz-ID und Ausgabe (Fehlermeldungen) beim Anlegen.
     */
    private function createInstance(array $Configuration): array
    {
        ob_start();
        $Iid = IPS_CreateInstance(self::ModuleID);
        IPS_SetConfiguration($Iid, json_encode($Configuration + ['Host' => '127.0.0.1', 'Port' => self::$Port, 'Timeout' => 2]));
        IPS_ApplyChanges($Iid);
        return [$Iid, ob_get_clean()];
    }

    /**
     * Ruft eine Instanz-Funktion auf.
     *
     * @return array{0: mixed, 1: string} Ergebnis und Ausgabe (Fehlermeldung).
     */
    private function call(int $Iid, string $Function, mixed ...$Arguments): array
    {
        ob_start();
        $Result = $this->intf($Iid)->$Function(...$Arguments);
        return [$Result, ob_get_clean()];
    }

    private function intf(int $Iid): object
    {
        return IPS\InstanceManager::getInstanceInterface($Iid);
    }

    private function tileData(int $Iid): array
    {
        $Intf = $this->intf($Iid);
        return (new ReflectionMethod($Intf, 'GetTileData'))->invoke($Intf);
    }

    /**
     * @return array{0: bool, 1: bool} [Panel aufgeklappt, Nennleistung änderbar]
     */
    private function expertPanel(int $Iid): array
    {
        $Form = json_decode($this->intf($Iid)->GetConfigurationForm(), true);
        $Panel = $Form['elements'][array_search('ExpertPanel', array_map(fn (array $Element): string => $Element['name'] ?? '', $Form['elements']))];
        return [$Panel['expanded'], array_column($Panel['items'], 'enabled', 'name')['NominalPower']];
    }

    private function value(int $Iid, string $Ident): mixed
    {
        return GetValue(IPS_GetObjectIDByIdent($Ident, $Iid));
    }

    private function log(): string
    {
        return is_file(self::$ControlFile . '.log') ? file_get_contents(self::$ControlFile . '.log') : '';
    }
}
