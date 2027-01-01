<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/autoload.php';
include_once __DIR__ . '/../libs/Plugwise.php';

use PHPUnit\Framework\TestCase;

// Die Stubs kennen die Funktionen der Replikation nicht.
function IPS_IsReplicationActive(): bool
{
    return ModuleTest::$ReplicationActive;
}
function IPS_GetReplicationMode(): int
{
    return ModuleTest::$ReplicationMode;
}
function IPS_IsReplicationFailoverActive(): bool
{
    return ModuleTest::$ReplicationFailover;
}

/**
 * Prüft Network, Configurator und Device als echte Instanzen an einem simulierten Stick.
 */
class ModuleTest extends TestCase
{
    private const TestStick = '{B8D3A6A2-0C0A-4C55-8C4E-7A1D93E5F612}';
    private const Configurator = '{4C481455-ACE8-45FF-9C5E-02C8F70CEBC7}';
    private const NodeA = '000D6F0000111111';
    private const NodeB = '000D6F0000222222';

    public static bool $ReplicationActive = false;
    public static int $ReplicationMode = 1;
    public static bool $ReplicationFailover = false;

    private int $StickID;
    private int $NetworkID;

    protected function setUp(): void
    {
        self::$ReplicationActive = false;
        self::$ReplicationMode = 1;
        self::$ReplicationFailover = false;
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/IOStubs/library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/TestStick/library.json');
        parent::setUp();
        $this->StickID = IPS_CreateInstance(self::TestStick);
        PlugwiseTestStick::$Sent = [];
        PlugwiseTestStick::$Nodes = [self::NodeA, self::NodeB];
        PlugwiseTestStick::$AnswerReset = true;
        $this->NetworkID = IPS_CreateInstance(\Plugwise\GUID::Network);
        IPS_ConnectInstance($this->NetworkID, $this->StickID);
        // Der Simulator führt keine Uhr, das Setzen der Zeit meldet deshalb einen Fehler.
        $this->Quiet(fn () => IPS_ApplyChanges($this->NetworkID));
        $this->FinishSearch();
    }

    public function testNetworkStartsAndShowsStickMAC(): void
    {
        $this->assertSame(IS_ACTIVE, $this->InstanceStatus($this->NetworkID));
        $this->assertSame(PlugwiseTestStick::StickMAC, $this->Summary($this->NetworkID));
        $this->assertSame([self::NodeA, self::NodeB], array_column($this->FormValues($this->NetworkID), 'NodeMAC'));
    }

    public function testSecondTriggerDoesNotRestartRunningNetwork(): void
    {
        PlugwiseTestStick::$Sent = [];
        $this->Message($this->NetworkID, $this->StickID, IM_CHANGESTATUS, [IS_ACTIVE]);
        $this->Message($this->NetworkID, 0, IPS_KERNELSTARTED, []);
        $this->Message($this->NetworkID, $this->NetworkID, FM_CONNECT, [$this->StickID]);
        $this->assertSame([], PlugwiseTestStick::$Sent);
        $this->assertCount(2, $this->FormValues($this->NetworkID));
    }

    public function testNetworkRestartsAfterReconnect(): void
    {
        $Stick = $this->Intf($this->StickID);
        $Stick->SetStatusForTest(IS_EBASE);
        $this->Message($this->NetworkID, $this->StickID, IM_CHANGESTATUS, [IS_EBASE]);
        $this->assertSame(IS_INACTIVE, $this->InstanceStatus($this->NetworkID));
        $this->assertSame([], $this->FormValues($this->NetworkID));
        $Stick->SetStatusForTest(IS_ACTIVE);
        $this->Message($this->NetworkID, $this->StickID, IM_CHANGESTATUS, [IS_ACTIVE]);
        $this->FinishSearch();
        $this->assertSame(IS_ACTIVE, $this->InstanceStatus($this->NetworkID));
        $this->assertCount(2, $this->FormValues($this->NetworkID));
    }

    public function testStandbyOfParentKeepsNetworkSilent(): void
    {
        $this->Intf($this->StickID)->SetStatusForTest(106);
        PlugwiseTestStick::$Sent = [];
        IPS_ApplyChanges($this->NetworkID);
        $this->assertSame(IS_INACTIVE, $this->InstanceStatus($this->NetworkID));
        $this->assertSame([], PlugwiseTestStick::$Sent);
    }

