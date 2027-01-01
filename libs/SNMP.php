<?php

declare(strict_types=1);

/**
 * SNMP-Manager in reinem PHP (Get, GetNext, GetBulk, Set), ohne Symcon-Abhängigkeit, ohne die PHP-Erweiterung `snmp`.
 *
 * Grundlagen: RFC 1157 (SNMPv1), RFC 3416 (PDUs), RFC 1901 (Nachricht v2c), RFC 2578 (Typen).
 * Übernommen aus der Library NetworkSwitch desselben Autors (libs/SNMP.php), ergänzt um SNMPv1 und Set mit mehreren Werten.
 * Das Lesen der BER-Elemente stammt dort aus der Library NetworkToolkit desselben Autors (libs/SNMP.php).
 *
 * @package       UPS
 * @file          SNMP.php
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 *
 * @version       1.03
 */

namespace UPS\SNMP;

/**
 * Fehler beim Senden, Empfangen oder Auswerten (Text englisch, nie mit Zugangsdaten).
 */
class SNMPException extends \RuntimeException
{
}

/**
 * Das Gerät hat nicht geantwortet.
 */
class TimeoutException extends SNMPException
{
}

/**
 * Das Paket ist unvollständig oder ungültig.
 */
class ParseException extends SNMPException
{
}

/**
 * Das Gerät hat mit einem Fehler geantwortet (error-status, RFC 3416).
 */
class ErrorStatusException extends SNMPException
{
    public const TooBig = 1;
    public const NoSuchName = 2;
    public const GenErr = 5;

    /** Namen der Fehler (error-status) */
    private const Names = [
        1  => 'tooBig',
        2  => 'noSuchName',
        3  => 'badValue',
        4  => 'readOnly',
        5  => 'genErr',
        6  => 'noAccess',
        7  => 'wrongType',
        8  => 'wrongLength',
        9  => 'wrongEncoding',
        10 => 'wrongValue',
        11 => 'noCreation',
        12 => 'inconsistentValue',
        13 => 'resourceUnavailable',
        14 => 'commitFailed',
        15 => 'undoFailed',
        16 => 'authorizationError',
        17 => 'notWritable',
        18 => 'inconsistentName'
    ];

    /**
     * @param int $Status error-status
     * @param int $Index error-index: Nummer der betroffenen OID ab 1, 0 = unbekannt
     */
    public function __construct(int $Status, public readonly int $Index = 0)
    {
        parent::__construct(self::Names[$Status] ?? 'error-status ' . $Status, $Status);
    }
}

/**
 * Kodierung nach ASN.1 BER (nur was SNMP braucht).
 */
class BER
{
    public const Integer = 0x02;
    public const OctetString = 0x04;
    public const Null = 0x05;
    public const ObjectIdentifier = 0x06;
    public const Sequence = 0x30;
    public const IpAddress = 0x40;
    public const Counter32 = 0x41;
    public const Gauge32 = 0x42;
    public const TimeTicks = 0x43;
    public const Opaque = 0x44;
    public const Counter64 = 0x46;
    public const NoSuchObject = 0x80;
    public const NoSuchInstance = 0x81;
    public const EndOfMibView = 0x82;

    /**
     * Liest ein Element (Tag, Länge, Inhalt) ab $Pos.
     *
     * @return array{0: int, 1: string} Tag, Inhalt
     */
    public static function Read(string $Data, int &$Pos): array
    {
        $Length = strlen($Data);
        if ($Pos + 2 > $Length) {
            throw new ParseException('truncated element');
        }
        $Tag = ord($Data[$Pos++]);
        $Size = ord($Data[$Pos++]);
        if ($Size & 0x80) {
            $Bytes = $Size & 0x7F;
            if (($Bytes === 0) || ($Bytes > 4) || ($Pos + $Bytes > $Length)) {
                throw new ParseException('invalid length');
            }
            $Size = 0;
            for ($i = 0; $i < $Bytes; $i++) {
                $Size = ($Size << 8) | ord($Data[$Pos++]);
            }
        }
        if ($Pos + $Size > $Length) {
            throw new ParseException('truncated content');
        }
        $Start = $Pos;
        $Pos += $Size;
        return [$Tag, substr($Data, $Start, $Size)];
    }

