<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use UPS\NUT\Fields;
use UPS\SNMP\BER;
use UPS\SNMP\Client;
use UPS\SNMP\CommunityV1;
use UPS\SNMP\CommunityV2c;
use UPS\SNMP\ParseException;
use UPS\SNMP\PDU;
use UPS\SNMP\PowerNetMib;
use UPS\SNMP\UpsMib;

require_once __DIR__ . '/../libs/SnmpLib.php';

/**
 * Prüft Kodierung und Tabellen der SNMP-Abfrage ohne Symcon und ohne Netzwerk.
 */
class SnmpProtocolTest extends TestCase
{
    public function testMessageBytes(): void
    {
        // Von Hand nach RFC 1157/1901: Get sysDescr.0, Community public, Request-ID 0x01020304
        $PDU = new PDU(PDU::Get, 0x01020304, 0, 0, [['1.3.6.1.2.1.1.1.0', BER::Null, '']]);
        $Tail = '04067075626c6963' . 'a01c' . '020401020304' . '020100' . '020100' . '300e' . '300c' . '06082b06010201010100' . '0500';
        $this->assertSame('3029' . '020100' . $Tail, bin2hex((new CommunityV1('public'))->Wrap($PDU)));
        $this->assertSame('3029' . '020101' . $Tail, bin2hex((new CommunityV2c('public'))->Wrap($PDU)));
        $PDU->Type = PDU::GetNext;
        $this->assertStringContainsString('a11c', bin2hex((new CommunityV1('public'))->Wrap($PDU)));
    }

    public function testSetOfObjectIdentifier(): void
    {
        // upsTestId.0 = upsTestQuickBatteryTest
        $PDU = new PDU(PDU::Set, 1, 0, 0, [[UpsMib::TestId, BER::ObjectIdentifier, UpsMib::TestQuickBattery]]);
        $this->assertStringEndsWith('060a2b06010201210107' . '0100' . '060a2b06010201210107' . '0704', bin2hex($PDU->Encode()));
    }

    public function testVersionMustMatch(): void
    {
        $Message = (new CommunityV1('x'))->Wrap(new PDU(PDU::Response, 1));
        $this->assertSame(PDU::Response, (new CommunityV1('x'))->Unwrap($Message)->Type);
        $this->expectException(ParseException::class);
        (new CommunityV2c('x'))->Unwrap($Message);
    }

    /**
     * Zugangsdaten erscheinen weder in Ausgaben noch im Debug.
     */
    public function testCommunityIsHidden(): void
    {
        $this->assertStringNotContainsString('geheim', print_r(new CommunityV1('geheim'), true));
        $Source = file_get_contents(__DIR__ . '/../UPSSnmp/module.php');
        $this->assertDoesNotMatchRegularExpression('/SendDebug\([^;]*Community/', $Source);
        $this->assertDoesNotMatchRegularExpression('/Log\([^;]*(Community|Message)/', file_get_contents(__DIR__ . '/../libs/SNMP.php'));
    }

    /**
     * Jeder Wert ist einer Variable des Moduls zugeordnet, jede OID ist gültig und kommt nur einmal vor.
     */
    public function testValueTables(): void
    {
        foreach ([UpsMib::Values, PowerNetMib::Values] as $Values) {
            $this->assertSame([], array_values(array_diff(array_keys($Values), array_keys(Fields::All), [Fields::RealPower])));
            $OIDs = array_merge(array_column($Values, 0), array_filter(array_column($Values, 3)));
            $this->assertSame($OIDs, array_unique($OIDs));
            foreach ($OIDs as $OID) {
                $this->assertSame($OID, BER::OID(substr(BER::EncodeOID($OID), 2)));
            }
        }
    }

    /**
     * Das Modul sendet nur Selbsttest und Abbruch, nichts zum Abschalten.
     */
    public function testOnlySelfTestIsWritten(): void
    {
        $Source = file_get_contents(__DIR__ . '/../libs/SnmpLib.php');
        $this->assertSame(2, substr_count($Source, '->Set('));
        $this->assertStringContainsString('->Set([[PowerNetMib::TestDiagnostics, BER::Integer, 2]])', $Source);
        $this->assertSame(['UpsMib::TestQuickBattery', 'UpsMib::TestAbort'], preg_match_all('/\$this->SetTest\((\S+)\);/', $Source, $Match) ? $Match[1] : []);
        $this->assertStringNotContainsString('->Set(', file_get_contents(__DIR__ . '/../UPSSnmp/module.php'));
        $this->assertSame(2, Client::Tries);
    }
}
