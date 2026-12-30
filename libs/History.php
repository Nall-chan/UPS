<?php

declare(strict_types=1);

namespace UPS;

/**
 * History bereitet die Verlaufsdaten für die Graphen der Instanz-Kachel auf.
 *
 * Der kürzeste Zeitraum kommt aus einem Puffer der Instanz (geht bei einem Neustart verloren),
 * die längeren aus dem Archiv von Symcon (nur für Variablen, die der Nutzer archiviert).
 * Ohne Abhängigkeit zu Symcon, damit die Auswertung testbar ist.
 */
final class History
{
    /** Kürzester Zeitraum, zugleich die Vorauswahl der Kachel. */
    public const DefaultRange = '2h';

    /** Quelle eines Zeitraums: Puffer der Instanz. */
    public const SourceBuffer = -1;

    /**
     * Zeiträume der Kachel: Dauer in Sekunden und Quelle
     * (SourceBuffer oder die Aggregationsstufe von AC_GetAggregatedValues: 5 = 5 Minuten, 0 = Stunde, 1 = Tag).
     */
    public const Ranges = [
        '2h'   => ['Seconds' => 7200, 'Source' => self::SourceBuffer],
        '2d'   => ['Seconds' => 172800, 'Source' => 5],
        '30d'  => ['Seconds' => 2592000, 'Source' => 0],
        '365d' => ['Seconds' => 31536000, 'Source' => 1],
    ];

    /** Kleinster Abstand zweier Einträge im Puffer in Sekunden (240 Einträge für zwei Stunden). */
    public const MinSpacing = 30;

    /** Obergrenze der Zeitpunkte je Zeitraum. */
    public const MaxRows = 750;

    /** Leerer Puffer. */
    public const EmptyBuffer = ['Time' => [], 'Values' => []];

    /**
     * Gültigkeit der Verlaufsdaten in der Kachel, bevor sie neu angefordert werden.
     *
     * @param string $Range    Schlüssel aus Ranges
     * @param int    $Interval Abfrageintervall der Instanz in Sekunden
     * @return int Sekunden
     */
    public static function GetCacheSeconds(string $Range, int $Interval): int
    {
        return match (self::Ranges[$Range]['Source']) {
            self::SourceBuffer => max(self::MinSpacing, $Interval),
            5                  => 300,
            default            => 3600
        };
    }

    /**
     * Zerlegt die Anfrage der Kachel („Zeitraum|Ident,Ident“).
     *
     * @param string $Request Anfrage
     * @return array{0: string, 1: string[]}|null Zeitraum und gewünschte Messwerte, null bei unbekanntem Zeitraum
     */
    public static function ParseRequest(string $Request, array $Series): ?array
    {
        $Parts = explode('|', $Request, 2);
        if (!isset(self::Ranges[$Parts[0]])) {
            return null;
        }
        $Idents = array_values(array_intersect($Series, explode(',', $Parts[1] ?? '')));
        return [$Parts[0], $Idents];
    }

    /**
     * Hängt die Messwerte einer Abfrage an den Puffer und entfernt Einträge, die älter als der kürzeste Zeitraum sind.
     * Folgt die Abfrage zu dicht auf die letzte, ersetzt sie deren Eintrag.
     *
     * @param mixed                $Buffer Bisheriger Puffer (alles andere als ein gültiger Puffer gilt als leer)
     * @param int                  $Time   Zeitpunkt der Abfrage (Unix)
     * @param array<string, float> $Values Ident => Wert; fehlende Messwerte werden als null geführt
     * @return array Neuer Puffer ['Time' => int[], 'Values' => [Ident => (float|null)[]]]
     */
    public static function Add(mixed $Buffer, int $Time, array $Values): array
    {
        $Buffer = self::Sanitize($Buffer);
        $Count = count($Buffer['Time']);
        if (($Count > 0) && (($Time - $Buffer['Time'][$Count - 1]) < self::MinSpacing)) {
            array_pop($Buffer['Time']);
            foreach ($Buffer['Values'] as &$List) {
                array_pop($List);
            }
            unset($List);
            $Count--;
        }
        foreach (array_unique(array_merge(array_keys($Buffer['Values']), array_keys($Values))) as $Ident) {
            if (!isset($Values[$Ident]) && !isset($Buffer['Values'][$Ident])) {
                continue;
            }
            $List = $Buffer['Values'][$Ident] ?? array_fill(0, $Count, null);
            $List[] = isset($Values[$Ident]) ? (float) $Values[$Ident] : null;
            $Buffer['Values'][$Ident] = $List;
        }
        $Buffer['Time'][] = $Time;
        return self::Cut($Buffer, $Time - self::Ranges[self::DefaultRange]['Seconds']);
    }