    /**
     * Zurückstufen: Symcon ruft ApplyChanges auf, während der IO noch aktiv sein kann.
     */
    public function testDemotedNetworkStopsAndKeepsValues(): void
    {
        $Values = $this->Values($this->NetworkID);
        $this->assertNotEmpty($Values);
        PlugwiseTestStick::$Sent = [];
        self::$ReplicationActive = true;
        IPS_ApplyChanges($this->NetworkID);
        $this->assertSame(106, $this->InstanceStatus($this->NetworkID));
        $this->Intf($this->StickID)->SetStatusForTest(106);
        $this->Message($this->NetworkID, $this->StickID, IM_CHANGESTATUS, [106]);
        $this->Message($this->NetworkID, 0, IPS_KERNELSTARTED, []);
        $this->assertSame(106, $this->InstanceStatus($this->NetworkID));
        $this->assertSame([], PlugwiseTestStick::$Sent);
        $this->assertSame($Values, $this->Values($this->NetworkID));
        foreach (['SearchNodes', 'DisableNetworkJoining', 'SyncTime'] as $Timer) {
            $this->assertSame(0, $this->TimerInterval($this->NetworkID, $Timer), $Timer);
        }
    }

    /**
     * Im Fehlerstatus ruft Symcon kein ApplyChanges auf, dann zählt der Statuswechsel des IO.
     */
    public function testDemotedNetworkInErrorFollowsIO(): void
    {
        (new ReflectionMethod($this->Intf($this->NetworkID), 'SetStatus'))->invoke($this->Intf($this->NetworkID), 204);
        self::$ReplicationActive = true;
        $this->Intf($this->StickID)->SetStatusForTest(106);
        $this->Message($this->NetworkID, $this->StickID, IM_CHANGESTATUS, [106]);
        $this->assertSame(106, $this->InstanceStatus($this->NetworkID));
    }

    #[PHPUnit\Framework\Attributes\DataProvider('PromotionOrder')]
    public function testPromotedNetworkStarts(bool $IOFirst): void
    {
        $DeviceID = $this->CreateDevice(self::NodeA);
        self::$ReplicationActive = true;
        $this->Intf($this->StickID)->SetStatusForTest(106);
        IPS_ApplyChanges($this->NetworkID);
        IPS_ApplyChanges($DeviceID);
        $this->assertSame(0, $this->TimerInterval($DeviceID, \Plugwise\Node\Timer::RequestState));
        self::$ReplicationActive = false;
        $PromoteIO = function (): void
        {
            $this->Intf($this->StickID)->SetStatusForTest(IS_ACTIVE);
            $this->Quiet(fn () => $this->Message($this->NetworkID, $this->StickID, IM_CHANGESTATUS, [IS_ACTIVE]));
        };
        if ($IOFirst) {
            $PromoteIO();
        }
        $this->Quiet(fn () => IPS_ApplyChanges($this->NetworkID));
        if (!$IOFirst) {
            $this->assertSame(IS_INACTIVE, $this->InstanceStatus($this->NetworkID));
            $PromoteIO();
        }
        $this->FinishSearch();
        $this->assertSame(IS_ACTIVE, $this->InstanceStatus($this->NetworkID));
        $this->assertCount(2, $this->FormValues($this->NetworkID));
        $this->Quiet(fn () => $this->Message($DeviceID, $this->NetworkID, IM_CHANGESTATUS, [IS_ACTIVE]));
        $this->assertGreaterThan(0, $this->TimerInterval($DeviceID, \Plugwise\Node\Timer::RequestState));
    }

    public static function PromotionOrder(): array
    {
        return ['IO zuerst' => [true], 'Network zuerst' => [false]];
    }

