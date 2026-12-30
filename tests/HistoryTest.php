<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/ApcupsdLib.php';
require_once __DIR__ . '/../libs/History.php';

use PHPUnit\Framework\TestCase;
use UPS\History;

/**
 * Prüft die Aufbereitung der Verlaufsdaten für die Graphen der Kachel (Puffer der Instanz und Archiv).
 */
class HistoryTest extends TestCase
{
    public function testSeriesAreNumericVariables(): void
    {
        foreach (array_keys(UPS\Apcupsd\Fields::Series) as $Ident) {
            if ($Ident == UPS\Variable::Power) {
                continue;
            }
            $this->assertArrayHasKey($Ident, UPS\Apcupsd\Fields::All);
            $this->assertSame(UPS\Apcupsd\Group::Measurement, UPS\Apcupsd\Fields::All[$Ident][0], $Ident);
            $Kind = UPS\Apcupsd\Fields::All[$Ident][1];
            $this->assertTrue(isset(UPS\Kind::Float[$Kind]) || ($Kind == UPS\Kind::Duration), $Ident);
        }
        // Vorauswahl: Auslastung und Eingangsspannung
        $this->assertSame(['LINEV', 'LOADPCT'], array_keys(array_filter(UPS\Apcupsd\Fields::Series)));
        $this->assertArrayHasKey(History::DefaultRange, History::Ranges);
        $this->assertSame(History::SourceBuffer, History::Ranges[History::DefaultRange]['Source']);
    }

    public function testParseRequest(): void
    {
        $this->assertSame(['2h', ['LINEV', 'LOADPCT']], History::ParseRequest('2h|LOADPCT,LINEV', array_keys(UPS\Apcupsd\Fields::Series)));
        $this->assertSame(['30d', ['BCHARGE']], History::ParseRequest('30d|BCHARGE,MODEL,gibtsnicht', array_keys(UPS\Apcupsd\Fields::Series)));
        $this->assertSame(['2d', []], History::ParseRequest('2d', array_keys(UPS\Apcupsd\Fields::Series)));
        $this->assertNull(History::ParseRequest('1y|LINEV', array_keys(UPS\Apcupsd\Fields::Series)));
        $this->assertNull(History::ParseRequest('', array_keys(UPS\Apcupsd\Fields::Series)));
    }

    public function testCacheSeconds(): void
    {
        $this->assertSame(30, History::GetCacheSeconds('2h', 10));
        $this->assertSame(120, History::GetCacheSeconds('2h', 120));
        $this->assertSame(300, History::GetCacheSeconds('2d', 30));
        $this->assertSame(3600, History::GetCacheSeconds('30d', 30));
        $this->assertSame(3600, History::GetCacheSeconds('365d', 30));
    }

    public function testBufferCollectsSamples(): void
    {
        $Buffer = History::Add(false, 1000, ['LINEV' => 230.0, 'LOADPCT' => 20]);
        $Buffer = History::Add($Buffer, 1030, ['LINEV' => 231.0, 'LOADPCT' => 21.0]);
        $this->assertSame([1000, 1030], $Buffer['Time']);
        $this->assertSame(['LINEV' => [230.0, 231.0], 'LOADPCT' => [20.0, 21.0]], $Buffer['Values']);
    }

    /**
     * Messwerte, die später hinzukommen oder zeitweise fehlen, behalten ihre Position auf der Zeitachse.
     */
    public function testBufferWithChangingFields(): void
    {
        $Buffer = History::Add([], 1000, ['LINEV' => 230.0]);
        $Buffer = History::Add($Buffer, 1030, ['LINEV' => 231.0, 'ITEMP' => 24.0]);
        $Buffer = History::Add($Buffer, 1060, ['ITEMP' => 25.0]);
        $this->assertSame([1000, 1030, 1060], $Buffer['Time']);
        $this->assertSame([230.0, 231.0, null], $Buffer['Values']['LINEV']);
        $this->assertSame([null, 24.0, 25.0], $Buffer['Values']['ITEMP']);
    }