    /**
     * Alle Elemente eines zusammengesetzten Inhalts.
     *
     * @return array<int, array{0: int, 1: string}>
     */
    public static function Children(string $Content): array
    {
        $Result = [];
        $Pos = 0;
        while ($Pos < strlen($Content)) {
            $Result[] = self::Read($Content, $Pos);
        }
        return $Result;
    }

    /**
     * Inhalt eines Elements mit erwartetem Tag.
     */
    public static function Expect(?array $Element, int $Tag, string $Name): string
    {
        if (($Element === null) || ($Element[0] !== $Tag)) {
            throw new ParseException(sprintf('%s: unexpected or missing element', $Name));
        }
        return $Element[1];
    }

    /**
     * INTEGER (Zweierkomplement).
     */
    public static function Int(string $Content): int
    {
        if (($Content === '') || (strlen($Content) > 8)) {
            throw new ParseException('invalid integer');
        }
        $Value = (ord($Content[0]) & 0x80) ? -1 : 0;
        foreach (str_split($Content) as $Byte) {
            $Value = ($Value << 8) | ord($Byte);
        }
        return $Value;
    }

    /**
     * Vorzeichenlose Zahl (Counter32, Gauge32, TimeTicks, Counter64).
     *
     * @return int|null null, wenn der Wert größer als PHP_INT_MAX ist
     */
    public static function UInt(string $Content): ?int
    {
        $Content = ltrim($Content, "\x00");
        if ($Content === '') {
            return 0;
        }
        if ((strlen($Content) > 8) || ((strlen($Content) === 8) && (ord($Content[0]) & 0x80))) {
            return null;
        }
        $Value = 0;
        foreach (str_split($Content) as $Byte) {
            $Value = ($Value << 8) | ord($Byte);
        }
        return $Value;
    }

    /**
     * OBJECT IDENTIFIER als Punktschreibweise.
     */
    public static function OID(string $Content): string
    {
        if ($Content === '') {
            throw new ParseException('empty oid');
        }
        if (ord($Content[-1]) & 0x80) {
            throw new ParseException('truncated oid');
        }
        $Parts = [];
        $Value = 0;
        foreach (str_split($Content) as $Char) {
            $Byte = ord($Char);
            $Value = ($Value << 7) | ($Byte & 0x7F);
            if ($Byte & 0x80) {
                continue;
            }
            if (count($Parts) === 0) {
                // Erstes Byte: X * 40 + Y
                $First = min(intdiv($Value, 40), 2);
                $Parts[] = $First;
                $Parts[] = $Value - $First * 40;
            } else {
                $Parts[] = $Value;
            }
            $Value = 0;
        }
        return implode('.', $Parts);
    }

    /**
     * Element kodieren.
     */
    public static function Encode(int $Tag, string $Content): string
    {
        $Length = strlen($Content);
        if ($Length < 0x80) {
            return chr($Tag) . chr($Length) . $Content;
        }
        $Bytes = ltrim(pack('N', $Length), "\x00");
        return chr($Tag) . chr(0x80 | strlen($Bytes)) . $Bytes . $Content;
    }

    /**
     * INTEGER kodieren.
     */
    public static function EncodeInt(int $Value): string
    {
        $Bytes = pack('J', $Value);
        // Führende Bytes entfernen, solange das Vorzeichen erhalten bleibt.
        while ((strlen($Bytes) > 1) && ((($Bytes[0] === "\x00") && (ord($Bytes[1]) < 0x80)) || (($Bytes[0] === "\xFF") && (ord($Bytes[1]) >= 0x80)))) {
            $Bytes = substr($Bytes, 1);
        }
        return self::Encode(self::Integer, $Bytes);
    }

