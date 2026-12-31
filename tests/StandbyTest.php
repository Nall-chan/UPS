<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

include_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/ReplicationState.php';

/**
 * Prüft, dass eine Instanz auf dem Slave einer Replikation im StandBy keine Verbindung aufbaut.
 * Der Dienst ist hier nur ein offener Port, an dem jede Verbindung auffällt.
 */
class StandbyTest extends TestCase
{
    /** @var resource */
    private $Server;

    /** @var resource Derselbe Port für UDP (SNMP) */
    private $UdpServer;

    public function setUp(): void
    {
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/CoreStubs/library.json');
        parent::setUp();
        ReplicationState::$Active = true;
        ReplicationState::$Failover = false;
        $this->Server = stream_socket_server('tcp://127.0.0.1:0');
        $this->UdpServer = stream_socket_server('udp://' . stream_socket_get_name($this->Server, false), $Code, $Error, STREAM_SERVER_BIND);
        stream_set_blocking($this->UdpServer, false);
    }

    public function tearDown(): void
    {
        ReplicationState::$Active = false;
        ReplicationState::$Failover = false;
        fclose($this->Server);
        fclose($this->UdpServer);
        parent::tearDown();
    }

    /**
     * Modul => [Modul-ID, Aufrufe öffentlicher Funktionen, die sonst senden].
     *
     * @return array<string, array{0: string, 1: array<int, array>}>
     */
    public static function modules(): array
    {
        return [
            'UPSApcupsd' => ['{85A59147-A3C6-4086-AFD2-01F3B47A1DED}', [['RequestState']]],
            'UPSNut'     => ['{684704A0-D722-4EE2-AEED-2527BC31ACC4}', [
                ['RequestState'], ['StartBatteryTest', false], ['StopBatteryTest'], ['SetBeeper', true], ['MuteBeeper'],
                ['SwitchOutlet', 1, false], ['SendCommand', 'load.off', '']
            ]],
            'UPSSnmp'    => ['{9281A600-8E0F-47EA-A5CF-18AE46B33B07}', [['RequestState'], ['StartBatteryTest'], ['StopBatteryTest']]]
        ];
    }

    #[DataProvider('modules')]
    public function testStandbySendsNothing(string $ModuleID, array $Calls): void
    {
        [$Iid, $Output] = $this->createInstance($ModuleID, true);
        $this->assertSame('', $Output);
        $this->assertSame(106, IPS_GetInstance($Iid)['InstanceStatus']);
        $Intf = IPS\InstanceManager::getInstanceInterface($Iid);
        $Status = GetValue(IPS_GetObjectIDByIdent('STATUS', $Iid));

        foreach ($Calls as $Call) {
            ob_start();
            $Result = $Intf->{$Call[0]}(...array_slice($Call, 1));
            $this->assertSame('This system is in standby, no request is sent.' . PHP_EOL, ob_get_clean(), $Call[0]);
            $this->assertFalse($Result, $Call[0]);
        }
        // Kernelstart und das Öffnen des Formulars
        $Intf->MessageSink(1, 0, IPS_KERNELSTARTED, []);
        $Form = json_decode($Intf->GetConfigurationForm(), true);
        $this->assertContains(106, array_column($Form['status'], 'code'));
        $this->assertFalse($this->connected());
        $this->assertSame(106, IPS_GetInstance($Iid)['InstanceStatus']);
        // Die Werte des Masters bleiben unverändert
        $this->assertSame($Status, GetValue(IPS_GetObjectIDByIdent('STATUS', $Iid)));
        $this->assertSame('Standby', (new ReflectionMethod($Intf, 'GetTileData'))->invoke($Intf)['state']['key']);
    }

    /**
     * Beim Befördern und Zurückstufen ruft Symcon ApplyChanges auf.
     */
    #[DataProvider('modules')]
    public function testPromoteAndDemote(string $ModuleID): void
    {
        [$Iid] = $this->createInstance($ModuleID, true);
        ReplicationState::$Failover = true;
        ob_start();
        IPS_ApplyChanges($Iid);
        ob_end_clean();
        $this->assertTrue($this->connected());
        // Der offene Port antwortet nicht: Fehlerstatus statt StandBy
        $this->assertGreaterThanOrEqual(200, IPS_GetInstance($Iid)['InstanceStatus']);

        ReplicationState::$Failover = false;
        IPS_ApplyChanges($Iid);
        $this->assertFalse($this->connected());
        $this->assertSame(106, IPS_GetInstance($Iid)['InstanceStatus']);
    }

    #[DataProvider('modules')]
    public function testWithoutHostInactive(string $ModuleID): void
    {
        [$Iid] = $this->createInstance($ModuleID, false);
        $this->assertSame(104, IPS_GetInstance($Iid)['InstanceStatus']);
    }

    /**
     * @return array{0: int, 1: string} Instanz-ID und Ausgabe beim Anlegen.
     */
    private function createInstance(string $ModuleID, bool $Host): array
    {
        ob_start();
        $Iid = IPS_CreateInstance($ModuleID);
        $Config = [
            'Host'    => $Host ? '127.0.0.1' : '',
            'Port'    => (int) explode(':', stream_socket_get_name($this->Server, false))[1],
            'Timeout' => 1
        ];
        if (array_key_exists('ReadCommunity', json_decode(IPS_GetConfiguration($Iid), true))) {
            $Config['ReadCommunity'] = 'test-read';
        }
        IPS_SetConfiguration($Iid, json_encode($Config));
        IPS_ApplyChanges($Iid);
        return [$Iid, ob_get_clean()];
    }

    /**
     * Holt alle wartenden Verbindungen ab.
     */
    private function connected(): bool
    {
        $Found = false;
        while (($Client = @stream_socket_accept($this->Server, 0)) !== false) {
            fclose($Client);
            $Found = true;
        }
        while ((string) @stream_socket_recvfrom($this->UdpServer, 65535) !== '') {
            $Found = true;
        }
        return $Found;
    }
}
