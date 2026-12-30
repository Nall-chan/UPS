<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/ApcupsdLib.php';

use PHPUnit\Framework\TestCase;
use UPS\Apcupsd\NisClient;
use UPS\Apcupsd\StatFlag;
use UPS\Apcupsd\StatusData;

/**
 * Prüft Protokoll und Auswertung ohne Symcon, mit der echten Antwort einer Smart-UPS 1000 RM (apcupsd 3.14.14, SNMP).
 */
class ProtocolTest extends TestCase
{
    public function testEncodeRequest(): void
    {
        $this->assertSame("\x00\x06status", NisClient::EncodeRequest('status'));
        $this->assertSame("\x00\x06events", NisClient::EncodeRequest('events'));
    }

    public function testReadRecordsByLength(): void
    {
        $Lines = self::fixtureLines('status_online.txt');
        $Complete = false;
        $Records = NisClient::ReadRecords(self::stream(self::frame($Lines)), microtime(true) + 5, $Complete);
        $this->assertTrue($Complete);
        $this->assertSame($Lines, $Records);
    }

    /**
     * Ein Datensatz mit 10 Zeichen hat das Längenbyte 0x0A (Zeilenumbruch); daran scheitert ein Trennen an "\n".
     */
    public function testRecordWithLengthTen(): void
    {
        $Lines = ['APC      : 001,003,0040', 'X        ', 'END APC  : 2026-12-27 10:01:15 +0100'];
        $Frame = self::frame($Lines);
        $this->assertStringContainsString("\x00\x0AX        \n", $Frame);
        $Complete = false;
        $Records = NisClient::ReadRecords(self::stream($Frame), microtime(true) + 5, $Complete);
        $this->assertTrue($Complete);
        $this->assertSame($Lines, $Records);
    }

    public function testTruncatedAnswerIsNotComplete(): void
    {
        $Frame = self::frame(self::fixtureLines('status_online.txt'));
        foreach ([1, 2, 3, 100, strlen($Frame) - 2, strlen($Frame) - 1] as $Length) {
            $Complete = true;
            NisClient::ReadRecords(self::stream(substr($Frame, 0, $Length)), microtime(true) + 5, $Complete);
            $this->assertFalse($Complete, 'Länge ' . $Length);
        }
    }

    public function testParse(): void
    {
        $Lines = self::fixtureLines('status_online.txt');
        $Data = StatusData::Parse($Lines);
        $this->assertCount(47, $Data);
        $this->assertSame('001,046,1061', $Data['APC']);
        // Der Wert enthält selbst Doppelpunkte, getrennt wird nur am ersten
        $this->assertSame('2026-12-27 10:00:56 +0100', $Data['DATE']);
        $this->assertSame('2026-12-27 09:16:45 +0100', $Data['STARTTIME']);
        $this->assertSame('233.0 Volts', $Data['LINEV']);
        $this->assertSame('N/A', $Data['XOFFBATT']);
        $this->assertSame('2026-12-27 10:01:15 +0100', $Data['END APC']);
        $this->assertTrue(StatusData::IsComplete($Lines));
    }

    public function testIsComplete(): void
    {
        $Lines = self::fixtureLines('status_online.txt');
        $this->assertFalse(StatusData::IsComplete(array_slice($Lines, 0, -1)), 'END APC fehlt');
        $this->assertFalse(StatusData::IsComplete(array_slice($Lines, 1)), 'APC fehlt');
        $this->assertFalse(StatusData::IsComplete([]));
        $this->assertFalse(StatusData::IsComplete(['END APC  : 2026-12-27 10:01:15 +0100']));
    }

    public function testNumbers(): void
    {
        $this->assertSame(233.0, StatusData::ToFloat('233.0 Volts'));
        $this->assertSame(24.0, StatusData::ToFloat('24.0 C'));
        $this->assertSame(20.0, StatusData::ToFloat('20 Percent'));
        $this->assertSame(0.0, StatusData::ToFloat('0'));
        $this->assertNull(StatusData::ToFloat('N/A'));
        $this->assertNull(StatusData::ToFloat(''));
        $this->assertSame(12000, StatusData::ToInt('12000 Seconds'));
        $this->assertSame(0, StatusData::ToInt('0'));
        $this->assertNull(StatusData::ToInt('N/A'));
    }

    public function testFlags(): void
    {
        $Flags = StatusData::ToFlags('0x05000008');
        $this->assertSame(StatFlag::Online | StatFlag::Plugged | StatFlag::BatteryPresent, $Flags);
        $this->assertSame(0x05060050, StatusData::ToFlags('0x05060050'));
        $this->assertNull(StatusData::ToFlags('N/A'));
        $this->assertNull(StatusData::ToFlags('05000008'));
    }

    public function testFlagsFromStatus(): void
    {
        $this->assertSame(StatFlag::Online, StatusData::FlagsFromStatus('ONLINE'));
        $this->assertSame(StatFlag::OnBattery | StatFlag::BatteryLow, StatusData::FlagsFromStatus('ONBATT LOWBATT'));
        $this->assertSame(StatFlag::CommLost, StatusData::FlagsFromStatus('COMMLOST'));
        $this->assertSame(StatFlag::Shutdown, StatusData::FlagsFromStatus('SHUTTING DOWN'));
        $this->assertSame(StatFlag::Online | StatFlag::ReplaceBattery, StatusData::FlagsFromStatus('ONLINE REPLACEBATT'));
        $this->assertSame(0, StatusData::FlagsFromStatus(''));
    }

    public function testTime(): void
    {
        $Expected = gmmktime(9, 0, 56, 12, 27, 2026);
        $this->assertSame($Expected, StatusData::ToTime('2026-12-27 10:00:56 +0100'));
        $this->assertNull(StatusData::ToTime('N/A'));
        $this->assertNull(StatusData::ToTime(''));
        $this->assertNull(StatusData::ToTime('kein Datum'));
        // Format älterer apcupsd-Versionen
        $this->assertSame(gmmktime(10, 0, 56, 12, 27, 2026), StatusData::ToTime('Sun Dec 27 10:00:56 UTC 2026'));
    }

    public function testEvent(): void
    {
        $Event = StatusData::ParseEvent('2026-12-27 09:16:45 +0100  apcupsd 3.14.14 (31 May 2016) debian startup succeeded');
        $this->assertSame(gmmktime(8, 16, 45, 12, 27, 2026), $Event['Time']);
        $this->assertSame('apcupsd 3.14.14 (31 May 2016) debian startup succeeded', $Event['Text']);
        $Event = StatusData::ParseEvent('Text ohne Zeitstempel');
        $this->assertNull($Event['Time']);
        $this->assertSame('Text ohne Zeitstempel', $Event['Text']);
    }

    /**
     * @return string[] Zeilen einer Datei aus tests/fixtures.
     */
    public static function fixtureLines(string $File): array
    {
        return preg_split('/\r?\n/', rtrim(file_get_contents(__DIR__ . '/fixtures/' . $File)));
    }

    /**
     * Verpackt Zeilen so, wie apcupsd sie sendet.
     *
     * @param string[] $Lines
     */
    private static function frame(array $Lines): string
    {
        $Frame = '';
        foreach ($Lines as $Line) {
            $Frame .= pack('n', strlen($Line) + 1) . $Line . "\n";
        }
        return $Frame . pack('n', 0);
    }

    /**
     * @return resource Stream mit dem angegebenen Inhalt.
     */
    private static function stream(string $Content)
    {
        $Stream = fopen('php://memory', 'w+');
        fwrite($Stream, $Content);
        rewind($Stream);
        return $Stream;
    }
}