    /**
     * OBJECT IDENTIFIER kodieren.
     */
    public static function EncodeOID(string $OID): string
    {
        if (!preg_match('/^[0-2](\.\d+)+$/', $OID)) {
            throw new SNMPException('invalid oid');
        }
        $Parts = array_map('intval', explode('.', $OID));
        $First = array_shift($Parts);
        $Parts[0] += $First * 40;
        $Content = '';
        foreach ($Parts as $Part) {
            $Bytes = chr($Part & 0x7F);
            while (($Part >>= 7) > 0) {
                $Bytes = chr(0x80 | ($Part & 0x7F)) . $Bytes;
            }
            $Content .= $Bytes;
        }
        return self::Encode(self::ObjectIdentifier, $Content);
    }
}

/**
 * Eine PDU (Anfrage oder Antwort).
 */
class PDU
{
    public const Get = 0xA0;
    public const GetNext = 0xA1;
    public const Response = 0xA2;
    public const Set = 0xA3;
    public const GetBulk = 0xA5;

    /**
     * @param int $Type Typ der PDU
     * @param int $RequestID Kennung, die die Antwort wiederholt
     * @param int $Status error-status, bei GetBulk non-repeaters
     * @param int $Index error-index, bei GetBulk max-repetitions
     * @param array<int, array{0: string, 1: int, 2: mixed}> $VarBinds OID, Tag, Wert
     */
    public function __construct(
        public int $Type,
        public int $RequestID,
        public int $Status = 0,
        public int $Index = 0,
        public array $VarBinds = []
    ) {
    }

    /**
     * PDU kodieren. Werte: INTEGER als Zahl, OBJECT IDENTIFIER in Punktschreibweise, alle übrigen Typen als fertiger Inhalt.
     */
    public function Encode(): string
    {
        $List = '';
        foreach ($this->VarBinds as [$OID, $Tag, $Value]) {
            $Encoded = match ($Tag) {
                BER::Integer          => BER::EncodeInt((int) $Value),
                BER::ObjectIdentifier => BER::EncodeOID((string) $Value),
                default               => BER::Encode($Tag, (string) $Value)
            };
            $List .= BER::Encode(BER::Sequence, BER::EncodeOID($OID) . $Encoded);
        }
        return BER::Encode(
            $this->Type,
            BER::EncodeInt($this->RequestID) . BER::EncodeInt($this->Status) . BER::EncodeInt($this->Index) . BER::Encode(BER::Sequence, $List)
        );
    }

    /**
     * PDU auswerten.
     */
    public static function Decode(string $Data): self
    {
        $Pos = 0;
        [$Type, $Content] = BER::Read($Data, $Pos);
        $Fields = BER::Children($Content);
        $PDU = new self(
            $Type,
            BER::Int(BER::Expect($Fields[0] ?? null, BER::Integer, 'request-id')),
            BER::Int(BER::Expect($Fields[1] ?? null, BER::Integer, 'error-status')),
            BER::Int(BER::Expect($Fields[2] ?? null, BER::Integer, 'error-index'))
        );
        foreach (BER::Children(BER::Expect($Fields[3] ?? null, BER::Sequence, 'variable-bindings')) as $VarBind) {
            $Pair = BER::Children(BER::Expect($VarBind, BER::Sequence, 'VarBind'));
            if (count($Pair) < 2) {
                throw new ParseException('incomplete VarBind');
            }
            $PDU->VarBinds[] = [BER::OID(BER::Expect($Pair[0], BER::ObjectIdentifier, 'name')), $Pair[1][0], self::Value($Pair[1][0], $Pair[1][1])];
        }
        return $PDU;
    }

    /**
     * Wert einer Variablenbindung: Zahl, OID als Text, sonst der rohe Inhalt; null = nicht vorhanden.
     */
    private static function Value(int $Tag, string $Content): int|string|null
    {
        return match ($Tag) {
            BER::Integer                                                         => BER::Int($Content),
            BER::Counter32, BER::Gauge32, BER::TimeTicks, BER::Counter64         => BER::UInt($Content),
            BER::ObjectIdentifier                                                => BER::OID($Content),
            BER::Null, BER::NoSuchObject, BER::NoSuchInstance, BER::EndOfMibView => null,
            default                                                              => $Content
        };
    }
}