    /**
     * Liefert die Daten des Puffers ab einem Zeitpunkt.
     *
     * @param mixed    $Buffer Puffer der Instanz
     * @param int      $From   Beginn des Zeitraums (Unix)
     * @param string[] $Idents Gewünschte Messwerte
     * @return array ['Time' => int[], 'Values' => [Ident => (float|null)[]]]
     */
    public static function FromBuffer(mixed $Buffer, int $From, array $Idents): array
    {
        $Buffer = self::Cut(self::Sanitize($Buffer), $From);
        $Values = [];
        foreach ($Idents as $Ident) {
            if (isset($Buffer['Values'][$Ident]) && (count(array_filter($Buffer['Values'][$Ident], 'is_float')) > 0)) {
                $Values[$Ident] = $Buffer['Values'][$Ident];
            }
        }
        return ['Time' => $Buffer['Time'], 'Values' => $Values];
    }

    /**
     * Legt die aggregierten Werte mehrerer Variablen aus dem Archiv auf eine gemeinsame Zeitachse.
     *
     * @param array<string, array> $Rows Ident => Zeilen von AC_GetAggregatedValues (`TimeStamp`, `Avg`), Reihenfolge beliebig
     * @param int                  $From Beginn des Zeitraums (Unix), ältere Zeilen entfallen
     * @return array ['Time' => int[], 'Values' => [Ident => (float|null)[]]]
     */
    public static function FromArchive(array $Rows, int $From): array
    {
        $ByTime = [];
        foreach ($Rows as $Ident => $List) {
            foreach ($List as $Row) {
                if (!is_array($Row) || !isset($Row['TimeStamp'], $Row['Avg']) || !is_numeric($Row['Avg']) || ($Row['TimeStamp'] < $From)) {
                    continue;
                }
                $ByTime[(int) $Row['TimeStamp']][$Ident] = round((float) $Row['Avg'], 3);
            }
        }
        ksort($ByTime);
        if (count($ByTime) > self::MaxRows) {
            $ByTime = array_slice($ByTime, -self::MaxRows, null, true);
        }
        $Values = [];
        foreach (array_keys($Rows) as $Ident) {
            $List = [];
            foreach ($ByTime as $Row) {
                $List[] = $Row[$Ident] ?? null;
            }
            if (count(array_filter($List, 'is_float')) > 0) {
                $Values[$Ident] = $List;
            }
        }
        return ['Time' => array_keys($ByTime), 'Values' => $Values];
    }

    /**
     * Prüft den Aufbau eines Puffers.
     *
     * @param mixed $Buffer Inhalt des Buffers der Instanz
     * @return array Gültiger Puffer
     */
    private static function Sanitize(mixed $Buffer): array
    {
        if (!is_array($Buffer) || !is_array($Buffer['Time'] ?? null) || !is_array($Buffer['Values'] ?? null)) {
            return self::EmptyBuffer;
        }
        $Count = count($Buffer['Time']);
        foreach ($Buffer['Values'] as $List) {
            if (!is_array($List) || (count($List) != $Count)) {
                return self::EmptyBuffer;
            }
        }
        return ['Time' => array_values($Buffer['Time']), 'Values' => array_map('array_values', $Buffer['Values'])];
    }

    /**
     * Entfernt die Einträge vor einem Zeitpunkt.
     *
     * @param array $Buffer Gültiger Puffer
     * @param int   $From   Ältester Zeitpunkt, der bleibt
     * @return array Gekürzter Puffer
     */
    private static function Cut(array $Buffer, int $From): array
    {
        $Skip = 0;
        foreach ($Buffer['Time'] as $Time) {
            if ($Time >= $From) {
                break;
            }
            $Skip++;
        }
        if ($Skip == 0) {
            return $Buffer;
        }
        $Buffer['Time'] = array_slice($Buffer['Time'], $Skip);
        foreach ($Buffer['Values'] as $Ident => $List) {
            $Buffer['Values'][$Ident] = array_slice($List, $Skip);
        }
        return $Buffer;
    }
}
