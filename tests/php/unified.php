<?php
declare(strict_types=1);

use Kienzlefon\{Config,ControlError,ControlTransport,TelephonyControl,UnifiedControl};
use function React\Promise\resolve;

test('Ein Dienstzugang verlangt einen festen TLS-Pin und passende lokale Quelle', function () {
    $pin = str_repeat('a',64);
    $c = config();
    $t = array_replace($c['telephony_control'], ['mode'=>'unified','enabled'=>true,'pbx_id'=>'praxis',
        'installation_id'=>'a312bb50-582f-4859-a7fd-cdeb8a7ae957',
        'base_url'=>'https://10.1.1.1:8767','tls_fingerprint'=>$pin,'source_ip'=>'10.1.1.2']);
    $check = fn($values)=>Config::validate(array_replace($c,['telephony_control'=>array_replace($t,$values)]));
    $check([]);
    $check(['base_url'=>'http://127.0.0.1:8767','tls_fingerprint'=>'','source_ip'=>'127.0.0.1']);
    $check(['base_url'=>'https://[fd00::10]:8767','source_ip'=>'fd00::1']);
    foreach ([
        ['base_url'=>'http://10.1.1.1:8767','tls_fingerprint'=>''],
        ['base_url'=>'http://127.0.0.1:8767','tls_fingerprint'=>''],
        ['base_url'=>'https://10.1.1.1:8767/other'],['base_url'=>'https://example.com:8767'],
        ['tls_fingerprint'=>''], ['tls_fingerprint'=>strtoupper($pin)], ['source_ip'=>'0.0.0.0'],
        ['source_ip'=>'::1'], ['installation_id'=>''], ['mode'=>'legacy'],
    ] as $invalid) rejects(fn()=>$check($invalid));
    failsCode(fn()=>(new ControlTransport($t))->request('GET','/control/v1/state'),'not_supported');
});

test('Control v2 ignoriert alte Listen und prüft Anlagenbindung und Verzeichnis', function () {
    $c = config();
    $id = 'a312bb50-582f-4859-a7fd-cdeb8a7ae957';
    $c['telephony_control'] = array_replace($c['telephony_control'], ['mode'=>'unified','enabled'=>true,
        'installation_id'=>$id,'pbx_id'=>'praxis']);
    $c['clients'] = ['desk'=>['extension'=>'300']];
    $c['app_access']['allowed_clients'] = ['desk','reception'];
    $common = ['schema_version'=>2,'pbx_id'=>'praxis','pbx_epoch'=>$id,'available'=>true,'revision'=>str_repeat('c',64)];
    $connection = $common + ['installation_id'=>$id,'permissions'=>['directory','read','dial','routing'],
        'phone_access'=>['mode'=>'directory','permissions'=>['read']],
        'pending'=>['desk'],'clients'=>[
            ['client_id'=>'reception','extension'=>'','permissions'=>['routing']],
            ['client_id'=>'other','extension'=>'','permissions'=>['routing']]]];
    $directory = $common + ['extensions'=>[['extension'=>'300','instance_id'=>str_repeat('a',64),'state'=>'ringing','label'=>'Hausbesuch']]];
    $routes = [];
    $send = function ($method,$path) use (&$routes,&$connection,&$directory) {
        $routes[] = $path;
        return resolve(['status'=>200,'body'=>match($path) {
            '/control/v2/connection'=>$connection, '/control/v2/directory'=>$directory, default=>null,
        }]);
    };
    $link = new UnifiedControl($c,static function(){},$send);
    $plant = new TelephonyControl($c,false,$send);
    $plant->bind($link);
    settled($link->poll());
    settled($plant->refresh());
    eq($routes,['/control/v2/connection','/control/v2/directory']);
    eq($link->permits('routing'),true);
    eq($link->phoneRights(),['read']);
    eq($link->instance('300'),str_repeat('a',64));
    unset($connection['clients'],$connection['pending']);
    settled($link->poll());
    eq($link->permits('routing'),true);
    $directory['revision']=str_repeat('b',64);
    settled($link->poll());
    eq($link->directory(),[[],null]);
    $directory['revision']=$connection['revision'];
    $directory['extensions'][0]['mobile']='privat';
    settled($link->poll());
    eq($link->available(),false);
    unset($directory['extensions'][0]['mobile']);
    $connection['installation_id']='b312bb50-582f-4859-a7fd-cdeb8a7ae957';
    settled($link->poll());
    eq($link->available(),false);
    $c['app_access']['workplace_mode']='selected';
    $c['app_access']['allowed_clients']=[];
    $connection['installation_id']=$id;
    $restricted = new UnifiedControl($c,static function(){},$send);
    settled($restricted->poll());
    eq($restricted->permits('routing'),true);
    eq($restricted->instance('300'),str_repeat('a',64));
});

