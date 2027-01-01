<?php

declare(strict_types=1);

/**
 * @package       Plugwise
 * @file          module.php
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2017-2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 * @version       2.12
 *
 */
require_once __DIR__ . '/../libs/Plugwise.php';  // diverse Klassen
eval('declare(strict_types=1);namespace PlugwiseNetwork {?>' . file_get_contents(__DIR__ . '/../libs/helper/VariableHelper.php') . '}');

/**
 * PlugwiseSplitter Klasse für die Kommunikation mit der RF-Stick für das Plugwise-Netzwerk.
 * Enthält den Namespace PLUGWISE.
 * Erweitert IPSModule.
 *
 * @package       Plugwise
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2017-2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 * @version       2.12
 * @property int $ParentID Die InstanzeID des IO-Parent
 * @property int $FrameID
 * @property int $LastFrameID
 * @property \Plugwise\Frame[] $ReplyData
 * @property string $BufferIN
 * @property string $CirclePlusMAC
 * @property string $StickMAC
 * @property string $NetworkID
 * @property array $NewNodes
 * @property array $Nodes
 * @property array $Devices Angemeldete Geräte-Instanzen (InstanzID => MAC)
 * @property bool $RestartNetwork Während eines laufenden Starts wurde ein weiterer Start angefordert
 * @property int $SearchIndex
 * @property int $SearchErrors Anzahl der aufeinanderfolgenden Fehlversuche beim Suchen der Nodes
 * @property int $NetworkState
 * @property int $DisableNetworkJoiningTime
 * @method bool lock(string $ident)
 * @method void unlock(string $ident)
 * @method bool IsReplicationStandby()
 * @method void SetValueBoolean(string $Ident, bool $value)
 * @method void SetValueInteger(string $Ident, int $value)
 * @method void SetValueString(string $Ident, string $value)
 * @method int IORegisterParent()
 * @method bool IORequestAction(string $Ident, mixed $Value)
 * @method void IOMessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data)
 */
class PlugwiseNetwork extends IPSModuleStrict
{
    use \Plugwise\BufferHelper,
        \Plugwise\DebugHelper,
        \Plugwise\FormHelper,
        \PlugwiseNetwork\VariableHelper,
        \Plugwise\Semaphore,
        \Plugwise\ReplicationStandby,
        \Plugwise\InstanceStatus{
            \Plugwise\InstanceStatus::MessageSink as IOMessageSink;
            \Plugwise\InstanceStatus::RequestAction as IORequestAction;
            \Plugwise\InstanceStatus::RegisterParent as IORegisterParent;
        }
    /** Anzahl der Fehlversuche in Folge, nach denen die Suche nach Nodes abgebrochen wird. */
    private const MaxSearchErrors = 3;

    /** Abstand in Sekunden, in dem die Uhr des Circle+ geprüft wird. */
    private const SyncTimeInterval = 600;

    /** Abweichung in Sekunden, ab der die Uhr des Circle+ neu gesetzt wird. */
    private const MaxTimeDeviation = 60;

    /** Verzögerung in Millisekunden, um mehrere Änderungen in einer Aktualisierung der Formulare zusammenzufassen. */
    private const UpdateFormsDelay = 500;

    /**
     * Create
     *
     * @return void
     */
    public function Create(): void
    {
        parent::Create();
        $this->ParentID = 0;
        $this->FrameID = 0;
        $this->LastFrameID = 0;
        $this->ReplyData = [];
        $this->BufferIN = '';
        $this->CirclePlusMAC = '';
        $this->StickMAC = '';
        $this->NetworkID = '';
        $this->NewNodes = [];
        $this->Nodes = [];
        $this->Devices = [];
        $this->RestartNetwork = false;
        $this->SearchIndex = 0;
        $this->SearchErrors = 0;
        $this->NetworkState = \Plugwise\NetworkState::StickNotFound;
        $this->DisableNetworkJoiningTime = 0;
        $this->RegisterTimer(Plugwise\Network\Timer::SearchNodes, 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'SearchNodes\', \'\');');
        $this->RegisterTimer(Plugwise\Network\Timer::DisableNetworkJoining, 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'DisableNetworkJoining\', \'\');');
        $this->RegisterTimer(Plugwise\Network\Timer::SyncTime, 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'SyncTime\', \'\');');
        $this->RegisterTimer(Plugwise\Network\Timer::UpdateForms, 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'UpdateForms\', \'\');');
    }

    /**
     * ApplyChanges
     *
     * @return void
     */
    public function ApplyChanges(): void
    {
        $this->SetStatus($this->IsReplicationStandby() ? \Plugwise\Replication::StatusStandby : IS_INACTIVE);
        $this->RegisterMessage($this->InstanceID, FM_CONNECT);
        $this->RegisterMessage($this->InstanceID, FM_DISCONNECT);
        $this->RegisterMessage($this->InstanceID, FM_CHILDREMOVED);
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        $this->ReplyData = [];
        $this->BufferIN = '';
        $this->CirclePlusMAC = '';
        $this->StickMAC = '';
        $this->NetworkID = '';
        $this->NewNodes = [];
        $this->Nodes = [];
        $this->Devices = [];
        $this->FrameID = 0;
        $this->LastFrameID = 0;
        $this->ParentID = 0;
        $this->NetworkState = \Plugwise\NetworkState::StickNotFound;
        $this->SearchIndex = 0;
        $this->SearchErrors = 0;
        $this->DisableNetworkJoiningTime = 0;
        parent::ApplyChanges();
        $this->RegisterParent();
        // Slave einer Replikation: nicht starten und keine Variablen ändern, die Daten kommen vom Master.
        // Beim Befördern und Zurückstufen ruft Symcon ApplyChanges für Instanzen im Status 106 und 102 auf.
        if ($this->IsReplicationStandby()) {
            $this->EnterStandby();
            return;
        }
        $this->RegisterVariableString(
            'NetworkID',
            $this->Translate('Network ID'),
            []
        );
        $this->RegisterVariableBoolean(
            'TimeSync',
            $this->Translate('Circle+ time ok'),
            []
        );
        $this->RegisterVariableBoolean(
            'ScanNetwork',
            $this->Translate('Searching active'),
            []
        );
        $this->RegisterVariableBoolean(
            'JoiningActive',
            $this->Translate('Joining active'),
            [
                'PRESENTATION' => VARIABLE_PRESENTATION_SWITCH
            ]
        );
        $this->EnableAction('JoiningActive');
        $this->RegisterVariableString(
            'Hardware',
            $this->Translate('Hardware'),
            []
        );
        // Bis Version 2.0 war Firmware ein String; RegisterVariableInteger migriert den Typ der vorhandenen Variable.
        $this->RegisterVariableInteger(
            'Firmware',
            $this->Translate('Firmware'),
            [
                'PRESENTATION'    => VARIABLE_PRESENTATION_DATE_TIME,
                'TEMPLATE'        => VARIABLE_TEMPLATE_DATE
            ]
        );
        // Beim Start von Symcon holt MessageSink den Rest mit IPS_KERNELSTARTED nach.
        if (IPS_GetKernelRunlevel() != KR_READY) {
            return;
        }
        $this->UpdateSummary();
        if ($this->HasActiveParent()) {
            $this->StartNetwork();
        }
    }