    /**
     * Schalten und Abfragen melden den StandBy, das Gerät gilt aber nicht als ausgefallen.
     */
    public function testDeviceInStandbyKeepsReachableAndStatus(): void
    {
        $DeviceID = $this->CreateDevice(self::NodeA);
        $Device = $this->Intf($DeviceID);
        $ReachableID = IPS_GetObjectIDByIdent('Reachable', $DeviceID);
        (new ReflectionMethod($Device, 'SetValue'))->invoke($Device, 'Reachable', true);
        (new ReflectionMethod($Device, 'SetStatus'))->invoke($Device, IS_ACTIVE);
        self::$ReplicationActive = true;
        PlugwiseTestStick::$Sent = [];
        foreach ([fn () => $Device->RequestState(), fn () => $Device->SwitchMode(true)] as $Call) {
            ob_start();
            $Result = $Call();
            $Output = ob_get_clean();
            $this->assertFalse($Result);
            $this->assertNotSame('', $Output);
        }
        $this->assertSame([], PlugwiseTestStick::$Sent);
        $this->assertTrue(GetValue($ReachableID));
        $this->assertSame(IS_ACTIVE, $this->InstanceStatus($DeviceID));
    }

    /**
     * Nur der Slave im StandBy hält still: nicht im Modus Parallel und nicht, solange er den Master vertritt.
     */
    public function testParallelModeAndFailoverKeepNetworkRunning(): void
    {
        self::$ReplicationActive = true;
        foreach ([[0, false], [1, true]] as [self::$ReplicationMode, self::$ReplicationFailover]) {
            $this->Quiet(fn () => IPS_ApplyChanges($this->NetworkID));
            $this->FinishSearch();
            $this->assertSame(IS_ACTIVE, $this->InstanceStatus($this->NetworkID));
        }
    }

    public function testKernelStartedStartsWaitingNetwork(): void
    {
        $Stick = $this->Intf($this->StickID);
        $Stick->SetStatusForTest(IS_INACTIVE);
        IPS_ApplyChanges($this->NetworkID);
        $Stick->SetStatusForTest(IS_ACTIVE);
        $this->Message($this->NetworkID, 0, IPS_KERNELSTARTED, []);
        $this->FinishSearch();
        $this->assertSame(IS_ACTIVE, $this->InstanceStatus($this->NetworkID));
    }

    /**
     * Nach dem Start von Symcon fehlte der Parent, Timer und Formular blieben ohne Funktion.
     */
    public function testDeviceAndConfiguratorCatchUpAtKernelStart(): void
    {
        $DeviceID = $this->CreateDevice(self::NodeA);
        $ConfiguratorID = $this->CreateChild(self::Configurator);
        foreach ([$DeviceID, $ConfiguratorID] as $InstanceID) {
            // Zustand nach ApplyChanges vor KR_READY
            $this->Intf($InstanceID)->ParentID = 0;
            $this->Message($InstanceID, 0, IPS_KERNELSTARTED, []);
            $this->assertSame($this->NetworkID, $this->Intf($InstanceID)->ParentID);
        }
        $this->assertGreaterThan(0, $this->TimerInterval($DeviceID, \Plugwise\Node\Timer::RequestState));
        $this->assertGreaterThan(0, $this->TimerInterval($DeviceID, \Plugwise\Node\Timer::SetTime));
        $this->assertStringNotContainsString('PopupAlert', IPS_GetConfigurationForm($ConfiguratorID));
    }

    /**
     * Die Stubs melden immer KR_READY, daher Prüfung am Quelltext.
     */
    public function testAllModulesHandleKernelStart(): void
    {
        foreach (['PlugwiseNetwork', 'PlugwiseDevice', 'PlugwiseConfigurator'] as $Module) {
            $Code = file_get_contents(__DIR__ . '/../' . $Module . '/module.php');
            $Apply = strstr(strstr($Code, 'function ApplyChanges'), "\n    }\n", true);
            $Register = strpos($Apply, 'RegisterMessage(0, IPS_KERNELSTARTED)');
            $this->assertIsInt($Register, $Module);
            $this->assertLessThan(strpos($Apply, 'IPS_GetKernelRunlevel()'), $Register, $Module);
            $this->assertStringContainsString('$Message == IPS_KERNELSTARTED', $Code, $Module);
        }
    }

    public function testConfigurationForParentDependsOnIO(): void
    {
        $NetworkID = IPS_CreateInstance(\Plugwise\GUID::Network);
        $this->assertSame('{}', IPS_GetConfigurationForParent($NetworkID));
        $Socket = IPS_CreateInstance(\Plugwise\GUID::ClientSocket);
        IPS_ConnectInstance($NetworkID, $Socket);
        $this->assertSame('{}', IPS_GetConfigurationForParent($NetworkID));
        IPS_DisconnectInstance($NetworkID);
        $Serial = IPS_CreateInstance(\Plugwise\GUID::SerialPort);
        IPS_ConnectInstance($NetworkID, $Serial);
        $this->assertSame('115200', json_decode(IPS_GetConfigurationForParent($NetworkID), true)['BaudRate']);
        $Parents = json_decode($this->Intf($NetworkID)->GetCompatibleParents(), true)['moduleIDs'];
        $this->assertSame([\Plugwise\GUID::SerialPort, \Plugwise\GUID::ClientSocket], $Parents);
    }