    /**
     * Folgt eine Abfrage zu dicht auf die letzte (z. B. „Jetzt abfragen“), ersetzt sie deren Eintrag.
     */
    public function testBufferSpacing(): void
    {
        $Buffer = History::Add([], 1000, ['LINEV' => 230.0]);
        $Buffer = History::Add($Buffer, 1000 + History::MinSpacing - 1, ['LINEV' => 231.0]);
        $this->assertSame([1000 + History::MinSpacing - 1], $Buffer['Time']);
        $this->assertSame([231.0], $Buffer['Values']['LINEV']);
        $Buffer = History::Add($Buffer, 1000 + 2 * History::MinSpacing, ['LINEV' => 232.0]);
        $this->assertCount(2, $Buffer['Time']);
    }

    public function testBufferDropsOldSamples(): void
    {
        $Seconds = History::Ranges[History::DefaultRange]['Seconds'];
        $Buffer = [];
        for ($Time = 0; $Time <= $Seconds + 3000; $Time += History::MinSpacing) {
            $Buffer = History::Add($Buffer, $Time, ['LOADPCT' => (float) $Time]);
        }
        $this->assertSame(3000, $Buffer['Time'][0]);
        $this->assertCount(intdiv($Seconds, History::MinSpacing) + 1, $Buffer['Time']);
        $this->assertCount(count($Buffer['Time']), $Buffer['Values']['LOADPCT']);
        $this->assertSame(3000.0, $Buffer['Values']['LOADPCT'][0]);
    }

    public function testBrokenBufferIsReplaced(): void
    {
        foreach ([false, null, 'x', ['Time' => [1]], ['Time' => [1, 2], 'Values' => ['LINEV' => [1.0]]]] as $Broken) {
            $Buffer = History::Add($Broken, 5000, ['LINEV' => 230.0]);
            $this->assertSame(['Time' => [5000], 'Values' => ['LINEV' => [230.0]]], $Buffer);
            $this->assertSame(History::EmptyBuffer, History::FromBuffer($Broken, 0, ['LINEV']));
        }
    }

    public function testFromBuffer(): void
    {
        $Buffer = History::Add([], 1000, ['LINEV' => 230.0]);
        $Buffer = History::Add($Buffer, 1100, ['LINEV' => 231.0, 'ITEMP' => 24.0]);
        $Buffer = History::Add($Buffer, 1200, ['LINEV' => 232.0]);
        $Data = History::FromBuffer($Buffer, 1050, ['LINEV', 'LOADPCT']);
        $this->assertSame([1100, 1200], $Data['Time']);
        // Nur die gewünschten Messwerte, und nur solche mit Werten
        $this->assertSame(['LINEV' => [231.0, 232.0]], $Data['Values']);
        $Data = History::FromBuffer($Buffer, 1150, ['ITEMP']);
        $this->assertSame([], $Data['Values']);
    }

    /**
     * AC_GetAggregatedValues liefert je Variable die neuesten Zeilen zuerst; die Kachel erhält eine gemeinsame Zeitachse.
     */
    public function testFromArchive(): void
    {
        $Rows = [
            'LINEV'   => [['TimeStamp' => 7200, 'Avg' => 231.26], ['TimeStamp' => 3600, 'Avg' => 230], ['TimeStamp' => 0, 'Avg' => 229]],
            'LOADPCT' => [['TimeStamp' => 7200, 'Avg' => 21.5], ['TimeStamp' => 10800, 'Avg' => 22.0]],
            'ITEMP'   => []
        ];
        $Data = History::FromArchive($Rows, 3600);
        $this->assertSame([3600, 7200, 10800], $Data['Time']);
        $this->assertSame(['LINEV' => [230.0, 231.26, null], 'LOADPCT' => [null, 21.5, 22.0]], $Data['Values']);
        $this->assertSame(['Time' => [], 'Values' => []], History::FromArchive([], 0));
    }

    public function testFromArchiveLimitsRows(): void
    {
        $List = [];
        for ($i = 0; $i < History::MaxRows + 50; $i++) {
            $List[] = ['TimeStamp' => $i * 300, 'Avg' => (float) $i];
        }
        $Data = History::FromArchive(['LINEV' => array_reverse($List)], 0);
        $this->assertCount(History::MaxRows, $Data['Time']);
        $this->assertSame(50 * 300, $Data['Time'][0]);
        $this->assertSame((float) (History::MaxRows + 49), end($Data['Values']['LINEV']));
    }
}