/**
 * Verpackt eine PDU in eine Nachricht und zurück. Jede SNMP-Version ist eine eigene Klasse;
 * SNMPv3 (USM) kommt später als weitere Klasse dazu, der Client bleibt unverändert.
 */
interface Security
{
    /**
     * Nachricht zu einer PDU.
     */
    public function Wrap(PDU $PDU): string;

    /**
     * PDU aus einer Nachricht.
     */
    public function Unwrap(string $Message): PDU;
}

/**
 * SNMPv2c mit Community (RFC 1901).
 */
class CommunityV2c implements Security
{
    /** Version in der Nachricht: 0 = v1, 1 = v2c */
    protected const Version = 1;

    public function __construct(#[\SensitiveParameter] private string $Community)
    {
    }

    /**
     * Community nicht über var_dump oder den DebugHelper sichtbar machen.
     */
    public function __debugInfo(): array
    {
        return ['Community' => '***'];
    }

    public function Wrap(PDU $PDU): string
    {
        return BER::Encode(BER::Sequence, BER::EncodeInt(static::Version) . BER::Encode(BER::OctetString, $this->Community) . $PDU->Encode());
    }

    public function Unwrap(string $Message): PDU
    {
        $Pos = 0;
        $Parts = BER::Children(BER::Expect(BER::Read($Message, $Pos), BER::Sequence, 'message'));
        if (BER::Int(BER::Expect($Parts[0] ?? null, BER::Integer, 'version')) !== static::Version) {
            throw new ParseException('unexpected version');
        }
        BER::Expect($Parts[1] ?? null, BER::OctetString, 'community');
        if (!isset($Parts[2])) {
            throw new ParseException('missing pdu');
        }
        return PDU::Decode(BER::Encode($Parts[2][0], $Parts[2][1]));
    }
}

/**
 * SNMPv1 mit Community (RFC 1157). Die Nachricht unterscheidet sich nur in der Version; GetBulk gibt es nicht,
 * und eine fehlende OID lässt die ganze Anfrage scheitern (siehe Client::Get).
 */
class CommunityV1 extends CommunityV2c
{
    protected const Version = 0;
}

/**
 * Transport der Nachrichten.
 */
interface Transport
{
    public function Send(string $Message): void;

    /**
     * Nächstes Paket, null nach Ablauf der Wartezeit.
     */
    public function Receive(float $Timeout): ?string;

    /**
     * Eigene Adresse in der Verbindung zum Gerät (IPv4 oder IPv6, ohne Port), leer wenn unbekannt.
     */
    public function LocalAddress(): string;
}

/**
 * UDP über Streams (IPv4 und IPv6); die Sockets-Erweiterung ist nicht nötig.
 */
class UDPTransport implements Transport
{
    /** @var resource */
    private $Socket;

    public function __construct(string $Host, int $Port)
    {
        $Address = filter_var($Host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '[' . $Host . ']' : $Host;
        $Socket = @stream_socket_client('udp://' . $Address . ':' . $Port, $Code, $Error, 5);
        if ($Socket === false) {
            throw new SNMPException('cannot open socket: ' . $Error);
        }
        stream_set_blocking($Socket, false);
        $this->Socket = $Socket;
    }

    public function __destruct()
    {
        if (is_resource($this->Socket)) {
            fclose($this->Socket);
        }
    }

    public function Send(string $Message): void
    {
        if (@stream_socket_sendto($this->Socket, $Message) !== strlen($Message)) {
            throw new TimeoutException('cannot send');
        }
    }

    public function Receive(float $Timeout): ?string
    {
        $End = microtime(true) + $Timeout;
        while (($Left = $End - microtime(true)) > 0) {
            $Read = [$this->Socket];
            $Write = $Except = null;
            if (@stream_select($Read, $Write, $Except, (int) $Left, (int) (($Left - (int) $Left) * 1000000)) > 0) {
                $Message = @stream_socket_recvfrom($this->Socket, 65535);
                if (is_string($Message) && ($Message !== '')) {
                    return $Message;
                }
                // Port nicht erreichbar (ICMP): Der Socket bleibt „lesbar“, ohne Daten zu liefern.
                usleep(10000);
            }
        }
        return null;
    }

    public function LocalAddress(): string
    {
        $Name = (string) @stream_socket_get_name($this->Socket, false);
        $Pos = strrpos($Name, ':');
        return ($Pos === false) ? '' : trim(substr($Name, 0, $Pos), '[]');
    }
}

/**
 * SNMP-Manager für ein Gerät.
 */
class Client
{
    /** Wartezeit je Versuch in Sekunden */
    public const Timeout = 2.0;