    /**
     * GetCompatibleParents
     *
     * @return string
     */
    public function GetCompatibleParents(): string
    {
        return json_encode(
            [
                'type'     => 'require',
                'moduleIDs'=> [
                    \Plugwise\GUID::SerialPort,
                    \Plugwise\GUID::ClientSocket
                ]
            ]
        );
    }

    /**
     * MessageSink
     *
     * @param  int $TimeStamp
     * @param  int $SenderID
     * @param  int $Message
     * @param  array $Data
     * @return void
     */
    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message == IPS_KERNELSTARTED) {
            $this->KernelReady();
            return;
        }
        // Vor KR_READY sind die Instanzen der Parents noch nicht nutzbar.
        if (IPS_GetKernelRunlevel() != KR_READY) {
            return;
        }
        switch ($Message) {
            case FM_CHILDREMOVED:
                $this->RemoveMissingDevices();
                return;
            case IM_CHANGESETTINGS:
                if ($SenderID == $this->ParentID) {
                    $this->UpdateSummary();
                }
                return;
            case FM_DISCONNECT:
                $this->StickMAC = '';
                $this->ConnectionLost();
                break;
            case IM_CHANGESTATUS:
                if (($SenderID == $this->ParentID) && ($Data[0] != IS_ACTIVE)) {
                    $this->ConnectionLost();
                }
                break;
        }
        $this->IOMessageSink($TimeStamp, $SenderID, $Message, $Data);
        if (($Message == FM_CONNECT) || ($Message == FM_DISCONNECT)) {
            $this->UpdateSummary();
        }
    }

    /**
     * RequestAction
     *
     * @param  string $Ident
     * @param  mixed $Value
     * @return void
     */
    public function RequestAction(string $Ident, mixed $Value): void
    {
        if ($this->IORequestAction($Ident, $Value)) {
            return;
        }
        switch ($Ident) {
            case 'SearchNodes':
                $this->SearchNodes();
                break;
            case 'SyncTime':
                $this->CheckNetworkTime();
                break;
            case 'UpdateForms':
                $this->UpdateForms();
                break;
            case 'DisableNetworkJoining':
                if ($this->DisableNetworkJoiningTime > time()) {
                    $Time = gmdate('i:s', $this->DisableNetworkJoiningTime - time());
                    $this->UpdateFormField('DisableNetworkJoining', 'caption', $this->Translate('Remaining time for searching: ') . $Time);
                } else {
                    $this->UpdateFormField('DisableNetworkJoining', 'caption', $this->Translate('Searching finished'));
                    $this->DisableNetworkJoiningTime = 0;
                    $this->EnableNetworkJoining(false);
                }
                break;
            case 'JoiningActive':
                $this->EnableNetworkJoining((bool) $Value);
                break;
            default:
                echo $this->Translate('Invalid Ident') . PHP_EOL;
                break;
        }
    }

    /**
     * GetConfigurationForm
     *
     * @return string
     */
    public function GetConfigurationForm(): string
    {
        $Form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
        if ($this->GetStatus() == IS_CREATING) {
            return json_encode($Form);
        }
        if ($this->ParentID > 0) {
            $this->SetFormProperty($Form, 'OpenIO', 'objectID', $this->ParentID);
            $this->SetFormProperty($Form, 'OpenIO', 'enabled', true);
        }

        if ($this->NetworkState < \Plugwise\NetworkState::Online) {
            $this->SetFormProperty($Form, 'AddNodePopup', 'enabled', false);
            $this->SetFormProperty($Form, 'RemoveNodePopup', 'enabled', false);
        }

        $this->SetFormProperty($Form, 'Nodes', 'values', $this->GetNodeValues());
        return json_encode($Form);
    }

    /**
     * GetConfigurationForParent
     *
     * @return string
     */
    public function GetConfigurationForParent(): string
    {
        $ParentID = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if (($ParentID == 0) || (IPS_GetInstance($ParentID)['ModuleInfo']['ModuleID'] != \Plugwise\GUID::SerialPort)) {
            // Client Socket: Die Schnittstelle stellt der Nutzer am Wandler (z.B. ser2net) ein.
            return '{}';
        }
        $Config['StopBits'] = '1';
        $Config['BaudRate'] = '115200';
        $Config['Parity'] = 'None';
        $Config['DataBits'] = '8';
        return json_encode($Config);
    }

    /**
     * EnableNetworkJoining
     *
     * @param  bool $Value
     * @return bool
     */
    public function EnableNetworkJoining(bool $Value): bool
    {
        if ($this->NetworkState < \Plugwise\NetworkState::Online) {
            echo $this->Translate('Network not ready.') . PHP_EOL;
            return false;
        }
        if ($this->NetworkState == \Plugwise\NetworkState::Online) {
            $this->NewNodes = [];
        }
        $PlugwiseData = new \Plugwise\Frame(\Plugwise\Command::EnableJoiningRequest, ($Value ? \Plugwise\SwitchState::On : \Plugwise\SwitchState::Off));
        $Result = $this->Send($PlugwiseData);
        if ($Result === false) {
            $this->UpdateFormField('DisableNetworkJoining', 'caption', $this->Translate('Error on start searching'));
            echo $this->Translate('Error on start searching') . PHP_EOL;
            return false;
        }
        $Ok = (substr($Result->Data, 0, 4) == ($Value ? \Plugwise\AckMsg::JOININGENABLE : \Plugwise\AckMsg::JOININGDISABLE));
        if ($Ok) {
            if ($this->NetworkState >= \Plugwise\NetworkState::Online) {
                $this->NetworkState = ($Value ? \Plugwise\NetworkState::OnlineJoining : \Plugwise\NetworkState::Online);
            }
            $this->DisableNetworkJoiningTime = $Value ? time() + 240 : 0;
            $this->UpdateFormField('DisableNetworkJoining', 'caption', $this->Translate('Remaining time for searching: ') . '04:00');
            $this->SetValueBoolean('JoiningActive', $Value);
            $this->SetTimerInterval(\Plugwise\Network\Timer::DisableNetworkJoining, $Value ? 1000 : 0);
        } else {
            $this->UpdateFormField('DisableNetworkJoining', 'caption', $this->Translate('Error on start searching'));
            echo $this->Translate('Error on start searching') . PHP_EOL;
        }
        return $Ok;
    }

    /**
     * UIRequestJoiningOfNode
     *
     * Für das Konfigurationsformular. Gibt die Meldung zurück, das Formular gibt sie per echo aus.
     *
     * @param  string $NodeMAC
     * @return string
     */
    public function UIRequestJoiningOfNode(string $NodeMAC): string
    {
        $result = $this->RequestJoiningOfNode($NodeMAC);
        if ($result === true) {
            $NewNodes = $this->NewNodes;
            $Items = [];
            foreach ($NewNodes as $NewNode) {
                $Items[] = ['NodeMAC' => $NewNode];
            }
            $this->UpdateFormField('NewNodes', 'values', json_encode($Items));
            return $this->Translate('MESSAGE:OK. Node accepted join request.');
        }
        return $this->Translate('Join of node failed.');
    }

    /**
     * RequestJoiningOfNode
     *
     * @param  string $NodeMAC
     * @return bool
     */
    public function RequestJoiningOfNode(string $NodeMAC): bool
    {
        $NodeMAC = strtoupper(trim($NodeMAC));
        if (!\Plugwise\Frame::IsValidMAC($NodeMAC)) {
            echo $this->Translate('Invalid node MAC.') . PHP_EOL;
            return false;
        }
        $Nodes = $this->Nodes;
        $Index = array_search($NodeMAC, $Nodes);
        if ($Index !== false) {
            $NewNodes = $this->NewNodes;
            $Index = array_search($NodeMAC, $NewNodes);
            if ($Index !== false) {
                unset($NewNodes[$Index]);
                $this->NewNodes = $NewNodes;
            }
        }
        if ($this->NetworkState < \Plugwise\NetworkState::Online) {
            echo $this->Translate('Network not ready.') . PHP_EOL;
            return false;
        }
        if ($this->NetworkState == \Plugwise\NetworkState::Online) {
            $this->EnableNetworkJoining(true);
        }
        $PlugwiseData = new \Plugwise\Frame(\Plugwise\Command::JoinNodeRequest, '', \Plugwise\SwitchState::On . $NodeMAC);
        $Result = $this->Send($PlugwiseData);
        $this->NetworkState = \Plugwise\NetworkState::Online;
        if ($Result !== true) {
            return false;
        }
        $NewNodes = $this->NewNodes;
        $Index = array_search($NodeMAC, $NewNodes);
        if ($Index === false) { //Direktes anlernen, prüfen ob erreichbar
            $PlugwiseData = new \Plugwise\Frame(\Plugwise\Command::Ping, $NodeMAC);
            $Result = $this->Send($PlugwiseData);
            if ($Result === false) {
                return false;
            }
            if (($Result->Command == \Plugwise\Command::AckMsgResponse) && (substr($Result->Data, 0, 4) != \Plugwise\AckMsg::ACK)) {
                return false;
            }
        } else {
            // Node mit Werkseinstellungen antworten mit Frame 65533
            $this->SendQueuePush(65533);
            $Result = $this->WaitForResponse(65533, 30000);
            $this->SendDebug('Response (65533)', $Result, 0);
            if ($Result === false) {
                return false;
            }
            $NewNodes = $this->NewNodes;
            $Index = array_search($NodeMAC, $NewNodes);
            if ($Index !== false) {
                unset($NewNodes[$Index]);
                $this->NewNodes = $NewNodes;
            }
        }
        $Nodes = $this->Nodes;
        $Index = array_search($NodeMAC, $Nodes);
        if ($Index === false) {
            $Nodes[] = $NodeMAC;
        }
        $this->Nodes = $Nodes;
        $this->NodesChanged();
        return true;
    }

    /**
     * UIRequestExcludeOfNode
     *
     * Für das Konfigurationsformular. Gibt die Meldung zurück, das Formular gibt sie per echo aus.
     *
     * @param  string $NodeMAC
     * @return string
     */
    public function UIRequestExcludeOfNode(string $NodeMAC): string
    {
        $result = $this->RequestExcludeOfNode($NodeMAC);
        if ($result === true) {
            return $this->Translate('MESSAGE:OK. Node accepted exclude request.');
        }
        return $this->Translate('Exclude of node failed.');
    }

    /**
     * RequestExcludeOfNode
     *
     * @param  string $NodeMAC
     * @return bool
     */
    public function RequestExcludeOfNode(string $NodeMAC): bool
    {
        $NodeMAC = strtoupper(trim($NodeMAC));
        if (!\Plugwise\Frame::IsValidMAC($NodeMAC)) {
            echo $this->Translate('Invalid node MAC.') . PHP_EOL;
            return false;
        }
        if ($this->NetworkState < \Plugwise\NetworkState::Online) {
            echo $this->Translate('Network not ready.') . PHP_EOL;
            return false;
        }
        $PlugwiseData = new \Plugwise\Frame(\Plugwise\Command::RemoveNodeRequest, $this->CirclePlusMAC, $NodeMAC);
        $Result = $this->Send($PlugwiseData);
        $this->NetworkState = \Plugwise\NetworkState::Online;
        if ($Result === false) {
            return false;
        }
        if (substr($Result->Data, -2) == \Plugwise\SwitchState::On) {
            // Der Circle+ kennt den Node nicht mehr, auch wenn der Node den folgenden Reset nicht mehr beantwortet.
            $this->RemoveNode($NodeMAC);
            return $this->ResetNode($NodeMAC);
        }
        return false;
    }

    /**
     * ResetNode
     *
     * @param  string $NodeMAC
     * @return bool
     */
    public function ResetNode(string $NodeMAC): bool
    {
        $NodeMAC = strtoupper(trim($NodeMAC));
        if (!\Plugwise\Frame::IsValidMAC($NodeMAC)) {
            echo $this->Translate('Invalid node MAC.') . PHP_EOL;
            return false;
        }
        if ($this->NetworkState < \Plugwise\NetworkState::Online) {
            echo $this->Translate('Network not ready.') . PHP_EOL;
            return false;
        }
        $PlugwiseData = new \Plugwise\Frame(\Plugwise\Command::ResetRequest, $NodeMAC, \Plugwise\Command::QueryCirclePlusRequest);
        $Result = $this->Send($PlugwiseData);
        $this->SendDebug('Response', $Result, 0);
        if ($Result === false) {
            return false;
        }
        if (substr($Result->Data, 0, 4) == \Plugwise\AckMsg::DISCONNECTED) {
            $this->RemoveNode($NodeMAC);
            return true;
        }
        return false;
    }

    /**
     * ConnectCirclePlus
     *
     * @param  string $CirclePlusPlaceholder
     * @return array|bool
     */
    public function ConnectCirclePlus(string $CirclePlusPlaceholder): array|bool
    {
        $CirclePlusPlaceholder = strtoupper(trim($CirclePlusPlaceholder));
        if (!\Plugwise\Frame::IsValidMAC($CirclePlusPlaceholder)) {
            echo $this->Translate('Invalid node MAC.') . PHP_EOL;
            return false;
        }
        $PlugwiseData = new \Plugwise\Frame(\Plugwise\Command::ConnectCirclePlusRequest, '00000000000000000000', $CirclePlusPlaceholder);

        $Result = $this->Send($PlugwiseData);
        if ($Result === false) {
            return false;
        }
        $Values['exists'] = (substr($Result->Data, 0, 2) == '01');
        $Values['allowed'] = (substr($Result->Data, 2, 2) == '01');
        return $Values;
    }

    /**
     * ForwardData
     *
     * @param string $JSONString Ein Frame-Objekt welches als JSONString kodiert ist.
     * @return string
     */
    public function ForwardData(string $JSONString): string
    {
        $this->SendDebug('Forward from Child', $JSONString, 0);
        $Data = json_decode($JSONString);
        if (!is_object($Data) || !isset($Data->DataID)) {
            $this->SendDebug('Forward from Child', 'Invalid data', 0);
            return serialize(false);
        }
        $Function = isset($Data->Function) ? hex2bin((string) $Data->Function) : false;
        if ($Data->DataID == \Plugwise\DataFlow::DeviceToNetwork) {
            if ($Function === \Plugwise\NetworkFunction::RegisterDevice) {
                $this->RegisterDevice((int) $Data->InstanceID, (string) hex2bin((string) $Data->NodeMAC));
                return serialize(true);
            }
            $PlugwiseData = new \Plugwise\Frame($Data, $this->CirclePlusMAC);
            $ret = $this->Send($PlugwiseData);
            //if ($ret !== false) {
            return serialize($ret);
            //}
            //return serialize(false);
        } elseif ($Data->DataID == \Plugwise\DataFlow::ConfiguratorToNetwork) {
            if ($this->NetworkState < \Plugwise\NetworkState::Online) {
                return serialize(false);
            }
            switch ($Function) {
                case \Plugwise\NetworkFunction::GetCirclePlusMAC:
                    return serialize($this->CirclePlusMAC);
                case \Plugwise\NetworkFunction::GetStickMAC:
                    return serialize($this->StickMAC);
                case \Plugwise\NetworkFunction::ListNodes:
                    return serialize($this->Nodes);
            }
        }
        return serialize(false);
    }

    /**
     * ReceiveData
     *
     * Empfängt Daten vom Parent.
     *
     * @param string $JSONString Das empfangene JSON-kodierte Objekt vom Parent.
     * @return string
     */
    public function ReceiveData(string $JSONString): string
    {
        if ($this->IsReplicationStandby()) {
            return '';
        }
        $data = json_decode($JSONString);
        $Received = (is_object($data) && isset($data->Buffer)) ? hex2bin((string) $data->Buffer) : false;
        if ($Received === false) {
            $this->SendDebug('Receive Error', 'Invalid data', 0);
            return '';
        }
        if (!$this->lock('BufferIN')) {
            $this->SendDebug('Receive Error', 'BufferIN is locked', 0);
            echo $this->Translate('BufferIN is locked') . PHP_EOL;
            return '';
        }
        try {
            // Datenstrom zusammenfügen
            $Data = $this->BufferIN . $Received;
            // Stream in einzelne Pakete schneiden
            $Lines = explode(chr(0x0D) . chr(0x0A), $Data);
            $tail = array_pop($Lines);
            $this->BufferIN = $tail;
        } finally {
            $this->unlock('BufferIN');
        }
        foreach ($Lines as $Line) {
            // Ein Fehler (z.B. gesperrte ReplyData) darf die restlichen Frames im Puffer nicht verwerfen.
            try {
                $this->ProcessLine($Line);
            } catch (Exception $ex) {
                $this->SendDebug('Receive Error', $ex->getMessage(), 0);
                echo $ex->getMessage() . PHP_EOL;
            }
        }
        return '';
    }

    /**
     * KernelReady
     *
     * Wird ausgeführt wenn der Kernel hochgefahren wurde.
     */
    protected function KernelReady(): void
    {
        $this->RegisterParent();
        if ($this->IsReplicationStandby()) {
            $this->EnterStandby();
            return;
        }
        $this->UpdateSummary();
        if ($this->HasActiveParent()) {
            // Entkoppelt, weil Symcon diese Meldung synchron verarbeitet. Ist der IO noch nicht aktiv, folgt später IM_CHANGESTATUS.
            IPS_RunScriptText('IPS_RequestAction(' . $this->InstanceID . ',"IOChangeState",' . IS_ACTIVE . ');');
        }
    }

    /**
     * RegisterParent
     *
     * Beobachtet zusätzlich zum Status auch die Einstellungen des IO, weil die Zusammenfassung seine Schnittstelle zeigen kann.
     *
     * @return int ID des Parent.
     */
    protected function RegisterParent(): int
    {
        $OldParentID = $this->ParentID;
        $ParentID = $this->IORegisterParent();
        if ($ParentID != $OldParentID) {
            if ($OldParentID > 0) {
                $this->UnregisterMessage($OldParentID, IM_CHANGESETTINGS);
            }
            if ($ParentID > 0) {
                $this->RegisterMessage($ParentID, IM_CHANGESETTINGS);
            }
        }
        return $ParentID;
    }

    /**
     * IOChangeState
     *
     * Wird ausgeführt wenn sich der Status vom Parent ändert.
     *
     * @param  int $State
     * @return void
     */
    protected function IOChangeState(int $State): void
    {
        $this->SendDebug('IOChangeState', $State, 0);
        // Im Fehlerstatus erhält die Instanz beim Zurückstufen zum Slave kein ApplyChanges, der Statuswechsel des IO kommt immer an.
        if ($this->IsReplicationStandby()) {
            $this->EnterStandby();
            return;
        }
        // Mehrere Statuswechsel laufen in eigenen Threads und können sich überholen, daher zählt der aktuelle Zustand.
        if ($this->HasActiveParent()) {
            $this->StartNetwork();
            return;
        }
        $this->ConnectionLost();
        $this->SetTimerInterval(Plugwise\Network\Timer::SyncTime, 0);
        $this->SetValueBoolean('ScanNetwork', false);
        $this->SetValueBoolean('JoiningActive', false);
        $this->SetValueString('NetworkID', $this->Translate('no network'));
        $this->SetStatus(IS_INACTIVE);
    }

    /**
     * Decode
     *
     * Dekodiert die empfangenen Pakete und Antworten auf.
     *
     * @param \Plugwise\Frame $PlugwiseData Der zu dekodierende Datensatz als Objekt.
     * @return void
     */
    protected function Decode(\Plugwise\Frame $PlugwiseData): void
    {
        $this->SendDebug('Splitter Decode', $PlugwiseData, 0);
        switch ($PlugwiseData->Command) {
            case \Plugwise\Command::AdvertiseNodeResponse:
                $this->SetValueBoolean('JoiningActive', true);
                $NewNodes = $this->NewNodes;
                if (!in_array($PlugwiseData->NodeMAC, $NewNodes)) {
                    $NewNodes[] = $PlugwiseData->NodeMAC;
                    $this->NewNodes = $NewNodes;
                    $Items = [];
                    foreach ($NewNodes as $NewNode) {
                        $Items[] = ['NodeMAC' => $NewNode];
                    }
                    $this->UpdateFormField('NewNodes', 'values', json_encode($Items));
                }
                break;
            case \Plugwise\Command::AckAssociationResponse:
                $Nodes = $this->Nodes;
                $Index = array_search($PlugwiseData->NodeMAC, $Nodes);
                if ($Index === false) {
                    $Nodes[] = $PlugwiseData->NodeMAC;
                    $this->Nodes = $Nodes;
                    $this->NodesChanged();
                }
                $NewNodes = $this->NewNodes;
                $Index = array_search($PlugwiseData->NodeMAC, $NewNodes);
                if ($Index !== false) {
                    unset($NewNodes[$Index]);
                    $this->NewNodes = $NewNodes;
                }
                // Entkoppelt, weil der Stick hier aus dem Datenempfang heraus nicht antworten könnte (Zeitüberschreitung).
                IPS_RunScriptText('IPS_RequestAction(' . $this->InstanceID . ',"JoiningActive",false);');
                break;
            default:
                $this->SendDataToChildren($PlugwiseData->ToJSONStringForDevices());
        }
    }

    /**
     * SetStatus
     *
     * @param  int $State
     * @return bool
     */
    protected function SetStatus(int $State): bool
    {
        $OldState = $this->GetStatus();
        if ($OldState == IS_ACTIVE && $State != IS_ACTIVE) {
            $this->ReloadForm();
        }
        if ($OldState != IS_ACTIVE && $State == IS_ACTIVE) {
            $this->ReloadForm();
        }
        return parent::SetStatus($State);
    }

    /**
     * SetValue
     *
     * Im StandBy einer Replikation kommen die Werte vom Master. Das gilt auch für Abläufe, die beim Zurückstufen noch aktiv sind.
     *
     * @param  string $Ident
     * @param  mixed $Value
     * @return bool
     */
    protected function SetValue(string $Ident, mixed $Value): bool
    {
        if ($this->IsReplicationStandby()) {
            return false;
        }
        return parent::SetValue($Ident, $Value);
    }

    /**
     * EnterStandby
     *
     * Hält das Netzwerk an, solange dieses System Slave einer Replikation ist.
     *
     * @return void
     */
    private function EnterStandby(): void
    {
        $this->SendDebug('Replication', 'standby, network is stopped', 0);
        $this->ConnectionLost();
        $this->DisableNetworkJoiningTime = 0;
        $this->SetTimerInterval(\Plugwise\Network\Timer::DisableNetworkJoining, 0);
        $this->SetTimerInterval(\Plugwise\Network\Timer::SyncTime, 0);
        $this->SetStatus(\Plugwise\Replication::StatusStandby);
    }

    /**
     * ProcessLine
     *
     * Dekodiert eine empfangene Zeile (ein Frame) vom Stick und verteilt sie.
     *
     * @param string $Line Rohdaten eines Frames ohne abschließendes CRLF.
     * @return void
     * @throws Exception Wenn die ReplyData gesperrt sind.
     */
    private function ProcessLine(string $Line): void
    {
        $Start = strpos($Line, "\x05\x05\x03\x03");
        if ($Start === false) {
            $this->SendDebug('Receive Frame invalid', $Line, 0);
            return;
        }
        $this->SendDebug('Receive Frame', $Line, 0);

        $Line = substr($Line, $Start + 4);
        $this->SendDebug('ReceiveRaw', $Line, 0);
        $PlugwiseData = new \Plugwise\Frame();
        $PlugwiseData->DecodeFrame($Line);
        if ($PlugwiseData->Command === \Plugwise\Command::AckMsgResponse) {
            $this->SendDebug('ReceiveAck (' . $PlugwiseData->FrameID . ')', $PlugwiseData, 0);
            if ($PlugwiseData->Checksum !== true) {
                $this->SendDebug('ReceiveCRC (' . $PlugwiseData->FrameID . ')', 'Receive CRC ERROR', 0);
                $this->FrameID = -1;
                return;
            }
            $AckData = substr($PlugwiseData->Data, 0, 4);
            $this->SendDebug('ReceiveAck:PayloadText (' . $PlugwiseData->FrameID . ')', \Plugwise\AckMsg::ToString($AckData), 0);
            switch ($AckData) {
                case \Plugwise\AckMsg::ACK:
                    $this->SendQueuePush($PlugwiseData->FrameID);
                    $this->FrameID = $PlugwiseData->FrameID;
                    break;
                case \Plugwise\AckMsg::NACK:
                    $this->FrameID = -2;
                    break;
                default:
                    $this->SendQueueUpdate($PlugwiseData);
            }
            return;
        }
        if (!$this->SendQueueUpdate($PlugwiseData)) {
            $this->SendDebug('EVENT (' . $PlugwiseData->FrameID . ')', $PlugwiseData, 0);
            $this->Decode($PlugwiseData);
        }
    }

    /**
     * GetNodeValues
     *
     * Die Nodes des Netzwerkes für die Liste im Formular. Die Zuordnung zu den Instanzen stammt aus deren Anmeldung,
     * damit das Network keine Geräte-Instanzen lesen muss, die gerade auf eine Antwort von ihm warten.
     *
     * @return array
     */
    private function GetNodeValues(): array
    {
        $Devices = $this->Devices;
        $Values = [];
        foreach ($this->Nodes as $NodeMAC) {
            $InstanceID = array_search($NodeMAC, $Devices, true);
            $Values[] = [
                'NodeMAC' => $NodeMAC,
                'name'    => (($InstanceID === false) || !IPS_InstanceExists($InstanceID)) ? $this->Translate('Not configured in Symcon') : IPS_GetName($InstanceID)
            ];
        }
        return $Values;
    }

    /**
     * RegisterDevice
     *
     * Merkt sich die MAC einer Geräte-Instanz.
     *
     * @param  int $InstanceID
     * @param  string $NodeMAC
     * @return void
     */
    private function RegisterDevice(int $InstanceID, string $NodeMAC): void
    {
        if (!$this->lock('Devices')) {
            $this->SendDebug('RegisterDevice', 'Devices is locked', 0);
            return;
        }
        try {
            $Devices = $this->Devices;
            if (($Devices[$InstanceID] ?? null) === $NodeMAC) {
                return;
            }
            $Devices[$InstanceID] = $NodeMAC;
            $this->Devices = $Devices;
        } finally {
            $this->unlock('Devices');
        }
        $this->NodesChanged();
    }

    /**
     * RemoveMissingDevices
     *
     * Entfernt gelöschte oder getrennte Geräte-Instanzen aus der Zuordnung.
     *
     * @return void
     */
    private function RemoveMissingDevices(): void
    {
        if ($this->lock('Devices')) {
            try {
                $this->Devices = array_filter(
                    $this->Devices,
                    fn (int $InstanceID) => IPS_InstanceExists($InstanceID) && (IPS_GetInstance($InstanceID)['ConnectionID'] == $this->InstanceID),
                    ARRAY_FILTER_USE_KEY
                );
            } finally {
                $this->unlock('Devices');
            }
        }
        $this->NodesChanged();
    }

    /**
     * RemoveNode
     *
     * Entfernt einen Node aus der Liste der Nodes des Netzwerkes.
     *
     * @param  string $NodeMAC
     * @return void
     */
    private function RemoveNode(string $NodeMAC): void
    {
        $Nodes = $this->Nodes;
        $Index = array_search($NodeMAC, $Nodes);
        if ($Index !== false) {
            unset($Nodes[$Index]);
            $this->Nodes = $Nodes;
            $this->NodesChanged();
        }
    }

    /**
     * NodesChanged
     *
     * Aktualisiert die Formulare zeitversetzt in einem eigenen Thread. So werden mehrere Änderungen zusammengefasst,
     * und der Configurator wird nicht aufgerufen, während eine Geräte-Instanz noch auf das Network wartet.
     *
     * @return void
     */
    private function NodesChanged(): void
    {
        $this->SetTimerInterval(\Plugwise\Network\Timer::UpdateForms, self::UpdateFormsDelay);
    }

    /**
     * UpdateForms
     *
     * Aktualisiert die Liste im eigenen Formular und informiert den Configurator.
     *
     * @return void
     */
    private function UpdateForms(): void
    {
        $this->SetTimerInterval(\Plugwise\Network\Timer::UpdateForms, 0);
        $this->UpdateFormField('Nodes', 'values', json_encode($this->GetNodeValues()));
        $this->SendDataToChildren(json_encode(['DataID' => \Plugwise\DataFlow::NetworkToConfigurator]));
    }

    /**
     * UpdateSummary
     *
     * Zeigt die MAC des Sticks. Solange sie nicht bekannt ist, die Schnittstelle des IO.
     *
     * @return void
     */
    private function UpdateSummary(): void
    {
        $Summary = $this->StickMAC;
        if (($Summary == '') && ($this->ParentID > 0)) {
            // Lesezugriff auf den IO nur für die Anzeige. Während eines Modul-Reloads ist er eventuell kurz nicht lesbar.
            switch (IPS_GetInstance($this->ParentID)['ModuleInfo']['ModuleID']) {
                case \Plugwise\GUID::SerialPort:
                    $Summary = (string) @IPS_GetProperty($this->ParentID, 'Port');
                    break;
                case \Plugwise\GUID::ClientSocket:
                    $Host = (string) @IPS_GetProperty($this->ParentID, 'Host');
                    $Summary = ($Host == '') ? '' : $Host . ':' . @IPS_GetProperty($this->ParentID, 'Port');
                    break;
            }
        }
        $this->SetSummary($Summary);
    }

    /**
     * ConnectionLost
     *
     * Verwirft den Zustand des Netzwerkes, wenn der IO nicht mehr verbunden ist. Der nächste Statuswechsel startet es neu.
     *
     * @return void
     */
    private function ConnectionLost(): void
    {
        $this->SetTimerInterval(Plugwise\Network\Timer::SearchNodes, 0);
        $this->NetworkState = \Plugwise\NetworkState::StickNotFound;
        $this->Nodes = [];
        $this->SearchIndex = 0;
    }

    /**
     * SearchNodes
     *
     * @return bool
     */
    private function SearchNodes(): bool
    {
        $this->SetTimerInterval(Plugwise\Network\Timer::SearchNodes, 0);
        if ($this->IsReplicationStandby()) {
            return false;
        }
        if ($this->NetworkState >= \Plugwise\NetworkState::Online) {
            $this->Nodes = [];
            $this->SearchIndex = 0;
            $this->SearchErrors = 0;
            $this->NetworkState = \Plugwise\NetworkState::SearchingNodes;
            $this->SetValueBoolean('ScanNetwork', true);
        }
        if ($this->NetworkState != \Plugwise\NetworkState::SearchingNodes) {
            echo $this->Translate('Search for nodes not possible:') . ' ' . $this->Translate(\Plugwise\NetworkState::ToString($this->NetworkState)) . PHP_EOL;
            return false;
        }

        $TargetIndex = $this->SearchIndex + 5;
        if ($TargetIndex > 64) {
            $TargetIndex = 64;
        }
        $Nodes = $this->Nodes;
        $Failed = false;
        for ($index = $this->SearchIndex; $index < $TargetIndex; $index++) {
            $PlugwiseData = new \Plugwise\Frame(\Plugwise\Command::AssociatedNodesRequest, $this->CirclePlusMAC, sprintf('%02X', $index));

            $Result = $this->Send($PlugwiseData);
            // Antwortet der Circle+ nicht, quittiert der Stick nur mit einem Ack (z.B. OUT OF RANGE) statt mit AssociatedNodesResponse.
            if (($Result == false) || ($Result->Command !== \Plugwise\Command::AssociatedNodesResponse)) {
                $Failed = true;
                break;
            }
            $this->SearchErrors = 0;
            $NodeMac = substr($Result->Data, 0, -2);
            if ($NodeMac != 'FFFFFFFFFFFFFFFF') {
                $Nodes[] = $NodeMac;
            }
        }
        $this->Nodes = $Nodes;
        if ($Failed) {
            $this->SearchErrors = $this->SearchErrors + 1;
            if ($this->SearchErrors >= self::MaxSearchErrors) {
                // Circle+ antwortet nicht: Suche beenden, statt endlos neu zu starten.
                $this->SearchIndex = 0;
                $this->SearchErrors = 0;
                $this->NetworkState = \Plugwise\NetworkState::CirclePlusOffline;
                $this->SetValueBoolean('ScanNetwork', false);
                $this->LogMessage($this->Translate('Search for nodes aborted, Circle+ does not respond'), KL_WARNING);
                $this->SetStatus(IS_EBASE + 2 + $this->NetworkState);
                return false;
            }
            $this->SearchIndex = $index;
            $this->SetTimerInterval(Plugwise\Network\Timer::SearchNodes, 1000);
            return false;
        }
        if ($index < 63) {
            $this->SearchIndex = $index;
            $this->SetTimerInterval(Plugwise\Network\Timer::SearchNodes, 100);
        } else {
            $this->SearchIndex = 0;
            $this->NetworkState = \Plugwise\NetworkState::Online;
            $this->LogMessage($this->Translate('Finished scanning of the Plugwise network'), KL_NOTIFY);
            $this->SetValueBoolean('ScanNetwork', false);
            if ($this->GetStatus() != IS_ACTIVE) {
                $this->SetStatus(IS_ACTIVE);
            }
            $this->NodesChanged();
        }
        return true;
    }

    /**
     * Send
     *
     * Versendet ein Plugwise-Objekt und empfängt die Antwort.
     *
     * @param \Plugwise\Frame $PlugwiseFrame Das Objekt welches versendet werden soll.
     * @return bool|\Plugwise\Frame Enthält die Antwort auf das Versendete Objekt oder NULL im Fehlerfall.
     */
    private function Send(\Plugwise\Frame $PlugwiseFrame): bool|\Plugwise\Frame
    {
        try {
            $LastFrameId = 'no frame';
            if ($this->IsReplicationStandby()) {
                throw new Exception($this->Translate(\Plugwise\Replication::StandbyMessage), E_USER_NOTICE);
            }
            if (!$this->HasActiveParent()) {
                throw new Exception($this->Translate('Instance has no active parent.'), E_USER_NOTICE);
            }
            if (!$this->lock('WaitForStick')) {
                throw new Exception($this->Translate('Send to Stick is locked.'), E_USER_NOTICE);
            }
            try {
                $LastFrameId = $this->LastFrameID + 1;
                $DataLine = $PlugwiseFrame->EncodeFrame();
                $JsonString = $this->ToJSONStringForStick($DataLine);
                $this->SendDebug('Send (' . $LastFrameId . ')', $PlugwiseFrame, 0);
                $this->SendDebug('Send (' . $LastFrameId . ') Frame', $DataLine, 0);
                $this->FrameID = 0;
                $this->SendDataToParent($JsonString);
                $Result = $this->WaitForStick();
                $this->LastFrameID = $Result;
                $this->FrameID = 0;
            } finally {
                $this->unlock('WaitForStick');
            }
            if ($Result === -10) { // Timeout
                throw new Exception($this->Translate('Stick did not response.'), E_USER_NOTICE);
            } elseif ($Result === -4) { // unknown
                throw new Exception($this->Translate('Stick response unknown error.'), E_USER_NOTICE);
            } elseif ($Result === -3) { // OutOfRange
                throw new Exception($this->Translate('Stick response OutOfRange.'), E_USER_NOTICE);
            } elseif ($Result === -2) { // NACK
                throw new Exception($this->Translate('Stick send NACK.'), E_USER_NOTICE);
            } elseif ($Result === -1) { // CRC Error
                throw new Exception($this->Translate('Wrong CRC received.'), E_USER_NOTICE);
            }
            // JoinNodeRequest liefert nur ACK und keine Antwort
            if ($PlugwiseFrame->Command == \Plugwise\Command::JoinNodeRequest) {
                $this->SendQueueRemove($Result);
                return true;
            }
            $ReplyPlugwiseFrame = $this->WaitForResponse($Result);
            if ($ReplyPlugwiseFrame === false) {
                throw new Exception($this->Translate('No answer from network.'), E_USER_NOTICE);
            }
            $this->SendDebug('Response (' . $ReplyPlugwiseFrame->FrameID . ')', $ReplyPlugwiseFrame, 0);
            if ($ReplyPlugwiseFrame->Checksum !== true) {
                throw new Exception($this->Translate('Wrong CRC received.'), E_USER_NOTICE);
            }
            return $ReplyPlugwiseFrame;
        } catch (Exception $ex) {
            $this->SendDebug('Response Error', $ex->getMessage() . ' (' . $LastFrameId . ')', 0);
            echo $ex->getMessage() . PHP_EOL;
        }
        return false;
    }

    /**
     * StartNetwork
     *
     * Startet das Netzwerk, wenn es nicht schon läuft. Nach dem Start von Symcon und beim Übernehmen der Einstellungen
     * treffen mehrere Auslöser fast gleichzeitig ein, es darf aber nur ein Start laufen.
     *
     * @return void
     */
    private function StartNetwork(): void
    {
        if (!$this->lock('StartNetwork')) {
            $this->SendDebug('StartNetwork', 'already in progress', 0);
            $this->RestartNetwork = true;
            return;
        }
        try {
            do {
                $this->RestartNetwork = false;
                if ($this->NetworkState >= \Plugwise\NetworkState::SearchingNodes) {
                    $this->SendDebug('StartNetwork', 'already running', 0);
                    break;
                }
                $this->InitNetwork();
            } while ($this->RestartNetwork && $this->HasActiveParent());
        } finally {
            $this->unlock('StartNetwork');
        }
    }

    /**
     * InitNetwork
     *
     * Initialisiert Stick und Circle+ und beginnt die Suche nach den Nodes.
     *
     * @return void
     */
    private function InitNetwork(): void
    {
        $this->LogMessage($this->Translate('Starting Plugwise network'), KL_NOTIFY);
        $this->SetTimerInterval(Plugwise\Network\Timer::SyncTime, 0);
        $this->SetTimerInterval(Plugwise\Network\Timer::SearchNodes, 0);
        $this->Nodes = [];
        $this->NewNodes = [];
        $this->SearchIndex = 0;
        $this->SearchErrors = 0;
        $this->NetworkState = \Plugwise\NetworkState::StickNotFound;
        $this->SetValueBoolean('ScanNetwork', false);
        $this->SetValueBoolean('JoiningActive', false);
        if (!$this->InitStick() || !$this->VerifyCirclePlus()) {
            if ($this->IsReplicationStandby()) {
                // Während des Starts zum Slave zurückgestuft
                $this->EnterStandby();
                return;
            }
            $this->SetStatus(IS_EBASE + 2 + $this->NetworkState);
            $this->SendDebug('NewNetworkState', \Plugwise\NetworkState::ToString($this->NetworkState), 0);
            return;
        }
        $this->NetworkState = \Plugwise\NetworkState::Online;
        $this->SendDebug('NewNetworkState', \Plugwise\NetworkState::ToString($this->NetworkState), 0);
        $this->GetStickHardwareInfo();
        $this->SetNetworkTime();
        // Der Circle+ verliert seine Uhr, wenn er ohne Strom war. Daher regelmäßig prüfen.
        $this->SetTimerInterval(Plugwise\Network\Timer::SyncTime, self::SyncTimeInterval * 1000);
        $this->LogMessage($this->Translate('Plugwise network is up an running'), KL_NOTIFY);
        $this->SearchNodes();
    }

    /**
     * InitStick
     *
     * Initialisiert den Stick
     *
     * @return bool
     */
    private function InitStick(): bool
    {
        $PlugwiseData = new \Plugwise\Frame(\Plugwise\Command::StickStatusRequest);
        $Result = $this->Send($PlugwiseData);
        if ($Result === false) {
            $this->StickMAC = '';
            $this->UpdateSummary();
            $this->NetworkID = '';
            $this->SetValueString('NetworkID', $this->Translate('no network'));
            $this->NetworkState = \Plugwise\NetworkState::StickNotFound;
            $this->SendDebug('InitStick', \Plugwise\NetworkState::ToString($this->NetworkState), 0);
            $this->LogMessage($this->Translate('RF-Stick not found'), KL_ERROR);
            return false;
        }
        $this->StickMAC = $Result->NodeMAC;
        $this->UpdateSummary();
        if (substr($Result->Data, 2, 2) == '00') {
            $this->NetworkID = '';
            $this->SetValueString('NetworkID', $this->Translate('no network'));
            $this->NetworkState = \Plugwise\NetworkState::CirclePlusMissing;
            $this->SendDebug('InitStick', \Plugwise\NetworkState::ToString($this->NetworkState), 0);
            $this->LogMessage($this->Translate('Circle+ not found'), KL_ERROR);
            return false;
        }
        $CirclePlusMAC = '00' . substr($Result->Data, 6, 14);
        $this->CirclePlusMAC = $CirclePlusMAC;
        $this->LogMessage($this->Translate('Circle+ MAC:') . $CirclePlusMAC, KL_NOTIFY);
        $NetworkID = substr($Result->Data, 20, 4);
        $this->NetworkID = $NetworkID;
        $this->SetValueString('NetworkID', $NetworkID);
        $this->LogMessage($this->Translate('Network ID') . ':' . $NetworkID, KL_NOTIFY);
        return true;
    }

    /**
     * VerifyCirclePlus
     *
     * Prüft ob Circle+ online ist
     *
     * @return bool
     */
    private function VerifyCirclePlus(): bool
    {
        $PlugwiseData = new \Plugwise\Frame(\Plugwise\Command::GetConnectedCirclePlus, $this->CirclePlusMAC, '00');
        $Result = $this->Send($PlugwiseData);
        if ($Result === false) {
            return false;
        }
        if (substr($Result->Data, 0, 4) != \Plugwise\AckMsg::CONNECTED) {
            $this->SetValueString('NetworkID', $this->Translate('no network'));
            $this->NetworkState = \Plugwise\NetworkState::CirclePlusOffline;
            $this->SendDebug('InitStick', \Plugwise\NetworkState::ToString($this->NetworkState), 0);
            $this->LogMessage($this->Translate('Circle+ offline'), KL_WARNING);
            return false;
        }
        return true;
    }

    /**
     * GetStickHardwareInfo
     *
     * @return bool
     */
    private function GetStickHardwareInfo(): bool
    {
        $PlugwiseData = new \Plugwise\Frame(\Plugwise\Command::InfoRequest, $this->StickMAC);
        $Result = $this->Send($PlugwiseData);
        if ($Result == false) {
            return false;
        }
        $Hardware = sprintf('%s-%s-%s', substr($Result->Data, 20, 4), substr($Result->Data, 24, 4), substr($Result->Data, 28, 4));
        $Firmware = (int) hexdec(substr($Result->Data, 32, 8));
        $this->SetValueString('Hardware', $Hardware);
        $this->SetValueInteger('Firmware', $Firmware);
        return true;
    }

    /**
     * SetNetworkTime
     *
     * @return bool
     */
    private function SetNetworkTime(): bool
    {
        // Sekunde, Minute, Stunde, Wochentag, Tag, Monat, Jahr je als 2 Dezimalziffern.
        // Wochentag 0-6 (Montag = 0)
        $Now = time();
        $Data = gmdate('siH', $Now) . sprintf('%02d', (int) gmdate('N', $Now) - 1) . gmdate('dmy', $Now);
        $PlugwiseData = new \Plugwise\Frame(\Plugwise\Command::SetDateTimeRequest, $this->CirclePlusMAC, $Data);
        $Result = $this->Send($PlugwiseData);
        if ($Result === false) {
            $this->SetValueBoolean('TimeSync', false);
            return false;
        }
        if (substr($Result->Data, 0, 4) != \Plugwise\AckMsg::SUCCESSFUL) {
            $this->SetValueBoolean('TimeSync', false);
            echo $this->Translate('Error on set time in Circle+') . PHP_EOL;
            return false;
        }
        $PlugwiseData = new \Plugwise\Frame(\Plugwise\Command::DateTimeInfoRequest, $this->CirclePlusMAC);
        $Result = $this->Send($PlugwiseData);
        if ($Result === false) {
            $this->SetValueBoolean('TimeSync', false);
            return false;
        }
        // Die Uhr läuft weiter, daher mit Toleranz vergleichen (Sekundenübertrag, Laufzeit).
        $CirclePlusTime = \Plugwise\Frame::DateTimeData2Timestamp($Result->Data);
        if (($CirclePlusTime === null) || (abs($CirclePlusTime - time()) > 10)) {
            $this->SetValueBoolean('TimeSync', false);
            echo $this->Translate('Error on verify time in Circle+') . PHP_EOL;
            return false;
        }
        $this->SetValueBoolean('TimeSync', true);
        return true;
    }

    /**
     * CheckNetworkTime
     *
     * Liest die Uhr des Circle+ und setzt sie neu, wenn sie abweicht (z.B. nach einem Stromausfall des Circle+).
     * Die Variable 'TimeSync' zeigt dabei immer den aktuellen Zustand.
     *
     * @return bool true, wenn die Uhr stimmt oder wieder gesetzt werden konnte.
     */
    private function CheckNetworkTime(): bool
    {
        if ($this->NetworkState < \Plugwise\NetworkState::Online) {
            return false;
        }
        $PlugwiseData = new \Plugwise\Frame(\Plugwise\Command::DateTimeInfoRequest, $this->CirclePlusMAC);
        $Result = $this->Send($PlugwiseData);
        if ($Result === false) {
            $this->SetValueBoolean('TimeSync', false);
            return false;
        }
        $CirclePlusTime = \Plugwise\Frame::DateTimeData2Timestamp($Result->Data);
        if (($CirclePlusTime !== null) && !\Plugwise\Frame::NodeTimeNeedsSync($CirclePlusTime, time(), self::MaxTimeDeviation)) {
            $this->SetValueBoolean('TimeSync', true);
            return true;
        }
        $this->SendDebug('Circle+ time', 'Deviation, set time', 0);
        return $this->SetNetworkTime();
    }

    /**
     * WaitForStick
     *
     * @return int
     */
    private function WaitForStick(): int
    {
        for ($i = 0; $i < 1000; $i++) {
            if ($this->FrameID === 0) {
                usleep(5000);
            } else {
                $FrameID = $this->FrameID;
                $this->FrameID = 0;
                return $FrameID;
            }
        }
        return -10;
    }

    /**
     * WaitForResponse
     *
     * Wartet auf eine Antwort.
     *
     * @param  int $FrameID
     * @param  int|null $Milliseconds Maximale Wartezeit in Millisekunden (Standard 5000).
     * @return \Plugwise\Frame|bool Enthält ein Antwort eines \Plugwise\Frame-Objekt mit der Antwort, oder false bei einem Timeout.
     */
    private function WaitForResponse(int $FrameID, ?int $Milliseconds = null): bool|\Plugwise\Frame
    {
        if ($Milliseconds == null) {
            $Milliseconds = 5000;
        }
        $Slot = $Milliseconds / 5;
        for ($i = 0; $i < $Slot; $i++) {
            $Buffer = $this->ReplyData;
            if (!array_key_exists($FrameID, $Buffer)) {
                return false;
            }
            if (is_a($Buffer[$FrameID], 'Plugwise\Frame')) {
                $this->SendQueueRemove($FrameID);
                return $Buffer[$FrameID];
            }
            usleep(5000);
        }
        $this->SendQueueRemove($FrameID);
        return false;
    }

    /**
     * Fügt eine Anfrage in die SendQueue ein.
     *
     * @param int $FrameID
     * @return void
     */
    private function SendQueuePush(int $FrameID): void
    {
        if (!$this->lock('ReplyData')) {
            throw new Exception($this->Translate('ReplyData is locked'), E_USER_NOTICE);
        }
        $Buffer = $this->ReplyData;
        $Buffer[$FrameID] = null;
        $this->ReplyData = $Buffer;
        $this->unlock('ReplyData');
    }

    /**
     * Fügt eine Antwort in die SendQueue ein.
     *
     * @param \Plugwise\Frame $PlugwiseData Das empfangene Plugwise-Objektes.
     * @return bool
     */
    private function SendQueueUpdate(\Plugwise\Frame $PlugwiseData): bool
    {
        if (!$this->lock('ReplyData')) {
            throw new Exception($this->Translate('ReplyData is locked'), E_USER_NOTICE);
        }
        $Buffer = $this->ReplyData;
        if (array_key_exists($PlugwiseData->FrameID, $Buffer)) {
            $Buffer[$PlugwiseData->FrameID] = $PlugwiseData;
            $this->ReplyData = $Buffer;
            $this->unlock('ReplyData');
            return true;
        }
        $this->unlock('ReplyData');
        return false;
    }

    /**
     * Löscht einen Eintrag aus der SendQueue.
     *
     * @param int $FrameID Der Index des zu löschenden Eintrags.
     * @return void
     */
    private function SendQueueRemove(int $FrameID): void
    {
        if (!$this->lock('ReplyData')) {
            throw new Exception($this->Translate('ReplyData is locked'), E_USER_NOTICE);
        }

        $Buffer = $this->ReplyData;
        unset($Buffer[$FrameID]);
        $this->ReplyData = $Buffer;
        $this->unlock('ReplyData');
    }

    /**
     * ToJSONStringForStick
     *
     * Erzeugt einen, mit der GUID versehenen, JSON-kodierten String zum Versand an den RF-Stick.
     *
     * @param string $GUID Die Interface-GUID welche mit in den JSON-String integriert werden soll.
     * @return string JSON-kodierter String für IPS-Dateninterface.
     */
    private function ToJSONStringForStick(string $Data): string
    {
        $SendData = new stdClass();
        $SendData->DataID = '{79827379-F36E-4ADA-8A95-5F8D1DC92FA9}';
        $SendData->Buffer = bin2hex($Data);
        return json_encode($SendData);
    }
}