/** A controllable Fon clock and transport, sharing the real journal across restarts. */
function routingEnvironment(): object
{
    [$dir,$config,$state,,,$now] = controlEnv();
    $id = 'a312bb50-582f-4859-a7fd-cdeb8a7ae957';
    $config['telephony_control']['mode'] = 'unified';
    $config['telephony_control']['installation_id'] = $id;
    $state['schema_version'] = 2;
    unset($state['live_counters']);
    foreach ($state['extensions'] as &$row) unset($row['label']);
    unset($row);
    $state += ['installation_id'=>$id,'scope'=>'installation','granted'=>true,
        'remote_enabled'=>true,'reason_code'=>null,'migration_required'=>false];
    $env = (object)['dir'=>$dir,'config'=>$config,'now'=>$now,'access'=>$state,'status'=>200,'posts'=>[],'reads'=>[],
        'intent'=>['extension'=>'201','route'=>'normal','member'=>true],
        'result'=>['status'=>404,'body'=>['schema_version'=>2,'request'=>null,
            'error'=>(new ControlError('request_not_found'))->payload()]]];
    $send = static function ($method,$path,$body) use ($env) {
        if ($method==='POST') {
            $env->posts[] = [$path,$body];
            return React\Promise\reject(new ControlError('upstream_timeout'));
        }
        if ($path==='/control/v2/routing/access') return resolve(['status'=>$env->status,'body'=>$env->access]);
        $env->reads[] = $path;
        return resolve($env->result);
    };
    $env->restart = static fn() => (new TelephonyControl($config,false,$send,fn()=>$env->now,fn()=>100.0))->routing();
    return $env;
}

test('Routing v2: lost reply survives restart, rejects other jobs and only reads the original ID', function () {
    $env = routingEnvironment();
    try {
        $lost = settled(($env->restart)()->submit($env->intent));
        eq($lost['request']['state'],'unknown');
        $id = $lost['request']['request_id'];
        eq($env->posts[0][1]['request_id'],$id);
        $routing = ($env->restart)();
        eq(settled($routing->get($id))['request']['state'],'unknown');
        $done = array_replace($lost['request'],['state'=>'applied','error'=>null,'changed'=>false,
            'applied_at'=>$env->access['generated_at'],'result_revision'=>$env->access['routing_control']['revision']]);
        $env->result = ['status'=>200,'body'=>['schema_version'=>2,'request'=>$done,'error'=>null]];
        foreach ([['extension'=>'999'],['client_id'=>'old'],['member'=>false],['request_id'=>$env->access['pbx_epoch']]] as $bad) {
            $env->result['body']['request'] = array_replace($done,$bad);
            failsCode(fn()=>settled($routing->get($id)),'state_unavailable');
        }
        $env->result['body']['request'] = $done;
        eq(settled($routing->get($id))['request'],$done);
        eq(array_unique($env->reads),['/control/v2/routing/requests/'.$id]);
        $env->access['granted']=false;
        $env->access['reason_code']='routing_forbidden';
        $env->access['extensions']=[];
        failsCode(fn()=>settled($routing->get($id)),'routing_forbidden');
        eq(count($env->posts),1);
    } finally { cleanControl($env->dir); }
});

test('Routing v2: only a confirmed missing job after its deadline expires an uncertain result', function () {
    $env = routingEnvironment();
    try {
        $routing = ($env->restart)();
        $id = settled($routing->submit($env->intent))['request']['request_id'];
        eq(settled($routing->get($id))['request']['state'],'unknown');
        $env->now += 31;
        $env->access['generated_at']=$env->access['routing_control']['as_of']=gmdate('c',(int)$env->now);
        $env->result['status']=503;
        failsCode(fn()=>settled($routing->get($id)),'state_unavailable');
        $env->result['status']=404;
        eq(settled($routing->get($id))['request']['state'],'expired');
        eq(count($env->posts),1);
    } finally { cleanControl($env->dir); }
});