    /** Versuche beim Lesen (Set wird nie wiederholt) */
    public const Tries = 2;

    /** Höchste Zahl der OIDs je Get (ältere Karten vertragen nur kleine Pakete) */
    private const MaxOIDs = 12;

    /** Höchste Zahl der Zeilen je Spalte bei GetNext (SNMPv1) */
    private const MaxRows = 100;

    /** Höchste Zahl der Spalten je GetBulk */
    private const MaxColumns = 6;

    /** Wiederholungen je Spalte zu Beginn; wird bei zu großen Antworten halbiert */
    private const Repetitions = 10;

    /** @var int Wiederholungen je Spalte, die dieses Gerät verträgt */
    private int $CurrentRepetitions = self::Repetitions;

    /**
     * @param Transport $Transport Verbindung zum Gerät
     * @param Security $Read Zugang zum Lesen
     * @param Security|null $Write Zugang zum Schreiben, null = nur lesen
     * @param \Closure|null $Log Ausgabe für Debug: function (string $Text): void, nie mit Zugangsdaten
     */
    public function __construct(
        private Transport $Transport,
        private Security $Read,
        private ?Security $Write = null,
        private ?\Closure $Log = null,
        private float $WaitTime = self::Timeout
    ) {
    }

    /**
     * Eigene Adresse in der Verbindung zum Gerät.
     */
    public function LocalAddress(): string
    {
        return $this->Transport->LocalAddress();
    }

    /**
     * Einzelne Werte lesen, in mehreren Anfragen.
     * SNMPv1 meldet je Anfrage nur die erste fehlende OID als Fehler; sie wird weggelassen und die Anfrage wiederholt.
     *
     * @param string[] $OIDs
     * @return array<string, int|string|null> OID => Wert, null = nicht vorhanden
     */
    public function Get(array $OIDs): array
    {
        $Result = array_fill_keys($OIDs, null);
        foreach (array_chunk(array_values(array_unique($OIDs)), self::MaxOIDs) as $Chunk) {
            $this->GetChunk($Chunk, $Result);
        }
        return $Result;
    }

    /**
     * Spalten einer oder mehrerer Tabellen lesen, mit GetBulk bzw. bei SNMPv1 mit GetNext.
     *
     * @param string[] $Columns OIDs der Spalten
     * @return array<string, array<int|string, int|string|null>> Spalte => [Index => Wert]
     */
    public function Walk(array $Columns): array
    {
        $Result = [];
        if ($this->Read instanceof CommunityV1) {
            foreach ($Columns as $Column) {
                $Result[$Column] = $this->WalkNext($Column);
            }
            return $Result;
        }
        foreach (array_chunk(array_values($Columns), self::MaxColumns) as $Chunk) {
            $Result += $this->WalkChunk($Chunk);
        }
        return $Result;
    }

