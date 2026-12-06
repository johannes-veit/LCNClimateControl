<?php
declare(strict_types=1);
require __DIR__ . '/../LCNClimateControl/RoomConfigurationRecovery.php';

$GLOBALS['reads'] = [];
$GLOBALS['sample'] = [];
$GLOBALS['index'] = [];
$GLOBALS['pending'] = false;
function IPS_GetProperty(int $id, string $key): mixed {
    $i = $GLOBALS['index'][$id] ?? 0;
    $s = $GLOBALS['reads'][$id] ?? [[true, true]];
    $p = $s[min($i, count($s)-1)];
    $GLOBALS['sample'][$id] = $p;
    if ($p[0] === 'throw') { throw new RuntimeException('property unavailable'); }
    return $p[0];
}
function IPS_GetConfiguration(int $id): string|false {
    $p = $GLOBALS['sample'][$id];
    $GLOBALS['index'][$id] = ($GLOBALS['index'][$id] ?? 0) + 1;
    if ($p[1] === 'throw') { throw new RuntimeException('JSON unavailable'); }
    return $p[1] === null ? false : json_encode(['S1TargetEnabled' => $p[1]]);
}
function IPS_Sleep(int $ms): void {}
function IPS_SemaphoreEnter(string $key, int $ms): bool { return true; }
function IPS_SemaphoreLeave(string $key): void {}
function IPS_HasChanges(int $id): bool { return $GLOBALS['pending']; }
function must(bool $ok, string $msg): void { if (!$ok) { throw new RuntimeException($msg); } }
function reads(int $id, array $data): void {
    $GLOBALS['reads'][$id] = $data;
    $GLOBALS['index'][$id] = 0;
}

final class Probe {
    use LCNClimateRoomConfigurationRecovery;
    private const MODE_HEATING=0;
    private int $InstanceID=17597;
    public array $buffers=[];
    public array $configured=[];
    public array $runtime=[];
    public array $registered=[];
    public array $attrs=[];
    public int $mode=0;
    public bool $busy=false;
    public int $timer=60000;
    public int $pushed=0;
    public function __construct() {
        for ($i=1;$i<=11;$i++) {
            $this->configured[]=['Enabled'=>true,'Name'=>'Room '.$i,'TargetVariable'=>$i,
                'SendModule'=>$i,'Table'=>'A','UpKey'=>7,'DownKey'=>8];
        }
        $this->runtime=array_slice($this->configured, 0, 5);
        $this->buffers=['ConfigurationValid'=>'0','ConfigurationErrors'=>json_encode(
            array_map(fn($i)=>'Room '.$i.': LCN-Value-Instanz #'.$i.': S1TargetEnabled ist deaktiviert.',range(6,11))
        )];
    }
    public function read(int $id): ?bool { return $this->ReadVerifiedS1Enabled($id); }
    private function SendDebug(string $tag,string $msg,int $level): void {}
    private function GetBuffer(string $key): string { return $this->buffers[$key] ?? ''; }
    private function SetBuffer(string $key,string $v): void { $this->buffers[$key]=$v; }
    private function SetTimerInterval(string $name,int $ms): void { $this->timer=$ms; }
    private function GetMode(): int { return $this->mode; }
    private function IsBusy(): bool { return $this->busy; }
    private function GetPendingMode(): ?int { return null; }
    private function GetPendingCoolingRequests(): array { return []; }
    private function M11ProbeActive(): bool { return false; }
    private function CoolingCommissionActive(): bool { return false; }
    private function ReadAttributeString(string $name): string { return $this->attrs[$name] ?? '{}'; }
    private function GetRuntimeRooms(): array { return $this->runtime; }
    private function GetRooms(): array { return $this->configured; }
    private function ValidateRoom(array $room,bool $debug): bool {
        return $this->ReadVerifiedS1Enabled($room['TargetVariable']) === true;
    }
    private function RegisterRuntimeRoom(array $room,int $position): void {
        $this->registered[]=$room['TargetVariable'];
    }
    private function SetRuntimeRooms(array $rooms): void { $this->runtime=$rooms; }
    private function RefreshRuntimeStatus(): void {}
    private function UpdateChatGPTDiagnostic(): void {}
    private function PushVisualizationState(): void { $this->pushed++; }
}

$p=new Probe();
reads(1,[[true,true]]); must($p->read(1)===true,'normal S1');
reads(1,[[false,true],[true,true],[true,true]]); must($p->read(1)===true,'transient contradiction');
reads(1,[[false,false],[true,true],[true,true]]); must($p->read(1)===true,'transient double false');
reads(1,[[true,false]]); must($p->read(1)===null,'persistent contradiction blocks');
reads(1,[[false,false]]); must($p->read(1)===false,'genuine disabled blocks');
reads(1,[[null,null]]); must($p->read(1)===null,'unreadable blocks');
reads(1,[[true,null]]); must($p->read(1)===true,'native property fallback');
reads(1,[['throw',true]]); must($p->read(1)===true,'JSON fallback');
reads(1,[[true,'throw']]); must($p->read(1)===true,'JSON exception fallback');
reads(1,[[false,false],[false,false],[true,true]]); must($p->read(1)===null,'one late positive insufficient');
reads(1,[[true,true]]);
reads(8,[[false,false]]);
$p->RecoverS1RoomConfiguration();
must(count($p->runtime)===5 && $p->registered===[] && $p->timer===60000,'no partial recovery while one room invalid');
reads(8,[[true,true]]);
$p->mode=1; $p->RecoverS1RoomConfiguration();
$p->mode=0; $p->busy=true; $p->RecoverS1RoomConfiguration();
$p->busy=false; $GLOBALS['pending']=true; $p->RecoverS1RoomConfiguration();
$GLOBALS['pending']=false; $p->attrs['DirectCoolingLocks']='{"8":"locked"}'; $p->RecoverS1RoomConfiguration();
must($p->registered===[],'cooling, job, pending edits and lock block recovery');
$p->attrs['DirectCoolingLocks']='{}';
$p->attrs['CoolingStates']='{"8":true}'; $p->RecoverS1RoomConfiguration();
must($p->registered===[],'stored cooling blocks recovery');
$p->attrs['CoolingStates']='{"8":false}';
$p->configured[10]['SendModule']=10; $p->RecoverS1RoomConfiguration();
must($p->registered===[],'duplicate route blocks recovery');
$p->configured[10]['SendModule']=11;
$p->RecoverS1RoomConfiguration();
must(count($p->runtime)===11 && $p->registered===range(6,11),'six rooms recovered, five left intact');
must($p->buffers['ConfigurationValid']==='1' && $p->buffers['ConfigurationErrors']==='[]'
    && $p->timer===0 && $p->pushed===1,'configuration and visualization recovered');
$p->RecoverS1RoomConfiguration(); must(count($p->registered)===6,'idempotent');
$q=new Probe(); $q->buffers['ConfigurationErrors']='["Room: unrelated mapping error"]';
$q->RecoverS1RoomConfiguration(); must($q->registered===[] && $q->timer===0,'unrelated errors not repaired');
echo "PASS: S1 read errors, six-room recovery, persistent disable, mapping and cooling guards\n";
