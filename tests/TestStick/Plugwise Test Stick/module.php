<?php

declare(strict_types=1);

/**
 * IO-Instanz für Unit-Tests: simuliert Stick, Circle+ und Nodes und beantwortet jedes Paket sofort.
 * So liegt die Antwort schon vor, wenn das Network nach dem Senden auf sie wartet.
 */
class PlugwiseTestStick extends IPSModuleStrict
{
    public const StickMAC = '000D6F0000AAAAAA';
    public const CirclePlusMAC = '000D6F0000BBBBBB';

    /** @var string[] Alle gesendeten Befehle (4 Zeichen). */
    public static array $Sent = [];

    /** @var string[] Am Circle+ angelernte Nodes. */
    public static array $Nodes = [];

    /** Antwortet ein Node auf den Reset? */
    public static bool $AnswerReset = true;

    private static int $Sequence = 0;

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        $this->SetStatus(IS_ACTIVE);
    }

    public function SetStatusForTest(int $Status): void
    {
        $this->SetStatus($Status);
    }

    public function ForwardData(string $JSONString): string
    {
        $Frame = substr(hex2bin(json_decode($JSONString, true)['Buffer']), 4, -6);
        $Command = substr($Frame, 0, 4);
        $Payload = substr($Frame, 4);
        self::$Sent[] = $Command;
        $FrameID = sprintf('%04X', ++self::$Sequence);
        $Reply = $this->Reply($Command, $Payload);
        $this->Push('0000' . $FrameID . '00C1');
        if ($Reply !== null) {
            $this->Push(substr($Reply, 0, 4) . $FrameID . substr($Reply, 4));
        }
        return '';
    }

    /**
     * Ein Node meldet, dass er dem Netzwerk beigetreten ist.
     */
    public function NodeJoined(string $NodeMAC): void
    {
        $this->Push(\Plugwise\Command::AckAssociationResponse . 'FFFD' . $NodeMAC);
    }

    /**
     * Antwort ohne FrameID: Befehl (4 Zeichen), MAC und Daten.
     */
    private function Reply(string $Command, string $Payload): ?string
    {
        $NodeMAC = substr($Payload, 0, 16);
        $Data = substr($Payload, 16);
        switch ($Command) {
            case \Plugwise\Command::StickStatusRequest:
                return '0011' . self::StickMAC . '0101' . '00' . substr(self::CirclePlusMAC, 2) . '1234' . 'FF';
            case \Plugwise\Command::GetConnectedCirclePlus:
                return '0000' . \Plugwise\AckMsg::CONNECTED . $NodeMAC;
            case \Plugwise\Command::InfoRequest:
                return '0024' . $NodeMAC . '1A0C0000' . '00044000' . '0185' . '653907008512' . '4E0843A9' . '02';
            case \Plugwise\Command::AssociatedNodesRequest:
                return '0019' . $NodeMAC . (self::$Nodes[hexdec($Data)] ?? 'FFFFFFFFFFFFFFFF') . $Data;
            case \Plugwise\Command::RemoveNodeRequest:
                self::$Nodes = array_values(array_diff(self::$Nodes, [$Data]));
                return '001D' . $NodeMAC . $Data . '01';
            case \Plugwise\Command::EnableJoiningRequest:
                return '0000' . ($Payload == '01' ? \Plugwise\AckMsg::JOININGENABLE : \Plugwise\AckMsg::JOININGDISABLE) . self::CirclePlusMAC;
            case \Plugwise\Command::ResetRequest:
                return self::$AnswerReset ? '0000' . \Plugwise\AckMsg::DISCONNECTED . $NodeMAC : '0000' . \Plugwise\AckMsg::OUTOFRANGE . $NodeMAC;
            default:
                return '0000' . \Plugwise\AckMsg::OUTOFRANGE . $NodeMAC;
        }
    }

    private function Push(string $Frame): void
    {
        $this->SendDataToChildren(json_encode([
            'DataID' => '{018EF6B5-AB94-40C6-AA53-46943E824ACF}',
            'Buffer' => bin2hex("\x05\x05\x03\x03" . $Frame . self::Checksum($Frame) . "\r\n")
        ]));
    }

    /** CRC-16/XMODEM */
    private static function Checksum(string $Data): string
    {
        $Crc = 0;
        foreach (str_split($Data) as $Char) {
            $Crc ^= ord($Char) << 8;
            for ($i = 0; $i < 8; $i++) {
                $Crc = (($Crc & 0x8000) ? ($Crc << 1) ^ 0x1021 : $Crc << 1) & 0xFFFF;
            }
        }
        return sprintf('%04X', $Crc);
    }
}