    /**
     * Werte in einer Anfrage schreiben. Bleibt die Antwort aus, wird nicht wiederholt (TimeoutException):
     * Das Gerät kann die Anfrage trotzdem ausgeführt haben.
     *
     * @param array<int, array{0: string, 1: int, 2: mixed}> $VarBinds OID, Tag, Wert
     */
    public function Set(array $VarBinds): void
    {
        if ($this->Write === null) {
            throw new SNMPException('no write access');
        }
        $PDU = new PDU(PDU::Set, self::NewRequestID(), 0, 0, $VarBinds);
        $this->Log('Set ' . implode(', ', array_map(fn (array $VarBind): string => $VarBind[0] . ' = ' . $VarBind[2], $VarBinds)));
        $this->Transport->Send($this->Write->Wrap($PDU));
        $this->CheckStatus($this->WaitFor($this->Write, $PDU->RequestID));
    }

    /**
     * Liest höchstens MaxOIDs Werte. Ist die Antwort dem Gerät zu groß, wird die Anfrage geteilt.
     *
     * @param string[] $OIDs
     * @param array<string, int|string|null> $Result Ergebnis, wird ergänzt
     */
    private function GetChunk(array $OIDs, array &$Result): void
    {
        while (count($OIDs) > 0) {
            try {
                $Response = $this->Request(PDU::Get, $OIDs);
            } catch (ErrorStatusException $Error) {
                if (($Error->getCode() === ErrorStatusException::TooBig) && (count($OIDs) > 1)) {
                    foreach (array_chunk($OIDs, intdiv(count($OIDs) + 1, 2)) as $Half) {
                        $this->GetChunk($Half, $Result);
                    }
                    return;
                }
                if (in_array($Error->getCode(), [ErrorStatusException::NoSuchName, ErrorStatusException::GenErr], true) && isset($OIDs[$Error->Index - 1])) {
                    array_splice($OIDs, $Error->Index - 1, 1);
                    continue;
                }
                throw $Error;
            }
            foreach ($Response->VarBinds as [$OID, , $Value]) {
                if (array_key_exists($OID, $Result)) {
                    $Result[$OID] = $Value;
                }
            }
            return;
        }
    }

    /**
     * Liest eine Spalte Zeile für Zeile mit GetNext (SNMPv1).
     *
     * @return array<int|string, int|string|null> Index => Wert
     */
    private function WalkNext(string $Column): array
    {
        $Result = [];
        $Last = $Column;
        while (count($Result) < self::MaxRows) {
            try {
                $Response = $this->Request(PDU::GetNext, [$Last]);
            } catch (ErrorStatusException $Error) {
                if ($Error->getCode() === ErrorStatusException::NoSuchName) {
                    break; // Ende der MIB
                }
                throw $Error;
            }
            [$OID, , $Value] = $Response->VarBinds[0] ?? throw new ParseException('empty response');
            if (!str_starts_with($OID, $Column . '.') || (self::Compare($OID, $Last) <= 0)) {
                break;
            }
            $Result[substr($OID, strlen($Column) + 1)] = $Value;
            $Last = $OID;
        }
        return $Result;
    }

    /**
     * Liest zusammengehörige Spalten (höchstens MaxColumns) bis zu ihrem Ende.
     */
    private function WalkChunk(array $Columns): array
    {
        $Result = array_fill_keys($Columns, []);
        /** @var array<string, string> $Active Spalte => zuletzt gelesene OID */
        $Active = array_combine($Columns, $Columns);
        while (count($Active) > 0) {
            $Keys = array_keys($Active);
            // Verträgt das Gerät auch eine einzelne Zeile nicht, weniger Spalten je Anfrage.
            $Limit = count($Keys);
            while (true) {
                try {
                    $Response = $this->Request(PDU::GetBulk, array_values(array_slice($Active, 0, $Limit)), 0, $this->CurrentRepetitions);
                    break;
                } catch (ParseException | ErrorStatusException $Error) {
                    if (($Error instanceof ErrorStatusException) && ($Error->getCode() !== ErrorStatusException::TooBig)) {
                        throw $Error;
                    }
                    if ($this->CurrentRepetitions > 1) {
                        $this->CurrentRepetitions = intdiv($this->CurrentRepetitions, 2);
                    } elseif ($Limit > 1) {
                        $Limit = intdiv($Limit, 2);
                    } else {
                        throw $Error;
                    }
                    $this->Log('response too big, repetitions ' . $this->CurrentRepetitions . ', columns ' . $Limit);
                }
            }
            if (count($Response->VarBinds) === 0) {
                throw new ParseException('empty response');
            }
            $Keys = array_slice($Keys, 0, $Limit);
            foreach ($Response->VarBinds as $Position => [$OID, $Tag, $Value]) {
                $Column = $Keys[$Position % $Limit];
                if (!isset($Active[$Column])) {
                    continue;
                }
                // Ende der Spalte: andere Spalte, Ende der MIB oder keine aufsteigende OID (Schutz vor Endlosschleifen)
                if (($Tag === BER::EndOfMibView) || !str_starts_with($OID, $Column . '.') || (self::Compare($OID, $Active[$Column]) <= 0)) {
                    unset($Active[$Column]);
                    continue;
                }
                $Active[$Column] = $OID;
                $Result[$Column][substr($OID, strlen($Column) + 1)] = $Value;
            }
        }
        return $Result;
    }

