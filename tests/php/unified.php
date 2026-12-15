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
        ['routing_token_file'=>'/etc/test/routing.token']
    ] as $invalid) rejects(fn()=>$check($invalid));
    failsCode(fn()=>(new ControlTransport($t))->request('GET','/control/v1/state'),'not_supported');
});

test('Control v2 schneidet lokale Rechte mit Fon, entzieht alte Bindungen und verwirft widersprüchliche Daten', function () {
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
    eq($link->routingClients(),['reception']);
    eq($link->phoneRights(),['read']);
    eq($link->instance('300'),str_repeat('a',64));
    $connection['clients'][0]['extension']='201';
    settled($link->poll());
    eq($link->available(),false);
    $connection['clients'][0]['extension']='';
    $connection['clients'][0]['permissions']=['read','routing'];
    settled($link->poll());
    eq($link->available(),false);
    $connection['clients'][0]['permissions']=['routing'];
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
    eq($restricted->routingClients(),[]);
    eq($restricted->instance('300'),str_repeat('a',64));
});

test('Control v2 nutzt für Anlagenstatus, Schaltung und Nachlesen ausschließlich v2', function () {
    [$dir,$c,$state,$caps,$cmd,$now]=controlEnv();
    try {
        $c['telephony_control']['mode']='unified';
        $seen=[];
        $send=function($method,$path)use(&$seen,$state,$caps){
            $seen[]=$method.' '.$path;
            return match ($path) {
                '/control/v2/plant/capabilities'=>resolve(['status'=>200,'body'=>$caps]),
                '/control/v2/plant/state'=>resolve(['status'=>200,'body'=>$state]),
                default=>React\Promise\reject(new ControlError('upstream_timeout')),
            };
        };
        $control = new TelephonyControl($c,false,$send,fn()=>$now,fn()=>100.);
        settled($control->refresh());
        settled($control->submit($cmd,['empfang-1'],'test-pbx'));
        $control->poll();
        eq(in_array('POST /control/v2/routing/requests',$seen,true),true);
        eq(in_array('GET /control/v2/routing/requests/'.$cmd['request_id'],$seen,true),true);
        eq(str_contains(implode(' ',$seen),'/control/v1'),false);
    } finally {cleanControl($dir);}
});