test('Routing v2: unsupported, stale, inconsistent and foreign grants never enable a fallback', function () {
    $env = routingEnvironment();
    try {
        $routing = ($env->restart)();
        $env->status = 404;
        failsCode(fn()=>settled($routing->submit($env->intent)),'not_supported');
        $env->status = 200;
        $base = $env->access;
        foreach ([['schema_version'=>1],['scope'=>'client'],['installation_id'=>$base['pbx_epoch']],
                  ['pbx_id'=>'other'],['pbx_epoch'=>$base['installation_id']],['migration_required'=>true],
                  ['reason_code'=>'admin_locked'],['generated_at'=>gmdate('c',(int)$env->now-10)],
                  ['routing_control'=>['age_ms'=>10000]],['extensions'=>[['private'=>'invalid']]]] as $bad) {
            $env->access = array_replace_recursive($base,$bad);
            failsCode(fn()=>settled($routing->submit($env->intent)),'state_unavailable');
        }
        eq($env->posts,[]);
        eq($env->reads,[]);
    } finally { cleanControl($env->dir); }
});

test('Routing v2: service checks also work with only routing, without phone and live rights', function () {
    $env = routingEnvironment();
    try {
        $base = array_intersect_key($env->access,array_flip(['schema_version','pbx_id','pbx_epoch']));
        $common = $base + ['available'=>true];
        $connection = $common + ['revision'=>str_repeat('c',64),'permissions'=>['routing'],
            'installation_id'=>$env->access['installation_id']];
        $env->access['generated_at']=$env->access['routing_control']['as_of']=gmdate('c');
        $send = function ($method,$path) use ($env,$connection,$common) {
            $env->reads[] = $path;
            return resolve(['status'=>200,'body'=>match($path) {
                '/control/v2/connection'=>$connection,
                '/control/v2/occupancy'=>$common+['active_channels'=>0,'busy'=>false],
                '/control/v2/routing/access'=>$env->access,
            }]);
        };
        $link = new UnifiedControl($env->config,static function(){},$send);
        $status = settled($link->verify());
        eq($status['routing'],'available');
        eq($status['phones'],0);
        eq($link->phoneRights(),[]);
        eq($link->available(),false);
        eq($link->directory(),[[],null]);
        eq($env->reads,['/control/v2/connection','/control/v2/routing/access','/control/v2/connection','/control/v2/occupancy']);
    } finally { cleanControl($env->dir); }
});

test('Routing v2: old and foreign journal entries stay inaccessible on the same PBX', function () {
    $env = routingEnvironment();
    try {
        $db = new PDO('sqlite:'.$env->config['telephony_control']['request_database']);
        $db->exec('PRAGMA application_id=1262899794; CREATE TABLE routing_requests (
            id TEXT PRIMARY KEY, command TEXT NOT NULL, job TEXT NOT NULL, terminal INTEGER NOT NULL,
            updated REAL NOT NULL, paired_pbx TEXT)');
        $id = 'a312bb50-582f-4859-a7fd-cdeb8a7ae957';
        $db->prepare('INSERT INTO routing_requests VALUES(?,?,?,1,?,?)')
            ->execute([$id,'{"client_id":"old"}','{"state":"applied"}',$env->now,$env->access['pbx_id']]);
        $routing = ($env->restart)();
        failsCode(fn()=>settled($routing->get($id)),'request_not_found');
        $db->prepare('UPDATE routing_requests SET installation_id=?')->execute([$env->access['pbx_epoch']]);
        failsCode(fn()=>settled($routing->get($id)),'request_not_found');
        eq($env->reads,[]);
        eq($env->posts,[]);
    } finally { cleanControl($env->dir); }
});

test('Routing v2: explicit denial on execution is terminal and does not forward upstream text', function () {
    $env = routingEnvironment();
    try {
        $routing = ($env->restart)();
        $job = settled($routing->submit($env->intent))['request'];
        $job['state'] = 'rejected';
        $job['error'] = (new ControlError('routing_forbidden'))->payload();
        $job['error']['message'] = 'private upstream detail';
        $env->result = ['status'=>200,'body'=>['schema_version'=>2,'request'=>$job,'error'=>$job['error']]];
        $result = settled($routing->get($job['request_id']));
        eq($result['request']['state'],'rejected');
        eq($result['error']['code'],'routing_forbidden');
        eq(str_contains(json_encode($result),'private upstream detail'),false);
        eq(count($env->posts),1);
    } finally { cleanControl($env->dir); }
});