    /**
     * Leseanfrage mit Wiederholung bei ausbleibender Antwort.
     *
     * @param string[] $OIDs
     */
    private function Request(int $Type, array $OIDs, int $Status = 0, int $Index = 0): PDU
    {
        $PDU = new PDU($Type, self::NewRequestID(), $Status, $Index, array_map(fn (string $OID) => [$OID, BER::Null, ''], $OIDs));
        $Message = $this->Read->Wrap($PDU);
        for ($Try = 1; ; $Try++) {
            $Name = match ($Type) {
                PDU::Get     => 'Get ',
                PDU::GetNext => 'GetNext ',
                default      => 'GetBulk ' . $Index . ' x '
            };
            $this->Log($Name . implode(', ', $OIDs));
            $this->Transport->Send($Message);
            try {
                $Response = $this->WaitFor($this->Read, $PDU->RequestID);
                $this->CheckStatus($Response);
                return $Response;
            } catch (TimeoutException $Error) {
                $this->Log('timeout, try ' . $Try);
                if ($Try >= self::Tries) {
                    throw $Error;
                }
            }
        }
    }

    /**
     * Wartet auf die Antwort mit passender Request-ID. Fremde und verspätete Pakete werden verworfen.
     */
    private function WaitFor(Security $Security, int $RequestID): PDU
    {
        $End = microtime(true) + $this->WaitTime;
        while (($Left = $End - microtime(true)) > 0) {
            $Message = $this->Transport->Receive($Left);
            if ($Message === null) {
                break;
            }
            $PDU = $Security->Unwrap($Message);
            if (($PDU->Type === PDU::Response) && ($PDU->RequestID === $RequestID)) {
                return $PDU;
            }
            $this->Log('ignored packet with other request-id');
        }
        throw new TimeoutException('no response');
    }

    /**
     * Fehlerantwort des Geräts als Ausnahme.
     */
    private function CheckStatus(PDU $Response): void
    {
        if ($Response->Status !== 0) {
            $this->Log('error-status ' . $Response->Status . ', index ' . $Response->Index);
            throw new ErrorStatusException($Response->Status, $Response->Index);
        }
    }

    private function Log(string $Text): void
    {
        if ($this->Log !== null) {
            ($this->Log)($Text);
        }
    }

    /**
     * Zufällige Request-ID (31 Bit), damit alte und gefälschte Antworten nicht passen.
     */
    private static function NewRequestID(): int
    {
        return random_int(1, 0x7FFFFFFF);
    }

    /**
     * Vergleicht zwei OIDs in der Reihenfolge der MIB.
     */
    private static function Compare(string $A, string $B): int
    {
        $PartsA = array_map('intval', explode('.', $A));
        $PartsB = array_map('intval', explode('.', $B));
        foreach ($PartsA as $Index => $Part) {
            if (!isset($PartsB[$Index])) {
                return 1;
            }
            if ($Part !== $PartsB[$Index]) {
                return $Part <=> $PartsB[$Index];
            }
        }
        return count($PartsA) <=> count($PartsB);
    }
}