    public function testSummaryShowsInterfaceWithoutStick(): void
    {
        $Serial = IPS_CreateInstance(\Plugwise\GUID::SerialPort);
        IPS_SetConfiguration($Serial, json_encode(['Port' => 'COM3']));
        IPS_ApplyChanges($Serial);
        IPS\InstanceManager::setStatus($Serial, IS_INACTIVE);
        $NetworkID = IPS_CreateInstance(\Plugwise\GUID::Network);
        IPS_ConnectInstance($NetworkID, $Serial);
        $this->Message($NetworkID, $NetworkID, FM_CONNECT, [$Serial]);
        $this->assertSame('COM3', $this->Summary($NetworkID));
        IPS_SetConfiguration($Serial, json_encode(['Port' => 'COM4']));
        IPS_ApplyChanges($Serial);
        $this->Message($NetworkID, $Serial, IM_CHANGESETTINGS, []);
        $this->assertSame('COM4', $this->Summary($NetworkID));
    }

    public function testNodeListFollowsDeviceInstances(): void
    {
        $NotConfigured = $this->Intf($this->NetworkID)->Translate('Not configured in Symcon');
        $DeviceID = $this->CreateDevice(self::NodeA);
        IPS_SetName($DeviceID, 'Lampe');
        $this->assertSame(['Lampe', $NotConfigured], array_column($this->FormValues($this->NetworkID), 'name'));
        // MAC geändert
        IPS_SetConfiguration($DeviceID, json_encode(['NodeMAC' => self::NodeB]));
        $this->Quiet(fn () => IPS_ApplyChanges($DeviceID));
        $this->assertSame([$NotConfigured, 'Lampe'], array_column($this->FormValues($this->NetworkID), 'name'));
        $this->assertGreaterThan(0, $this->TimerInterval($this->NetworkID, \Plugwise\Network\Timer::UpdateForms));
        // Instanz gelöscht
        IPS_RequestAction($this->NetworkID, 'UpdateForms', '');
        $this->assertSame(0, $this->TimerInterval($this->NetworkID, \Plugwise\Network\Timer::UpdateForms));
        array_map('IPS_DeleteVariable', IPS_GetChildrenIDs($DeviceID));
        IPS_DeleteInstance($DeviceID);
        $this->Message($this->NetworkID, $this->NetworkID, FM_CHILDREMOVED, [$DeviceID]);
        $this->assertSame([$NotConfigured, $NotConfigured], array_column($this->FormValues($this->NetworkID), 'name'));
        $this->assertSame([], $this->Intf($this->NetworkID)->Devices);
        $this->assertGreaterThan(0, $this->TimerInterval($this->NetworkID, \Plugwise\Network\Timer::UpdateForms));
    }

    public function testExcludedNodeLeavesListAndConfiguratorIsInformed(): void
    {
        $ConfiguratorID = $this->CreateChild(self::Configurator);
        $this->assertSame(PlugwiseTestStick::StickMAC, $this->Summary($ConfiguratorID));
        $this->assertCount(3, $this->FormValues($ConfiguratorID)); // Circle+ und zwei Nodes
        $this->assertTrue($this->Intf($this->NetworkID)->RequestExcludeOfNode(self::NodeA));
        $this->assertSame([self::NodeB], array_column($this->FormValues($this->NetworkID), 'NodeMAC'));

        IPS_RequestAction($this->NetworkID, 'UpdateForms', '');
        $this->assertContains('Receive', array_column(IPS\DebugServer::getDebugMessages($ConfiguratorID), 'Message'));
        $this->assertCount(2, $this->FormValues($ConfiguratorID));
    }

