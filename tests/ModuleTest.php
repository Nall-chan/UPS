<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/PresentationSchema.php';
require_once __DIR__ . '/ProtocolTest.php';

use PHPUnit\Framework\TestCase;

/**
 * Prüft die Instanz gegen eine Nachbildung des Netzwerkdienstes von apcupsd (tests/FakeNisServer.php, eigener Prozess auf 127.0.0.1).
 * Die Testfälle entsprechen Abschnitt 10 der Vorlage.
 */
class ModuleTest extends TestCase
{
    private const ModuleID = '{85A59147-A3C6-4086-AFD2-01F3B47A1DED}';

    /** @var resource|null Prozess des nachgebildeten Dienstes. */
    private static $Process = null;

    private static int $Port = 0;

    private static string $ControlFile = '';

    /** @var array<int, array{0: int, 1: string}> Während des Tests gemeldete PHP-Fehler. */
    private array $Errors = [];

    public static function setUpBeforeClass(): void
    {
        self::$ControlFile = tempnam(sys_get_temp_dir(), 'nis');
        file_put_contents(self::$ControlFile, '{}');
        self::$Process = proc_open(
            [PHP_BINARY, __DIR__ . '/FakeNisServer.php', self::$ControlFile],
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
    }

    public function setUp(): void
    {
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/CoreStubs/library.json');
        parent::setUp();
        $this->assertGreaterThan(0, self::$Port, 'FakeNisServer läuft nicht');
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

    /**
     * Testfall 1: Normalbetrieb.
     */
    public function testNormalOperation(): void
    {
        $this->serve($this->statusLines());
        [$Iid, $Output] = $this->createInstance(['NominalPower' => 670]);
        $this->assertSame('', $Output);
        $this->assertSame([], $this->Errors, print_r($this->Errors, true));
        $this->assertSame(102, IPS_GetInstance($Iid)['InstanceStatus']);

        $this->assertSame('ONLINE', $this->value($Iid, 'STATUS'));
        $this->assertTrue($this->value($Iid, 'Online'));
        $this->assertFalse($this->value($Iid, 'OnBattery'));
        $this->assertFalse($this->value($Iid, 'BatteryLow'));
        $this->assertFalse($this->value($Iid, 'ReplaceBattery'));
        $this->assertFalse($this->value($Iid, 'Overload'));
        $this->assertTrue($this->value($Iid, 'UpsConnection'));
        $this->assertSame(233.0, $this->value($Iid, 'LINEV'));
        $this->assertSame(233.0, $this->value($Iid, 'OUTPUTV'));
        $this->assertSame(50.0, $this->value($Iid, 'LINEFREQ'));
        $this->assertSame(20.0, $this->value($Iid, 'LOADPCT'));
        $this->assertSame(134.0, $this->value($Iid, 'Power'));
        $this->assertSame(100.0, $this->value($Iid, 'BCHARGE'));
        $this->assertSame(4800, $this->value($Iid, 'TIMELEFT'));
        $this->assertSame(27.0, $this->value($Iid, 'BATTV'));
        $this->assertSame(24.0, $this->value($Iid, 'ITEMP'));
        $this->assertSame(0, $this->value($Iid, 'TONBATT'));
        $this->assertSame(0, $this->value($Iid, 'NUMXFERS'));
        $this->assertSame('OK', $this->value($Iid, 'SELFTEST'));
        $this->assertSame('Smart-UPS 1000 RM', $this->value($Iid, 'MODEL'));
        $this->assertGreaterThan(time() - 60, $this->value($Iid, 'DATE'));
        // Abgeschaltete Gruppen, fehlende Felder und Felder ohne Wert legen keine Variable an
        foreach (['LOTRANS', 'HOSTNAME', 'STATFLAG', 'XONBATT', 'XOFFBATT', 'NOMPOWER', 'LastEvent', 'APC', 'END APC'] as $Ident) {
            $this->assertSame(0, (int) @IPS_GetObjectIDByIdent($Ident, $Iid), $Ident);
        }
    }

    /**
     * Ohne Nennleistung (weder NOMPOWER noch Eigenschaft) gibt es keine Leistung; NOMPOWER hat Vorrang vor der Eigenschaft.
     */
    /**
     * Fehlt NOMPOWER, sind die Experteneinstellungen aufgeklappt; sonst ist die Nennleistung gesperrt.
     */
    public function testExpertPanel(): void
    {
        [$Iid] = $this->createInstance([]);
        $this->assertSame([true, true], $this->expertPanel($Iid));
        $this->serve($this->statusLines(['NOMPOWER' => '670 Watts']));
        $this->intf($Iid)->RequestState();
        $this->assertSame([false, false], $this->expertPanel($Iid));
        // Ohne Antwort seit dem Übernehmen ist nichts bekannt: zugeklappt und änderbar
        IPS_SetProperty($Iid, 'Host', '');
        IPS_ApplyChanges($Iid);
        $this->assertSame([false, true], $this->expertPanel($Iid));
    }

    public function testPower(): void
    {
        $this->serve($this->statusLines());
        [$Iid] = $this->createInstance([]);
        $this->assertSame(0, (int) @IPS_GetObjectIDByIdent('Power', $Iid));

        $this->serve($this->statusLines(['NOMPOWER' => '1000 Watts']));
        IPS_SetProperty($Iid, 'NominalPower', 670);
        IPS_ApplyChanges($Iid);
        $this->assertSame(200.0, $this->value($Iid, 'Power'));
        $this->assertSame(1000.0, $this->value($Iid, 'NOMPOWER'));
    }

    /**
     * Testfall 2: Host nicht erreichbar. Instanz auf Fehler, Werte bleiben stehen, kein PHP-Fehler.
     */
    public function testNotReachable(): void
    {
        $this->serve($this->statusLines());
        [$Iid] = $this->createInstance([]);
        $this->assertSame(233.0, $this->value($Iid, 'LINEV'));

        // Ein Port, auf dem nichts lauscht
        $Socket = stream_socket_server('tcp://127.0.0.1:0');
        $ClosedPort = (int) explode(':', stream_socket_get_name($Socket, false))[1];
        fclose($Socket);
        IPS_SetProperty($Iid, 'Port', $ClosedPort);
        IPS_SetProperty($Iid, 'Timeout', 1);
        $this->Errors = [];
        ob_start();
        IPS_ApplyChanges($Iid);
        $Result = $this->intf($Iid)->RequestState();
        $Output = ob_get_clean();

        $this->assertFalse($Result);
        $this->assertStringContainsString($this->intf($Iid)->Translate('apcupsd not reachable'), $Output);
        $this->assertSame([], $this->Errors, print_r($this->Errors, true));
        $this->assertSame(201, IPS_GetInstance($Iid)['InstanceStatus']);
        $this->assertSame(233.0, $this->value($Iid, 'LINEV'));
        $this->assertSame('COMMLOST', $this->value($Iid, 'STATUS'));
        $this->assertFalse($this->value($Iid, 'UpsConnection'));
        $this->assertTrue($this->value($Iid, 'Online'));

        // Nach der Rückkehr wird die Instanz wieder aktiv
        IPS_SetProperty($Iid, 'Port', self::$Port);
        IPS_ApplyChanges($Iid);
        $this->assertSame(102, IPS_GetInstance($Iid)['InstanceStatus']);
        $this->assertSame('ONLINE', $this->value($Iid, 'STATUS'));
    }

    /**
     * Testfall 3: Die Verbindung bricht mitten in der Antwort ab. Die Antwort wird verworfen.
     */
    public function testTruncatedAnswer(): void
    {
        $this->serve($this->statusLines());
        [$Iid] = $this->createInstance([]);

        $this->serve($this->statusLines(['LINEV' => '111.0 Volts', 'STATUS' => 'ONBATT', 'STATFLAG' => '0x05060010']), 'truncate');
        ob_start();
        $Result = $this->intf($Iid)->RequestState();
        $Output = ob_get_clean();
        $this->assertFalse($Result);
        $this->assertSame($this->intf($Iid)->Translate('Incomplete answer from apcupsd.') . PHP_EOL, $Output);
        $this->assertSame(202, IPS_GetInstance($Iid)['InstanceStatus']);
        $this->assertSame(233.0, $this->value($Iid, 'LINEV'));
        $this->assertSame('COMMLOST', $this->value($Iid, 'STATUS'));
        $this->assertFalse($this->value($Iid, 'UpsConnection'));
        $this->assertTrue($this->value($Iid, 'Online'));
        $this->assertSame([], $this->Errors, print_r($this->Errors, true));
    }

    /**
     * Eine Antwort ohne END APC wird verworfen, auch wenn sie formal abgeschlossen ist.
     */
    public function testAnswerWithoutEndIsDiscarded(): void
    {
        $this->serve($this->statusLines());
        [$Iid] = $this->createInstance([]);
        $Lines = $this->statusLines(['LINEV' => '111.0 Volts']);
        array_pop($Lines);
        $this->serve($Lines);
        ob_start();
        $this->assertFalse($this->intf($Iid)->RequestState());
        ob_end_clean();
        $this->assertSame(202, IPS_GetInstance($Iid)['InstanceStatus']);
        $this->assertSame(233.0, $this->value($Iid, 'LINEV'));
    }

    /**
     * Testfall 4: apcupsd antwortet, hat aber die USV verloren. Instanz bleibt aktiv, „Verbindung zur USV“ gestört.
     */
    public function testCommLost(): void
    {
        $this->serve($this->statusLines(['STATUS' => 'COMMLOST', 'STATFLAG' => '0x05000100']));
        [$Iid, $Output] = $this->createInstance([]);
        $this->assertSame('', $Output);
        $this->assertSame(102, IPS_GetInstance($Iid)['InstanceStatus']);
        $this->assertSame('COMMLOST', $this->value($Iid, 'STATUS'));
        $this->assertFalse($this->value($Iid, 'UpsConnection'));
        $this->assertFalse($this->value($Iid, 'Online'));

        $this->serve($this->statusLines());
        $this->assertTrue($this->intf($Iid)->RequestState());
        $this->assertTrue($this->value($Iid, 'UpsConnection'));
        $this->assertTrue($this->value($Iid, 'Online'));
    }

    /**
     * Veraltete Daten (DATE liegt zu weit zurück) gelten als gestörte Verbindung zur USV.
     */
    public function testOutdatedData(): void
    {
        $this->serve($this->statusLines(['DATE' => date('Y-m-d H:i:s O', time() - 3600)]));
        [$Iid] = $this->createInstance([]);
        $this->assertSame(102, IPS_GetInstance($Iid)['InstanceStatus']);
        $this->assertFalse($this->value($Iid, 'UpsConnection'));
        $this->assertSame('COMMLOST', $this->value($Iid, 'STATUS'));

        // Mit 0 wird das Alter nicht geprüft
        IPS_SetProperty($Iid, 'MaxDataAge', 0);
        IPS_ApplyChanges($Iid);
        $this->assertTrue($this->value($Iid, 'UpsConnection'));
        $this->assertSame('ONLINE', $this->value($Iid, 'STATUS'));
    }

    /**
     * Testfall 5: Zustände aus STATFLAG.
     */
    public function testOnBattery(): void
    {
        $this->serve($this->statusLines(['STATUS' => 'ONBATT', 'STATFLAG' => '0x05060010', 'XONBATT' => '2026-12-27 11:00:00 +0100']));
        [$Iid] = $this->createInstance([]);
        $this->assertSame('ONBATT', $this->value($Iid, 'STATUS'));
        $this->assertFalse($this->value($Iid, 'Online'));
        $this->assertTrue($this->value($Iid, 'OnBattery'));
        $this->assertFalse($this->value($Iid, 'BatteryLow'));
        $this->assertTrue($this->value($Iid, 'UpsConnection'));
        $this->assertSame(gmmktime(10, 0, 0, 12, 27, 2026), $this->value($Iid, 'XONBATT'));

        $this->serve($this->statusLines(['STATUS' => 'ONBATT LOWBATT', 'STATFLAG' => '0x05060050']));
        $this->assertTrue($this->intf($Iid)->RequestState());
        $this->assertSame('ONBATT LOWBATT', $this->value($Iid, 'STATUS'));
        $this->assertTrue($this->value($Iid, 'OnBattery'));
        $this->assertTrue($this->value($Iid, 'BatteryLow'));

        // Ohne STATFLAG werden die Zustände aus den Wörtern von STATUS gebildet
        $this->serve($this->statusLines(['STATUS' => 'ONLINE REPLACEBATT', 'STATFLAG' => null]));
        $this->assertTrue($this->intf($Iid)->RequestState());
        $this->assertTrue($this->value($Iid, 'Online'));
        $this->assertFalse($this->value($Iid, 'OnBattery'));
        $this->assertFalse($this->value($Iid, 'BatteryLow'));
        $this->assertTrue($this->value($Iid, 'ReplaceBattery'));
    }

    /**
     * Testfall 6 und 7: Felder fehlen oder kommen neu dazu, Werte N/A. Kein Fehler, keine gelöschten Variablen, Werte bleiben.
     */
    public function testFieldsComeAndGo(): void
    {
        $this->serve($this->statusLines(['XONBATT' => '2026-12-27 11:00:00 +0100', 'XOFFBATT' => '2026-12-27 11:05:00 +0100']));
        [$Iid] = $this->createInstance([]);
        $Children = IPS_GetChildrenIDs($Iid);
        $XOnBatt = $this->value($Iid, 'XONBATT');
        $XOffBatt = $this->value($Iid, 'XOFFBATT');

        $this->serve($this->statusLines(['XONBATT' => null, 'XOFFBATT' => 'N/A', 'ITEMP' => null, 'LINEV' => 'N/A', 'NEWFIELD' => '1', 'BCHARGE' => '90.0 Percent']));
        $this->Errors = [];
        ob_start();
        $Result = $this->intf($Iid)->RequestState();
        $Output = ob_get_clean();
        $this->assertTrue($Result);
        $this->assertSame('', $Output);
        $this->assertSame([], $this->Errors, print_r($this->Errors, true));
        $this->assertEqualsCanonicalizing($Children, IPS_GetChildrenIDs($Iid));
        $this->assertSame($XOnBatt, $this->value($Iid, 'XONBATT'));
        $this->assertSame($XOffBatt, $this->value($Iid, 'XOFFBATT'));
        $this->assertSame(24.0, $this->value($Iid, 'ITEMP'));
        $this->assertSame(233.0, $this->value($Iid, 'LINEV'));
        $this->assertSame(90.0, $this->value($Iid, 'BCHARGE'));

        // Auch ApplyChanges löscht keine Variablen von Feldern, die gerade fehlen
        IPS_ApplyChanges($Iid);
        $this->assertEqualsCanonicalizing($Children, IPS_GetChildrenIDs($Iid));
    }

    /**
     * Testfall 8: Zeile mit genau 10 Zeichen und Antwort in mehreren TCP-Stücken.
     */
    public function testChunkedAnswer(): void
    {
        $Lines = $this->statusLines();
        array_splice($Lines, 5, 0, ['TENCHARS:']);
        $this->assertSame(9, strlen($Lines[5]));
        $this->serve($Lines, 'chunked');
        [$Iid, $Output] = $this->createInstance(['ShowSettings' => true, 'ShowDaemonInfo' => true]);
        $this->assertSame('', $Output);
        $this->assertSame(102, IPS_GetInstance($Iid)['InstanceStatus']);
        $this->assertSame(233.0, $this->value($Iid, 'LINEV'));
        $this->assertSame('618.3.I', $this->value($Iid, 'FIRMWARE'));
        $this->assertSame(253.0, $this->value($Iid, 'HITRANS'));
        $this->assertSame(12000, $this->value($Iid, 'DWAKE'));
        $this->assertSame('upshost', $this->value($Iid, 'HOSTNAME'));
        $this->assertSame(0x05000008, $this->value($Iid, 'STATFLAG'));
    }

    /**
     * Das letzte Ereignis wird nur gelesen, wenn es eingeschaltet ist.
     */
    public function testEvents(): void
    {
        $this->serve($this->statusLines(), 'normal', ProtocolTest::fixtureLines('events.txt'));
        [$Iid] = $this->createInstance(['ReadEvents' => true]);
        $this->assertSame('apcupsd 3.14.14 (31 May 2016) debian startup succeeded', $this->value($Iid, 'LastEvent'));
        $this->assertSame(gmmktime(8, 16, 45, 12, 27, 2026), $this->value($Iid, 'LastEventTime'));
    }

    /**
     * Abgeschaltete Gruppen entfernen ihre Variablen, Messwerte bleiben.
     */
    public function testGroups(): void
    {
        $this->serve($this->statusLines());
        [$Iid] = $this->createInstance(['ShowSettings' => true]);
        $this->assertGreaterThan(0, (int) @IPS_GetObjectIDByIdent('LOTRANS', $Iid));
        $this->assertGreaterThan(0, (int) @IPS_GetObjectIDByIdent('MODEL', $Iid));
        IPS_SetProperty($Iid, 'ShowSettings', false);
        IPS_SetProperty($Iid, 'ShowDeviceInfo', false);
        IPS_ApplyChanges($Iid);
        $this->assertSame(0, (int) @IPS_GetObjectIDByIdent('LOTRANS', $Iid));
        $this->assertSame(0, (int) @IPS_GetObjectIDByIdent('MODEL', $Iid));
        $this->assertSame(233.0, $this->value($Iid, 'LINEV'));
    }

    /**
     * Ohne Host ist die Instanz inaktiv und fragt nicht ab; der Timer folgt dem Intervall.
     */
    public function testInactiveAndTimer(): void
    {
        ob_start();
        $Iid = IPS_CreateInstance(self::ModuleID);
        $Output = ob_get_clean();
        $this->assertSame('', $Output);
        $this->assertSame(104, IPS_GetInstance($Iid)['InstanceStatus']);
        $Intf = $this->intf($Iid);
        $GetTimerInterval = new ReflectionMethod($Intf, 'GetTimerInterval');
        $this->assertSame(0, $GetTimerInterval->invoke($Intf, 'RequestState'));
        $this->assertSame(3551, IPS_GetProperty($Iid, 'Port'));
        $this->assertSame(30, IPS_GetProperty($Iid, 'Interval'));

        $this->serve($this->statusLines());
        IPS_SetProperty($Iid, 'Host', '127.0.0.1');
        IPS_SetProperty($Iid, 'Port', self::$Port);
        IPS_SetProperty($Iid, 'Interval', 45);
        IPS_ApplyChanges($Iid);
        $this->assertSame(102, IPS_GetInstance($Iid)['InstanceStatus']);
        $this->assertSame(45000, $GetTimerInterval->invoke($Intf, 'RequestState'));
    }

    /**
     * Der Wert von STATUS bleibt wie von apcupsd geliefert, die Darstellung zeigt den übersetzten Text.
     */
    public function testStatusPresentation(): void
    {
        $this->serve($this->statusLines());
        [$Iid] = $this->createInstance([]);
        $this->assertSame('ONLINE', $this->value($Iid, 'STATUS'));
        $Presentation = IPS_GetVariable(IPS_GetObjectIDByIdent('STATUS', $Iid))['VariablePresentation'];
        PresentationSchema::Check($this, 'STATUS', VARIABLETYPE_STRING, $Presentation);
        $Captions = array_column(json_decode($Presentation['OPTIONS'], true), 'Caption', 'Value');
        $this->assertSame(array_merge(array_keys(UPS\Apcupsd\StatFlag::StatusTexts), ['COMMLOST']), array_keys($Captions));
        $Locale = json_decode(file_get_contents(__DIR__ . '/../UPSApcupsd/locale.json'), true)['translations']['de'];
        foreach (UPS\Apcupsd\StatFlag::StatusTexts as $Value => $Texts) {
            $this->assertSame([], array_diff(explode(' ', $Value), array_keys(UPS\Apcupsd\StatFlag::StatusWords)), $Value);
            foreach ($Texts as $Text) {
                $this->assertArrayHasKey($Text, $Locale, $Value);
            }
        }
        $this->assertArrayHasKey('No connection to the UPS', $Locale);
        $this->assertSame(implode(', ', array_map([$this->intf($Iid), 'Translate'], ['On battery', 'Battery low'])), $Captions['ONBATT LOWBATT']);
        $Options = array_column(json_decode($Presentation['OPTIONS'], true), null, 'Value');
        foreach (['ONLINE' => 0x19D400, 'CAL ONLINE' => -1, 'TRIM ONLINE' => -1, 'ONLINE REPLACEBATT' => 0xFF0000, 'ONBATT' => 0xFF8000, 'ONBATT LOWBATT' => 0xFF0000, 'COMMLOST' => 0xFF0000] as $Value => $Color) {
            $this->assertSame($Color, $Options[$Value]['ColorValue'], $Value);
            $this->assertSame($Color !== -1, $Options[$Value]['ColorActive'], $Value);
        }
    }

    /**
     * Das Ergebnis des Selbsttests behält den Wert von apcupsd, angezeigt wird der übersetzte Text mit Farbe bei Problemen.
     */
    public function testSelfTestPresentation(): void
    {
        $this->serve($this->statusLines(['SELFTEST' => 'BT']));
        [$Iid] = $this->createInstance([]);
        $this->assertSame('BT', $this->value($Iid, 'SELFTEST'));
        $Presentation = IPS_GetVariable(IPS_GetObjectIDByIdent('SELFTEST', $Iid))['VariablePresentation'];
        PresentationSchema::Check($this, 'SELFTEST', VARIABLETYPE_STRING, $Presentation);
        $Options = array_column(json_decode($Presentation['OPTIONS'], true), null, 'Value');
        $Locale = json_decode(file_get_contents(__DIR__ . '/../UPSApcupsd/locale.json'), true)['translations']['de'];
        $Colors = ['OK' => -1, 'WN' => 0xFF8000, 'NG' => 0xFF0000, 'BT' => 0xFF0000, 'IP' => -1, 'NO' => -1, '??' => -1];
        $this->assertSame(array_keys($Colors), array_keys($Options));
        foreach ($Colors as $Value => $Color) {
            $this->assertArrayHasKey(UPS\Apcupsd\SelfTest::Texts[$Value], $Locale);
            $this->assertSame($this->intf($Iid)->Translate(UPS\Apcupsd\SelfTest::Texts[$Value]), $Options[$Value]['Caption']);
            $this->assertSame($Color, $Options[$Value]['ColorValue'], $Value);
            $this->assertSame($Color !== -1, $Options[$Value]['ColorActive'], $Value);
        }
    }

    /**
     * Jede Darstellung darf nur Parameter verwenden, die die SDK-Doku für Darstellung und Variablentyp nennt,
     * und jede Variable trägt einen übersetzten Namen.
     */
    public function testPresentationsAndNames(): void
    {
        $Fields = UPS\Apcupsd\Fields::All;
        $Overrides = ['NOMPOWER' => '1000 Watts', 'XONBATT' => '2026-12-27 11:00:00 +0100', 'XOFFBATT' => '2026-12-27 11:05:00 +0100'];
        $this->serve($this->statusLines($Overrides), 'normal', ProtocolTest::fixtureLines('events.txt'));
        [$Iid] = $this->createInstance(['ShowSettings' => true, 'ShowDaemonInfo' => true, 'ReadEvents' => true]);
        $Locale = json_decode(file_get_contents(__DIR__ . '/../UPSApcupsd/locale.json'), true)['translations']['de'];

        $Idents = [];
        $Positions = [];
        foreach (IPS_GetChildrenIDs($Iid) as $Vid) {
            $Object = IPS_GetObject($Vid);
            $Variable = IPS_GetVariable($Vid);
            $Ident = $Object['ObjectIdent'];
            $Idents[] = $Ident;
            $Positions[] = $Object['ObjectPosition'];
            if (isset($Fields[$Ident])) {
                $this->assertSame($this->intf($Iid)->Translate($Fields[$Ident][2]), $Object['ObjectName'], $Ident);
                $this->assertArrayHasKey($Fields[$Ident][2], $Locale, $Ident);
            }
            $Presentation = $Variable['VariablePresentation'];
            if ($Presentation === []) {
                $this->assertSame(VARIABLETYPE_STRING, $Variable['VariableType'], $Ident);
                continue;
            }
            PresentationSchema::Check($this, $Ident, $Variable['VariableType'], $Presentation);
            foreach (['OPTIONS', 'INTERVALS'] as $List) {
                if (isset($Presentation[$List])) {
                    $this->assertIsString($Presentation[$List], $Ident);
                }
            }
        }
        // Alle Felder der Antwort sind als Variable vorhanden, dazu Zustände, Leistung und Ereignis
        $Expected = array_merge(
            array_keys($Fields),
            ['STATUS', 'Online', 'OnBattery', 'BatteryLow', 'ReplaceBattery', 'Overload', 'UpsConnection', 'Power', 'LastEvent', 'LastEventTime']
        );
        $this->assertEqualsCanonicalizing($Expected, $Idents);
        $this->assertSame(count($Positions), count(array_unique($Positions)), 'Positionen müssen eindeutig sein');
    }

    /**
     * Kachel: Zustand, Messwerte mit Vorauswahl der Graphen und Zeiträume.
     */
    public function testTileData(): void
    {
        $this->serve($this->statusLines());
        [$Iid] = $this->createInstance(['NominalPower' => 670]);
        $this->assertSame(2, IPS_GetInstance($Iid)['InstanceVisualizationType']);
        $Data = $this->tileData($Iid);
        $this->assertSame(['key' => 'On mains', 'role' => 'ok'], $Data['state']);
        $this->assertSame([], $Data['flags']);
        $this->assertNull($Data['event']);
        $this->assertGreaterThan(time() - 60, $Data['updated']);
        $this->assertSame(['2h', '2d', '30d', '365d'], array_column($Data['ranges'], 'key'));

        $Values = array_column($Data['values'], null, 'id');
        // Reihenfolge wie die Statusvariablen, die Leistung hinter der Auslastung
        $this->assertSame(['LINEV', 'OUTPUTV', 'LINEFREQ', 'LOADPCT', 'Power', 'BCHARGE', 'TIMELEFT', 'BATTV', 'ITEMP'], array_slice(array_keys($Values), 0, 9));
        $this->assertSame(['LINEV', 'LOADPCT'], array_keys(array_filter(array_column($Data['values'], 'on', 'id'))));
        $this->assertSame(['id' => 'LOADPCT', 'name' => 'Load', 'chart' => true, 'on' => true, 'value' => 20.0, 'suffix' => '%', 'digits' => 1], array_diff_key($Values['LOADPCT'], ['text' => 0]));
        $this->assertSame(134.0, $Values['Power']['value']);
        $this->assertSame('W', $Values['Power']['suffix']);
        // Die Restlaufzeit ist eine Dauer in Sekunden, der Graph zeigt Minuten
        $this->assertSame(80.0, $Values['TIMELEFT']['value']);
        $this->assertSame('min', $Values['TIMELEFT']['suffix']);
        $this->assertSame(VARIABLE_PRESENTATION_DURATION, IPS_GetVariable(IPS_GetObjectIDByIdent('TIMELEFT', $Iid))['VariablePresentation']['PRESENTATION']);
        // Texte und Zeitpunkte sind Messwerte ohne Graph; Stammdaten gehören nicht in die Kachel
        $this->assertFalse($Values['SELFTEST']['chart']);
        $this->assertFalse($Values['DATE']['chart']);
        $this->assertArrayNotHasKey('MODEL', $Values);
        foreach ($Data['values'] as $Value) {
            $this->assertIsString($Value['text'], $Value['id']);
            $this->assertNotSame('', $Value['text'], $Value['id']);
        }
        $this->assertSame([], $this->Errors, print_r($this->Errors, true));
    }

    /**
     * Kachel: Der dringendste Zustand ist der Zustand der USV, weitere erscheinen als Kennzeichen.
     */
    public function testTileStates(): void
    {
        $this->serve($this->statusLines(['STATUS' => 'ONBATT LOWBATT REPLACEBATT', 'STATFLAG' => null]));
        [$Iid] = $this->createInstance(['ReadEvents' => true]);
        $Data = $this->tileData($Iid);
        $this->assertSame(['key' => 'Battery low', 'role' => 'error'], $Data['state']);
        $this->assertSame([['key' => 'On battery', 'role' => 'warning'], ['key' => 'Replace battery', 'role' => 'warning']], $Data['flags']);

        $this->serve($this->statusLines(['STATUS' => 'COMMLOST', 'STATFLAG' => null]), 'normal', ProtocolTest::fixtureLines('events.txt'));
        $this->intf($Iid)->RequestState();
        $Data = $this->tileData($Iid);
        $this->assertSame(['key' => 'Connection to UPS disturbed', 'role' => 'error'], $Data['state']);
        $this->assertNotSame('', $Data['event']['text']);
        $this->assertNotSame('', $Data['event']['time']);

        // Unbekannter Zustand: Text von apcupsd
        $this->serve($this->statusLines(['STATUS' => 'CAL', 'STATFLAG' => null]));
        $this->intf($Iid)->RequestState();
        $this->assertSame(['key' => 'CAL', 'role' => 'neutral'], $this->tileData($Iid)['state']);

        // Ohne Antwort zeigt die Kachel den Fehler der Instanz und keine Kennzeichen, die Werte bleiben
        $this->serve($this->statusLines(['STATUS' => 'ONBATT', 'STATFLAG' => null]), 'truncate');
        ob_start();
        $this->intf($Iid)->RequestState();
        ob_end_clean();
        $Data = $this->tileData($Iid);
        $this->assertSame(['key' => 'Incomplete answer from apcupsd', 'role' => 'error'], $Data['state']);
        $this->assertSame([], $Data['flags']);
        $this->assertNotEmpty($Data['values']);

        IPS_SetProperty($Iid, 'Host', '');
        IPS_ApplyChanges($Iid);
        $this->assertSame(['key' => 'Inactive', 'role' => 'neutral'], $this->tileData($Iid)['state']);
    }

    /**
     * Kachel: Jede Abfrage ergänzt den Puffer der Graphen; er bleibt beim Übernehmen der Konfiguration erhalten.
     */
    public function testTileSamples(): void
    {
        $this->serve($this->statusLines());
        [$Iid] = $this->createInstance(['NominalPower' => 670]);
        $Samples = $this->intf($Iid)->Samples;
        $this->assertCount(1, $Samples['Time']);
        $this->assertEqualsCanonicalizing(array_keys(UPS\Apcupsd\Fields::Series), array_keys($Samples['Values']));
        $this->assertSame([20.0], $Samples['Values']['LOADPCT']);
        $this->assertSame([134.0], $Samples['Values']['Power']);
        $this->assertSame([80.0], $Samples['Values']['TIMELEFT']);
        IPS_ApplyChanges($Iid);
        $this->assertSame([20.0], $this->intf($Iid)->Samples['Values']['LOADPCT']);
        // Ein Feld ohne Wert ergibt eine Lücke im Graphen
        $Samples['Time'][0] -= 60;
        $this->intf($Iid)->Samples = $Samples;
        $this->serve($this->statusLines(['ITEMP' => 'N/A', 'LOADPCT' => '25.0 Percent']));
        $this->intf($Iid)->RequestState();
        $Samples = $this->intf($Iid)->Samples;
        $this->assertSame([20.0, 25.0], $Samples['Values']['LOADPCT']);
        $this->assertSame([24.0, null], $Samples['Values']['ITEMP']);
    }

    /**
     * Die Kachel wird ausgeliefert, ohne Platzhalter und mit eingebetteten Daten.
     */
    public function testTileHtml(): void
    {
        $this->serve($this->statusLines());
        [$Iid] = $this->createInstance([]);
        $Html = $this->intf($Iid)->GetVisualizationTile();
        foreach (['/*CONFIG*/', '/*STYLE*/', '/*CORE*/', '/*MODULE*/'] as $Placeholder) {
            $this->assertStringNotContainsString($Placeholder, $Html);
        }
        $this->assertStringContainsString('window.UPS_CONFIG = {"instance":' . $Iid, $Html);
        $this->assertStringContainsString('"key":"On mains"', $Html);
        $this->assertStringContainsString('UPS.render', $Html);
        $this->assertStringContainsString('"Measurements":', $Html);
    }

    /**
     * Aktionen der Kachel erzeugen keine Fehlermeldung der Visu: Fehler erscheinen als Hinweis in der Kachel.
     */
    public function testTileActionsAreQuiet(): void
    {
        $this->serve($this->statusLines());
        [$Iid] = $this->createInstance([]);
        $ArchiveID = IPS_CreateInstance('{43192F0B-135B-4CE7-A0A7-1475603F3060}');
        $VariableID = IPS_GetObjectIDByIdent('LOADPCT', $Iid);
        AC_SetLoggingStatus($ArchiveID, $VariableID, true);
        AC_StubsAddAggregatedValues($ArchiveID, $VariableID, 5, [['TimeStamp' => time() - 600, 'Duration' => 300, 'Avg' => 20.0]]);
        ob_start();
        $Intf = $this->intf($Iid);
        $Intf->RequestAction('TileReload', true);
        $Intf->RequestAction('TileHistory', '2h|LOADPCT,LINEV');
        $Intf->RequestAction('TileHistory', '2d|LOADPCT,LINEV');
        // Archiviert, aber ohne Daten in dieser Stufe (die Nachbildung des Archivs wirft dann eine Ausnahme)
        $Intf->RequestAction('TileHistory', '30d|LOADPCT');
        $Intf->RequestAction('TileHistory', 'gibtsnicht');
        $this->serve([], 'truncate');
        $Intf->RequestAction('TileRefresh', true);
        $this->assertSame('', ob_get_clean());
        $this->assertSame(202, IPS_GetInstance($Iid)['InstanceStatus']);
        $this->assertSame([], $this->Errors, print_r($this->Errors, true));

        ob_start();
        $Intf->RequestAction('Unbekannt', true);
        $this->assertStringContainsString('Unbekannt', ob_get_clean());
    }

    /**
     * Formular: Das Popup bietet die Messwerte der Graphen an, die es gibt und die noch nicht archiviert werden.
     * Eingeschaltet wird nur, was der Nutzer wählt.
     */
    public function testArchiveButton(): void
    {
        $this->serve($this->statusLines(['ITEMP' => null]));
        [$Iid] = $this->createInstance(['NominalPower' => 670]);
        // Ohne Archivsteuerung gibt es nichts zu wählen
        $Popup = $this->archivePopup($Iid);
        $this->assertSame(['Label'], array_column($Popup['items'], 'type'));
        $this->assertArrayNotHasKey('buttons', $Popup);

        $ArchiveID = IPS_CreateInstance('{43192F0B-135B-4CE7-A0A7-1475603F3060}');
        AC_SetLoggingStatus($ArchiveID, IPS_GetObjectIDByIdent('LOADPCT', $Iid), true);
        $Popup = $this->archivePopup($Iid);
        $this->assertSame('Enable archiving for the charts', $Popup['caption']);
        $Boxes = array_column(array_filter($Popup['items'], fn (array $Item): bool => $Item['type'] == 'CheckBox'), 'value', 'name');
        // ITEMP liefert diese USV nicht, LOADPCT wird schon archiviert
        $this->assertSame([
            'Archive_LINEV'    => true,
            'Archive_OUTPUTV'  => false,
            'Archive_LINEFREQ' => false,
            'Archive_Power'    => true,
            'Archive_BCHARGE'  => true,
            'Archive_TIMELEFT' => true,
            'Archive_BATTV'    => false
        ], $Boxes);
        $this->assertCount(1, $Popup['buttons']);
        $OnClick = $Popup['buttons'][0]['onClick'];
        $this->assertStringContainsString("IPS_RequestAction(\$id, 'EnableArchiving'", $OnClick);
        foreach (array_keys($Boxes) as $Name) {
            $this->assertStringContainsString('$' . $Name, $OnClick);
        }
        $this->assertStringContainsString("echo 'MESSAGE:", $OnClick);
        // Jede Beschriftung des Popups ist übersetzt
        $Locale = json_decode(file_get_contents(__DIR__ . '/../UPSApcupsd/locale.json'), true)['translations']['de'];
        array_walk_recursive($Popup, function (mixed $Value, int|string $Key) use ($Locale): void
        {
            if ($Key === 'caption') {
                $this->assertArrayHasKey($Value, $Locale);
            }
        });

        ob_start();
        $this->intf($Iid)->RequestAction('EnableArchiving', 'LINEV,Power,MODEL,gibtsnicht');
        $this->assertSame('', ob_get_clean());
        foreach (['LINEV' => true, 'Power' => true, 'LOADPCT' => true, 'BCHARGE' => false, 'OUTPUTV' => false, 'MODEL' => false] as $Ident => $Logged) {
            $this->assertSame($Logged, AC_GetLoggingStatus($ArchiveID, IPS_GetObjectIDByIdent($Ident, $Iid)), $Ident);
        }
        $Names = array_column($this->archivePopup($Iid)['items'], 'name');
        $this->assertSame(['Archive_OUTPUTV', 'Archive_LINEFREQ', 'Archive_BCHARGE', 'Archive_TIMELEFT', 'Archive_BATTV'], $Names);

        // Ohne Auswahl gibt es eine Meldung und keine Änderung
        ob_start();
        $this->intf($Iid)->RequestAction('EnableArchiving', '');
        $this->assertNotSame('', ob_get_clean());
        $this->assertFalse(AC_GetLoggingStatus($ArchiveID, IPS_GetObjectIDByIdent('BCHARGE', $Iid)));
        $this->assertSame([], $this->Errors, print_r($this->Errors, true));
    }

    /**
     * Zeilen der Statusantwort aus der echten Antwort, mit aktuellem DATE und optionalen Änderungen.
     *
     * @param array<string, string|null> $Overrides Feld => neuer Wert; null entfernt das Feld, unbekannte Felder werden vor END APC ergänzt.
     *
     * @return string[]
     */
    private function statusLines(array $Overrides = []): array
    {
        $Overrides += ['DATE' => date('Y-m-d H:i:s O')];
        $Lines = [];
        foreach (ProtocolTest::fixtureLines('status_online.txt') as $Line) {
            $Field = trim(explode(':', $Line, 2)[0]);
            if ($Field === 'END APC') {
                foreach ($Overrides as $NewField => $Value) {
                    if ($Value !== null) {
                        $Lines[] = str_pad($NewField, 9) . ': ' . $Value;
                    }
                }
            }
            if (array_key_exists($Field, $Overrides)) {
                if ($Overrides[$Field] !== null) {
                    $Lines[] = str_pad($Field, 9) . ': ' . $Overrides[$Field];
                }
                unset($Overrides[$Field]);
                continue;
            }
            $Lines[] = $Line;
        }
        return $Lines;
    }

    /**
     * Legt fest, was der nachgebildete Dienst ab jetzt antwortet.
     *
     * @param string[] $Status Zeilen der Antwort auf `status`.
     * @param string   $Mode   normal, chunked oder truncate.
     * @param string[] $Events Zeilen der Antwort auf `events`.
     */
    private function serve(array $Status, string $Mode = 'normal', array $Events = []): void
    {
        file_put_contents(self::$ControlFile, json_encode(['status' => $Status, 'events' => $Events, 'mode' => $Mode]));
    }

    /**
     * Legt eine Instanz an, die den nachgebildeten Dienst abfragt.
     *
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

    private function intf(int $Iid): object
    {
        return IPS\InstanceManager::getInstanceInterface($Iid);
    }

    private function archivePopup(int $Iid): array
    {
        $Form = json_decode(IPS_GetConfigurationForm($Iid), true);
        $Buttons = array_values(array_filter($Form['actions'], fn (array $Action): bool => ($Action['name'] ?? '') == 'ArchiveButton'));
        $this->assertCount(1, $Buttons);
        $this->assertSame('PopupButton', $Buttons[0]['type']);
        return $Buttons[0]['popup'];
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
}
