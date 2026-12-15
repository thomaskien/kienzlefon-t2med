<?php
declare(strict_types=1);
namespace Kienzlefon;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use function React\Promise\resolve;

final class TelephonyControl
{
    private ?InstallationRouting $routing = null;
    private ?UnifiedControl $connection = null;
    public function bind(UnifiedControl $connection): void { $this->connection = $connection; }
    private \Closure $send;
    private \Closure $wall;
    private \Closure $mono;
    private ?array $caps=null;
    private ?array $snapshot=null;
    private string $failure='not_configured';
    private float $received=0;
    private float $roundtrip=0;
    private bool $refreshing=false;
    private array $timers=[];
    private const EPOCH='de000000-0000-4000-8000-000000000001';
    public function __construct(private array $config, private bool $demo=false, ?callable $transport=null, ?callable $wall=null, ?callable $mono=null)
    {
        $this->wall=\Closure::fromCallable($wall ?? static fn()=>microtime(true));
        $this->mono=\Closure::fromCallable($mono ?? static fn()=>hrtime(true)/1e9);
        $this->send=\Closure::fromCallable($transport ?? (new ControlTransport($config['telephony_control']))->request(...));
        if ($this->enabled()) $this->failure='source_disconnected';
    }
    private function enabled(): bool { return $this->config['telephony_control']['enabled']; }
    public function unified(): bool { return ($this->config['telephony_control']['mode'] ?? '') === 'unified'; }
    private function route(string $path): string
    {
        if (!$this->unified()) return '/control/v1/'.$path;
        return '/control/v2/plant/'.$path;
    }
    public function routing(): InstallationRouting
    {
        if (!$this->unified() || !$this->enabled() || $this->demo) throw new ControlError('not_supported');
        return $this->routing ??= new InstallationRouting($this->config['telephony_control'], $this->send, $this->wall, $this->mono);
    }
    private function now(): float { return ($this->wall)(); }
    private function tick(): float { return ($this->mono)(); }
    private function stamp(): string { return gmdate('Y-m-d\TH:i:s\Z',(int)$this->now()); }
    public function start(): void
    {
        if ($this->demo || !$this->enabled()) return;
        $this->refresh();
        $this->timers[]=Loop::addPeriodicTimer(2,fn()=>$this->refresh());
        $this->timers[]=Loop::addPeriodicTimer(3600,function(){try{(new RoutingJournal($this->config['telephony_control']['request_database']))->prune($this->now());}catch(\Throwable){}});
    }
    public function aiEnabled(): bool { return $this->demo || ($this->snapshot['ai_enabled'] ?? false); }
    public function connected(): bool { return $this->caps!==null && $this->snapshot!==null; }
    public function verifiedFor(string $epoch): bool
    {
        return $this->connected() && ($this->snapshot['epoch'] ?? null) === $epoch
            && $this->snapshot['live'] !== null;
    }
    public function stop(): void { foreach($this->timers as $timer) Loop::cancelTimer($timer); $this->timers=[]; }
    public function refresh(): PromiseInterface
    {
        if (!$this->enabled() || $this->demo || $this->refreshing) return resolve(null);
        if ($this->connection && !$this->connection->permits('live')) {
            $this->caps = $this->snapshot = null;
            return resolve(null);
        }
        $this->refreshing=true; $start=$this->tick();
        $cap=$this->caps===null ? ($this->send)('GET',$this->route('capabilities'),null)->then(function($r){
            if ($r['status']!==200) throw new ControlError(in_array($r['status'],[401,403],true)?'upstream_authentication_failed':'upstream_unreachable');
            if (!is_array($r['body']) || !TelephonyContract::valid('ControlCapabilities',$r['body'],true) || $r['body']['pbx_id']!==$this->config['telephony_control']['pbx_id']) throw new ControlError('state_unavailable');
            $this->caps=TelephonyContract::project('ControlCapabilities',$r['body']);
        }) : resolve(null);
        return $cap->then(fn()=>($this->send)('GET',$this->route('state'),null))->then(function($r) use($start){
            if ($r['status']!==200) throw new ControlError(in_array($r['status'],[401,403],true)?'upstream_authentication_failed':'upstream_unreachable');
            $s=$r['body'];
            if (!is_array($s) || ($s['schema_version']??null)!==1 || ($s['pbx_id']??null)!==$this->config['telephony_control']['pbx_id'] || !array_key_exists('pbx_epoch',$s) || ($s['pbx_epoch']!==null&&!TelephonyContract::valid('UUID',$s['pbx_epoch'])) || TelephonyContract::timestamp($s['generated_at']??null)===null) throw new ControlError('state_unavailable');
            // Validate independently: a broken routing source must not hide valid counters.
            $l=is_array($s['live_counters']??null)&&TelephonyContract::valid('LiveCounters',$s['live_counters'],true);
            $r=is_array($s['routing_control']??null)&&TelephonyContract::valid('RoutingControl',$s['routing_control'],true);
            $ext=is_array($s['extensions']??null)&&array_is_list($s['extensions'])&&count($s['extensions'])<=1000;
            if ($ext) foreach($s['extensions'] as $e) if (!TelephonyContract::valid('ControlExtension',$e,true)) {$ext=false;break;}
            if ($r&&$ext) $r=TelephonyContract::routingSemantics($s['routing_control'],$s['extensions']); else $r=false;
            if (($l&&$s['live_counters']['status']==='current'&&$s['live_counters']['pbx_epoch']!==$s['pbx_epoch']) || ($r&&$s['routing_control']['available']&&$s['routing_control']['pbx_epoch']!==$s['pbx_epoch'])) throw new ControlError('state_unavailable');
            $this->snapshot=['epoch'=>$s['pbx_epoch'],'ai_enabled'=>($s['ai_enabled'] ?? false) === true,'live'=>$l?TelephonyContract::project('LiveCounters',$s['live_counters']):null,'routing'=>$r?TelephonyContract::project('RoutingControl',$s['routing_control']):null,'extensions'=>$r?array_map(fn($e)=>TelephonyContract::project('ControlExtension',$e),$s['extensions']):[]];
            $this->received=$this->tick(); $this->roundtrip=max(0,($this->received-$start)*1000); $this->failure='source_incomplete';
        })->then(function(){$this->refreshing=false;},function(\Throwable $e){
            $this->snapshot=null; $this->failure=$e instanceof ControlError&&$e->reason==='state_unavailable'?'source_incomplete':'source_disconnected'; $this->refreshing=false;
        });
    }
    public static function unknownRouting(): array
    {
        $p=['can_enable'=>false,'can_disable'=>false,'enable_reason'=>'state_unknown','disable_reason'=>'state_unknown'];
        return ['normal'=>null,'specialist'=>null,'permissions'=>['normal'=>$p,'specialist'=>$p]];
    }
    private function unavailableRouting(string $reason): array
    {
        return ['supported'=>$this->caps['features']['routing_control']??false,'enabled'=>null,'available'=>false,'pbx_epoch'=>null,'revision'=>null,'as_of'=>null,'age_ms'=>null,'max_age_ms'=>10000,'reason_code'=>$reason,'groups'=>[['id'=>'normal','label'=>'Normal','ivr_digit'=>null,'available'=>false],['id'=>'specialist','label'=>'ROT','ivr_digit'=>'9','available'=>false]]];
    }
    private function unavailableLive(string $reason): array
    {
        return ['status'=>'unavailable','reason_code'=>$reason,'pbx_epoch'=>null,'as_of'=>null,'age_ms'=>null,'max_age_ms'=>10000,'waiting'=>null,'ivr'=>null,'ai'=>null];
    }
    private function age(array $v): int
    {
        // Preserve the producer's age; add transport and monotonic local residence.
        return (int)ceil(max($v['age_ms']+$this->roundtrip+max(0,($this->tick()-$this->received)*1000),max(0,($this->now()-(TelephonyContract::timestamp($v['as_of'])??0))*1000)));
    }
    public function view(array $localExtensions, ?float $stateAt, array $statistics, bool $directory = false): array
    {
        if($this->demo && $this->snapshot===null) $this->demoState($localExtensions);
        if ($this->connection && !$this->connection->permits('live',$this->snapshot['epoch'] ?? null)) {
            $this->snapshot = $this->caps = null;
        }
        $live=$this->snapshot['live']??$this->unavailableLive($this->failure);
        $routing=$this->snapshot['routing']??$this->unavailableRouting($this->failure);
        if (!$this->demo && $this->caps!==null) {
            if (!$this->caps['features']['live_counters']) $live=$this->unavailableLive('not_supported');
            if (!$this->caps['features']['routing_control']) $routing=$this->unavailableRouting('not_supported');
        }
        if ($this->demo) { $live['as_of']=$routing['as_of']=$this->stamp();$live['age_ms']=$routing['age_ms']=0;$this->received=$this->tick(); }
        if ($live['status']==='current') { $live['age_ms']=$this->age($live); if($live['age_ms']>=10000)$live=$this->unavailableLive('stale'); }
        if ($routing['available']) { $routing['age_ms']=$this->age($routing); if($routing['age_ms']>=10000)$routing=$this->unavailableRouting('stale'); }
        $byId=array_column($this->snapshot['extensions']??[],null,'id'); $local=array_column($localExtensions,null,'id');
        $inactive = $this->unified() ? [] : $this->config['telephony']['inactive_extensions'];
        $ids = array_diff($directory && ($this->unified() || $local) ? array_keys($local) : array_unique(array_merge(array_keys($local), array_keys($byId))), $inactive);
        $extensions=[];
        $stateAge=$stateAt===null?null:(int)max(0,ceil(($this->now()-$stateAt)*1000));
        foreach($ids as $id){
            $e=$local[$id]??null; $known=$e!==null&&$stateAge!==null&&$stateAge<10000;
            $state=$known?($e['state']??'unknown'):'unknown'; if(!in_array($state,['idle','ringing','busy','offline','unknown'],true))$state='unknown';
            $extensions[]=['id'=>(string)$id,'label'=>($directory ? ($e['label']??null) : null)??$byId[$id]['label']??$e['label']??(string)$id,'state'=>$state,'state_as_of'=>$known?gmdate('Y-m-d\TH:i:s\Z',(int)$stateAt):null,'state_age_ms'=>$known?$stateAge:null,'routing'=>$routing['available']?($byId[$id]['routing']??self::unknownRouting()):self::unknownRouting()];
        }
        return ['schema_version'=>1,'generated_at'=>$this->stamp(),'source'=>$this->demo?'demo':'live','capabilities'=>['live_counters'=>$this->caps['features']['live_counters']??false,'routing_control'=>$this->caps['features']['routing_control']??false,'call_statistics'=>$this->demo||$this->config['call_statistics']['enabled']],'live_counters'=>$live,'routing_control'=>$routing,'extensions'=>$extensions,'call_statistics'=>$statistics];
    }
    private function demoState(array $extensions): void
    {
        $this->caps=['features'=>['live_counters'=>true,'routing_control'=>true]];
        $r=$this->unavailableRouting('not_configured'); $r=array_replace($r,['supported'=>true,'enabled'=>true,'available'=>true,'pbx_epoch'=>self::EPOCH,'revision'=>'r1:'.self::EPOCH.':1','as_of'=>$this->stamp(),'age_ms'=>0,'reason_code'=>null]);
        foreach($r['groups'] as &$g)$g['available']=true;unset($g);
        $p=['can_enable'=>true,'can_disable'=>true,'enable_reason'=>null,'disable_reason'=>null];
        $ext=array_map(fn($e)=>['id'=>$e['id'],'label'=>$e['label'],'routing'=>['normal'=>true,'specialist'=>true,'permissions'=>['normal'=>$p,'specialist'=>$p]]],$extensions);
        $this->snapshot=['live'=>array_replace($this->unavailableLive('not_configured'),['status'=>'current','reason_code'=>null,'pbx_epoch'=>self::EPOCH,'as_of'=>$this->stamp(),'age_ms'=>0,'waiting'=>2,'ivr'=>1,'ai'=>1]),'routing'=>$r,'extensions'=>$ext]; $this->received=$this->tick();
        $this->demoPermissions();
    }
    private function demoPermissions(): void
    {
        foreach(['normal','specialist'] as $g){$n=count(array_filter($this->snapshot['extensions'],fn($e)=>$e['routing'][$g]));
            foreach($this->snapshot['extensions'] as &$e){$last=$e['routing'][$g]&&$n===1;$e['routing']['permissions'][$g]['can_disable']=!$last;$e['routing']['permissions'][$g]['disable_reason']=$last?'last_member':null;}unset($e);
        }
    }
}