    public function testExcludedNodeLeavesListWithoutResetAnswer(): void
    {
        PlugwiseTestStick::$AnswerReset = false;
        $this->assertFalse($this->Intf($this->NetworkID)->RequestExcludeOfNode(self::NodeA));
        $this->assertSame([self::NodeB], array_column($this->FormValues($this->NetworkID), 'NodeMAC'));
    }

    public function testJoinedNodeIsListedAndJoiningIsSwitchedOff(): void
    {
        $NodeMAC = '000D6F0000333333';
        $this->assertTrue($this->Intf($this->NetworkID)->EnableNetworkJoining(true));
        $JoiningID = IPS_GetObjectIDByIdent('JoiningActive', $this->NetworkID);
        $this->assertTrue(GetValue($JoiningID));
        $this->Intf($this->StickID)->NodeJoined($NodeMAC);
        $this->assertSame([self::NodeA, self::NodeB, $NodeMAC], array_column($this->FormValues($this->NetworkID), 'NodeMAC'));
        $this->assertFalse(GetValue($JoiningID));
    }

    /**
     * Aus dem Datenempfang heraus darf nicht auf den Stick gewartet werden, seine Antwort käme erst danach an.
     * Der simulierte Stick antwortet sofort, daher Prüfung am Quelltext.
     */
    public function testReceivedFramesDoNotWaitForStick(): void
    {
        $Code = file_get_contents(__DIR__ . '/../PlugwiseNetwork/module.php');
        $Decode = strstr(strstr($Code, 'function Decode('), "\n    }\n", true);
        $this->assertStringContainsString('"JoiningActive",false', $Decode);
        $this->assertStringNotContainsString('$this->EnableNetworkJoining(', $Decode);
        $this->assertStringNotContainsString('$this->Send(', $Decode);
    }

    private function CreateChild(string $ModuleID, array $Configuration = []): int
    {
        $InstanceID = IPS_CreateInstance($ModuleID);
        IPS_ConnectInstance($InstanceID, $this->NetworkID);
        IPS_SetConfiguration($InstanceID, json_encode((object) $Configuration));
        $this->Quiet(fn () => IPS_ApplyChanges($InstanceID));
        return $InstanceID;
    }

    private function CreateDevice(string $NodeMAC): int
    {
        return $this->CreateChild(\Plugwise\GUID::Node, ['NodeMAC' => $NodeMAC]);
    }

    private function Values(int $InstanceID): array
    {
        $Values = [];
        foreach (IPS_GetChildrenIDs($InstanceID) as $VariableID) {
            $Values[IPS_GetObject($VariableID)['ObjectIdent']] = GetValue($VariableID);
        }
        return $Values;
    }

    private function FinishSearch(): void
    {
        for ($i = 0; ($i < 20) && ($this->TimerInterval($this->NetworkID, \Plugwise\Network\Timer::SearchNodes) > 0); $i++) {
            IPS_RequestAction($this->NetworkID, 'SearchNodes', '');
        }
    }

    private function Message(int $InstanceID, int $SenderID, int $Message, array $Data): void
    {
        $this->Intf($InstanceID)->MessageSink(0, $SenderID, $Message, $Data);
    }

    private function Quiet(Closure $Call): void
    {
        ob_start();
        try {
            $Call();
        } finally {
            ob_end_clean();
        }
    }

    private function FormValues(int $InstanceID): array
    {
        $Find = function (array $Form) use (&$Find): ?array
        {
            foreach ($Form as $Element) {
                if (!is_array($Element)) {
                    continue;
                }
                if (($Element['name'] ?? null) === 'Nodes') {
                    return $Element['values'];
                }
                $Values = $Find($Element);
                if ($Values !== null) {
                    return $Values;
                }
            }
            return null;
        };
        return $Find(json_decode(IPS_GetConfigurationForm($InstanceID), true));
    }

    private function TimerInterval(int $InstanceID, string $Ident): int
    {
        return (new ReflectionMethod($this->Intf($InstanceID), 'GetTimerInterval'))->invoke($this->Intf($InstanceID), $Ident);
    }

    private function Intf(int $InstanceID): object
    {
        return IPS\InstanceManager::getInstanceInterface($InstanceID);
    }

    private function InstanceStatus(int $InstanceID): int
    {
        return IPS_GetInstance($InstanceID)['InstanceStatus'];
    }

    private function Summary(int $InstanceID): string
    {
        return IPS_GetObject($InstanceID)['ObjectSummary'];
    }
}
