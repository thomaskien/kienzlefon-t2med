<?php
declare(strict_types=1);

use Kienzlefon\{CallDesk,CallContract,Config,ControlError};
use function React\Promise\resolve;

function callSettings(string $dir, array $config): array
{
    $file = $dir.'/fon.token';
    file_put_contents($file,bin2hex(random_bytes(32)));
    chmod($file,0600);
    $config['telephony_control']['token_file'] = $file;
    $config['clients'] = [];
    $config['telephony_control']['mode'] = 'unified';
    $config['telephony_control']['binding'] = [
        'extension'=>'300','session'=>CallContract::session(),'revision'=>str_repeat('a',64),
        'instance'=>str_repeat('b',64),'instances'=>['300'=>str_repeat('b',64),'201'=>str_repeat('c',64)],
        'permissions'=>['read','dial','transfer'],'current'=>fn()=>true,'refresh'=>static function(){},
        'pbx_epoch'=>'a312bb50-582f-4859-a7fd-cdeb8a7ae957',
    ];
    return $config;
}

function callState(): array
{
    return ['schema_version'=>2,'pbx_id'=>'test-pbx','pbx_epoch'=>'a312bb50-582f-4859-a7fd-cdeb8a7ae957',
        'extension'=>'300','instance_id'=>str_repeat('b',64),'revision'=>str_repeat('a',64),
        'event_seq'=>5,'available'=>true,'calls'=>[],'extensions'=>[
            ['instance_id'=>str_repeat('b',64),'extension'=>'300','label'=>'Hausbesuch','state'=>'idle','own_phone'=>true,'click_to_dial_source'=>true,
                'transfer_target'=>false,'dial'=>false,'private'=>'removed'],
            ['instance_id'=>str_repeat('c',64),'extension'=>'201','label'=>'Empfang','state'=>'idle','own_phone'=>false,'click_to_dial_source'=>false,
                'transfer_target'=>true,'dial'=>true]]];
}

test('Alte Schlüssel und IP-Bindungen erlauben weder Telefonsteuerung noch Rückfall auf AMI', function () {
    [$dir,$c] = controlEnv();
    try {
        $c['call_statistics']['enabled'] = false;
        $path = $dir.'/old.json';
        foreach (['calls_token_file','pairing.enabled','pairing.json'] as $marker) {
            $old = $c;
            if ($marker === 'calls_token_file') {
                $old['telephony_control']['calls_token_file'] = $dir.'/missing.token';
                $old['telephony_control']['calls_web_bindings'] = ['empfang-1=192.0.2.2'];
            } else touch($dir.'/'.$marker);
            file_put_contents($path,json_encode($old));
            $migrated = Config::load($path);
            eq(isset($migrated['telephony_control']['calls_web_bindings']),false);
            eq(isset($migrated['telephony_control']['calls_token_file']),false);
            eq($migrated['telephony_control']['mode'],'statistics_only');
            $runtime = new Kienzlefon\Runtime($migrated);
            eq($runtime->phones(),null);
            failsCode(fn()=>$runtime->originate([]),'not_supported');
            failsCode(fn()=>new CallDesk($migrated,'invalid'),'state_unavailable');
            if ($marker !== 'calls_token_file') unlink($dir.'/'.$marker);
        }
    } finally { cleanControl($dir); }
});

test('Control v2 verwirft ungeprüfte Felder, fremde Anlagen und unpassende eigene Telefone', function () {
    [$dir,$c] = controlEnv();
    try {
        $c = callSettings($dir,$c);
        $body = callState();
        $transport = function ($method, $url, $cmd, $headers) use (&$body) {
            eq($method, 'GET');
            eq($url, '/control/v2/state?extension=300');
            eq($headers['X-Kienzlefon-Instance'],str_repeat('b',64));
            eq(CallContract::uuid($headers['X-Kienzlefon-Session'],true),true);
            eq(isset($headers['X-Kienzlefon-Revision']),false);
            return resolve(['status'=>200,'body'=>$body]);
        };
        $read = fn()=>settled((new CallDesk($c,'@session',$transport))->snapshot());
        eq(str_contains(json_encode($read()),'removed'),false);
        $body['pbx_id'] = 'other';
        failsCode($read,'state_unavailable');
        $body = callState();
        $body['extensions'][0]['own_phone'] = false;
        failsCode($read,'phone_forbidden');
        $body = callState();
        $body['instance_id'] = str_repeat('f',64);
        failsCode($read,'state_unavailable');
        $body = callState();
        $body['extensions'][0]['dial'] = 1;
        failsCode($read,'state_unavailable');
        $body = callState();
        $body['available'] = false;
        eq($read()['extensions'][201]['dial'], false);
    } finally { cleanControl($dir); }
});

test('Control v2 wiederholt nach Timeout ausschließlich eine Abfrage mit gleicher Auftrags-ID', function () {
    [$dir,$c] = controlEnv();
    try {
        $c = callSettings($dir,$c);
        $posts = [];
        $request = ['extension'=>'300','request_id'=>'c57a816b-567b-48b3-a0b8-2b9aeaad6d7f','number'=>'0301234567'];
        $transport = function ($method, $url, $body, $headers) use (&$posts) {
            if ($method === 'POST') {
                eq($headers['X-Kienzlefon-Revision'],str_repeat('a',64));
                $posts[] = $body;
                return React\Promise\reject(new ControlError('upstream_timeout'));
            }
            if (str_contains($url,'requests/')) return resolve(['status'=>404,'body'=>['error'=>['code'=>'request_not_found']]]);
            return resolve(['status'=>200,'body'=>callState() + ['events'=>[]]]);
        };
        $desk = new CallDesk($c,'@session',$transport);
        eq(settled($desk->submit('dial',$request))['state'],'unknown');
        $desk = new CallDesk($c,'@session',$transport);
        eq(settled($desk->submit('dial',$request))['state'],'unknown');
        eq(count($posts),1);
        eq($posts[0]['extension'],'300');
        eq(array_intersect(['source_extension','client_id'],array_keys($posts[0])),[]);
        eq($posts[0]['target_type'],'external');
        failsCode(fn()=>settled($desk->submit('dial',['number'=>'0309999999']+$request)), 'request_id_conflict');
        failsCode(fn()=>settled($desk->submit('dial',['request_id'=>strtoupper($request['request_id'])]+$request)), 'invalid_request');
        eq(count($posts),1);
    } finally { cleanControl($dir); }
});

test('Control v2 trennt Mitarbeiter, Zielannahme und bestätigte Brücke', function () {
    $leg = ['role'=>'employee','extension'=>'300','phase'=>'answered','leg_id'=>'e0abcaee-918d-5e69-b810-9c2c118732ce'];
    $call = ['call_id'=>'8322dcb4-90f0-5600-9ada-d924886bef43','phase'=>'calling_target','allowed_actions'=>['blind','attended'],
        'peer_number'=>'0301234567','legs'=>[$leg,['role'=>'peer','extension'=>'','phase'=>'answered','leg_id'=>'f0abcaee-918d-5e69-b810-9c2c118732ce']]];
    $view = CallContract::call($call,'300');
    eq(CallContract::progress($view),'target_answered');
    eq($view['allowed_actions'],[]);
    $call['phase'] = 'connected';
    $call['legs'][0]['phase'] = $call['legs'][1]['phase'] = 'connected';
    eq(CallContract::call($call,'300')['can_transfer'],true);
    $call['legs'][0]['phase'] = 'ended';
    $call['legs'][0]['reason'] = 'answered_elsewhere';
    eq(CallContract::call($call,'300')['allowed_actions'],[]);
});
