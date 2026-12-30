<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/NutLib.php';

use PHPUnit\Framework\TestCase;
use UPS\NUT\Client;
use UPS\NUT\ConnectException;
use UPS\NUT\IncompleteException;
use UPS\NUT\ServerException;
use UPS\NUT\Status;

/**
 * Prüft den NUT-Client ohne Symcon gegen tests/FakeNutServer.php (eigener Prozess auf 127.0.0.1).
 * Die Daten stammen von einer echten Antwort (upsd 2.8.5, Treiber usbhid-ups, Belkin 1200 VA).
 */
class NutProtocolTest extends TestCase
{
    private const Ups = 'belkin';

    /** @var resource|null */
    private static $Process = null;
    private static int $Port = 0;
    private static string $ControlFile = '';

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
        $this->assertGreaterThan(0, self::$Port, 'FakeNutServer läuft nicht');
        self::control();
        @unlink(self::$ControlFile . '.log');
    }

    public function testParseLine(): void
    {
        $this->assertSame(['VAR', 'belkin', 'ups.status', 'OL'], Client::ParseLine('VAR belkin ups.status "OL"'));
        $this->assertSame(['UPS', 'belkin', 'Belkin 1200 VA'], Client::ParseLine('UPS belkin "Belkin 1200 VA"'));
        $this->assertSame(['VAR', 'u', 'x', ''], Client::ParseLine('VAR u x ""'));
        $this->assertSame(['VAR', 'u', 'x', 'a "b" \\ c'], Client::ParseLine('VAR u x "a \\"b\\" \\\\ c"'));
        $this->assertSame(['ERR', 'ACCESS-DENIED'], Client::ParseLine('ERR ACCESS-DENIED'));
        $this->assertSame(['OK'], Client::ParseLine("  OK \t"));
        $this->assertSame([], Client::ParseLine(''));
    }

    public function testQuoteIsReversedByParseLine(): void
    {
        foreach (['', 'normal', 'two words', 'a "b"', 'back\\slash', '\\"', 'ü ö'] as $Value) {
            $this->assertSame(['X', $Value], Client::ParseLine('X ' . Client::Quote($Value)), $Value);
        }
    }

    public function testIsName(): void
    {
        foreach (['belkin', 'ups.status', 'test.battery.start.quick', 'outlet.1.load.off', 'ups-1'] as $Name) {
            $this->assertTrue(Client::IsName($Name), $Name);
        }
        foreach (['', 'a b', "a\nb", 'a"b', 'a\\b', "a\tb"] as $Name) {
            $this->assertFalse(Client::IsName($Name), json_encode($Name));
        }
    }

    public function testStatusWords(): void
    {
        $this->assertSame(['OL'], Status::Words('OL'));
        $this->assertSame(['OB', 'DISCHRG', 'LB'], Status::Words(' OB  DISCHRG LB '));
        $this->assertSame([], Status::Words(''));
        $this->assertTrue(Status::Has('OL CHRG', Status::Charging));
        $this->assertTrue(Status::Has('ol', Status::Online));
        // OL darf nicht in anderen Wörtern gefunden werden
        $this->assertFalse(Status::Has('BOOST', Status::Online));
        $this->assertFalse(Status::Has('DISCHRG', Status::Charging));
    }

    public function testUpsList(): void
    {
        $this->assertSame([self::Ups => 'Belkin 1200 VA'], self::client()->GetUpsList());
    }

    public function testVariables(): void
    {
        $Variables = self::client()->GetVariables(self::Ups);
        $this->assertCount(57, $Variables);
        $this->assertSame('OL', $Variables['ups.status']);
        $this->assertSame('100', $Variables['battery.charge']);
        $this->assertSame('224.9', $Variables['input.voltage']);
        // Leerzeichen am Ende des Werts bleiben erhalten
        $this->assertSame('Belkin ', $Variables['ups.mfr']);
        $this->assertSame('No test initiated', $Variables['ups.test.result']);
    }

    public function testCommandsAndWritable(): void
    {
        $Client = self::client();
        // mehrere Anfragen über eine Verbindung
        $Commands = $Client->GetCommands(self::Ups);
        $Writable = $Client->GetWritable(self::Ups);
        $this->assertCount(21, $Commands);
        $this->assertContains('test.battery.start.quick', $Commands);
        $this->assertContains('load.off', $Commands);
        $this->assertCount(7, $Writable);
        $this->assertSame('20', $Writable['ups.delay.shutdown']);
    }

    public function testChunkedAnswer(): void
    {
        self::control(['mode' => 'chunked']);
        $Client = self::client();
        $this->assertCount(57, $Client->GetVariables(self::Ups));
        $this->assertCount(21, $Client->GetCommands(self::Ups));
    }

    public function testTruncatedAnswer(): void
    {
        self::control(['mode' => 'truncate']);
        $this->expectException(IncompleteException::class);
        self::client()->GetVariables(self::Ups);
    }

    public function testUnknownUps(): void
    {
        $this->expectException(ServerException::class);
        $this->expectExceptionMessage(ServerException::UnknownUps);
        self::client()->GetVariables('other');
    }

    public function testStaleData(): void
    {
        self::control(['error' => ServerException::DataStale]);
        try {
            self::client()->GetVariables(self::Ups);
            $this->fail('keine Ausnahme');
        } catch (ServerException $Exception) {
            $this->assertContains($Exception->getMessage(), ServerException::NoData);
        }
    }

    public function testNotReachable(): void
    {
        // Port des beendeten Servers eines anderen Tests ist nicht sicher frei, deshalb ein eigener geschlossener Port
        $Server = stream_socket_server('tcp://127.0.0.1:0');
        $Port = (int) explode(':', stream_socket_get_name($Server, false))[1];
        fclose($Server);
        $this->expectException(ConnectException::class);
        (new Client('127.0.0.1', $Port, 2))->GetUpsList();
    }

    public function testInstantCommandNeedsLogin(): void
    {
        self::control(['users' => ['admin' => 'secret']]);
        $Client = self::client();
        try {
            $Client->InstantCommand(self::Ups, 'beeper.mute');
            $this->fail('keine Ausnahme');
        } catch (ServerException $Exception) {
            $this->assertSame(ServerException::UsernameRequired, $Exception->getMessage());
            $this->assertContains($Exception->getMessage(), ServerException::Login);
        }
        // Die Verbindung bleibt nach einem Fehler nutzbar
        $Client->Login('admin', 'wrong');
        try {
            $Client->InstantCommand(self::Ups, 'beeper.mute');
            $this->fail('keine Ausnahme');
        } catch (ServerException $Exception) {
            $this->assertSame(ServerException::AccessDenied, $Exception->getMessage());
        }
        $this->assertSame('', self::log());
    }

    public function testInstantCommand(): void
    {
        self::control(['users' => ['admin' => 'se "cr" et']]);
        $Client = self::client();
        $Client->Login('admin', 'se "cr" et');
        $Client->InstantCommand(self::Ups, 'test.battery.start.quick');
        $Client->InstantCommand(self::Ups, 'load.off.delay', '30');
        $this->assertSame("INSTCMD belkin test.battery.start.quick\nINSTCMD belkin load.off.delay \"30\"\n", self::log());
    }

    public function testUnknownInstantCommand(): void
    {
        self::control(['users' => ['admin' => 'secret']]);
        $Client = self::client();
        $Client->Login('admin', 'secret');
        $this->expectExceptionMessage(ServerException::CmdNotSupported);
        $Client->InstantCommand(self::Ups, 'outlet.1.load.off');
    }

    public function testSetVariable(): void
    {
        self::control(['users' => ['admin' => 'secret']]);
        $Client = self::client();
        $Client->Login('admin', 'secret');
        $Client->SetVariable(self::Ups, 'ups.delay.shutdown', '45');
        $this->assertSame("SET VAR belkin ups.delay.shutdown \"45\"\n", self::log());
        $this->assertSame('45', $Client->GetVariables(self::Ups)['ups.delay.shutdown']);
        try {
            $Client->SetVariable(self::Ups, 'ups.status', 'OB');
            $this->fail('keine Ausnahme');
        } catch (ServerException $Exception) {
            $this->assertSame(ServerException::ReadOnly, $Exception->getMessage());
        }
    }

    /**
     * Namen mit Leerraum oder Zeilenumbruch würden weitere Kommandos einschleusen und gehen nicht an den Server.
     */
    public function testNamesAreChecked(): void
    {
        self::control(['users' => ['admin' => 'secret']]);
        $Client = self::client();
        $Client->Login('admin', 'secret');
        foreach (["beeper.mute\nINSTCMD belkin load.off", 'beeper.mute load.off', ''] as $Command) {
            try {
                $Client->InstantCommand(self::Ups, $Command);
                $this->fail('keine Ausnahme');
            } catch (ServerException $Exception) {
                $this->assertSame(ServerException::InvalidArgument, $Exception->getMessage());
            }
        }
        try {
            $Client->GetVariables("belkin\nLOGOUT");
            $this->fail('keine Ausnahme');
        } catch (ServerException $Exception) {
            $this->assertSame(ServerException::InvalidArgument, $Exception->getMessage());
        }
        $this->assertSame('', self::log());
    }

    private static function client(): Client
    {
        return new Client('127.0.0.1', self::$Port, 3);
    }

    /**
     * Schreibt die Steuerdatei des Servers: die echte Antwort der Belkin, ergänzt um die Angaben des Tests.
     *
     * @param array<string, mixed> $Extra Weitere Angaben (mode, users, error).
     */
    private static function control(array $Extra = []): void
    {
        $Control = json_decode(file_get_contents(__DIR__ . '/fixtures/nut_belkin.json'), true);
        file_put_contents(self::$ControlFile, json_encode($Control + $Extra));
    }

    private static function log(): string
    {
        return is_file(self::$ControlFile . '.log') ? file_get_contents(self::$ControlFile . '.log') : '';
    }
}
