<?php
use React\Http\Message\ServerRequest;
use Kienzlefon\{Config,Runtime,HttpApi,TelephonyContract as Contract, TelephonyControl as Control, ControlError, RoutingJournal};

function controlFixture(string $name): array {
    foreach(json_decode(file_get_contents(dirname(__DIR__,2).'/docs/telefonie-v1/fixtures.json'),true)['fixtures'] as $f)if($f['name']===$name)return $f['body'];
    throw new RuntimeException('Fixture missing '.$name);
}
function settled($promise) { $value=null;$error=null;$promise->then(function($v)use(&$value){$value=$v;},function($e)use(&$error){$error=$e;});if($error)throw $error;return $value; }
function failsCode(callable $fn,string $code): void { try{$fn();}catch(ControlError $e){eq($e->reason,$code);return;}throw new RuntimeException('Expected '.$code); }
function controlEnv(): array {
    $dir=sys_get_temp_dir().'/kf-control-'.bin2hex(random_bytes(6));mkdir($dir,0700);
    $c=Config::validate(config());$c['telephony_control']['enabled']=true;$c['telephony_control']['request_database']=$dir.'/requests.sqlite';
    $overview=controlFixture('overview-current');$state=['schema_version'=>1,'pbx_id'=>'test-pbx','pbx_epoch'=>$overview['routing_control']['pbx_epoch'],'generated_at'=>$overview['generated_at'],'live_counters'=>$overview['live_counters'],'routing_control'=>$overview['routing_control'],'extensions'=>array_map(fn($e)=>array_intersect_key($e,array_flip(['id','label','routing'])),$overview['extensions'])];
    $c['telephony_control']['pbx_id']='test-pbx';$now=Contract::timestamp($state['generated_at']);
    $caps=['schema_version'=>1,'pbx_id'=>'test-pbx','features'=>['live_counters'=>true,'routing_control'=>true,'statistics_events'=>true],'limits'=>['command_ttl_seconds'=>30,'max_body_bytes'=>8192,'max_age_ms'=>10000,'request_retention_seconds'=>604800]];
    $command=['request_id'=>'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa','client_id'=>'empfang-1','extension'=>'201','route'=>'normal','member'=>false,'expected_revision'=>$state['routing_control']['revision'],'pbx_epoch'=>$state['pbx_epoch'],'expires_at'=>gmdate('c',(int)$now+30)];
    return [$dir,$c,$state,$caps,$command,$now,$overview];
}
function cleanControl(string $dir): void { foreach(glob($dir.'/*') as $f)unlink($f);rmdir($dir); }

test('Control: PHP validates every pinned schema fixture',function(){
    $fixtures=json_decode(file_get_contents(dirname(__DIR__,2).'/docs/telefonie-v1/fixtures.json'),true)['fixtures'];
    foreach($fixtures as $f)if(Contract::valid($f['schema'],$f['body'])!==$f['valid'])throw new RuntimeException($f['name']);
    eq(hash_file('sha256',dirname(__DIR__,2).'/resources/telephony-v1.schema.json'),hash_file('sha256',dirname(__DIR__,2).'/docs/telefonie-v1/schema.json'));
});
test('Control: current parts, transport age, stale state and partial failure are isolated',function(){
    [$dir,$c,$state,$caps,$command,$now,$overview]=controlEnv();$mono=100.;$mode='ok';
    $send=function($method,$path)use(&$mode,&$state,$caps){if($mode==='offline')return React\Promise\reject(new ControlError('upstream_unreachable'));return React\Promise\resolve(['status'=>200,'body'=>str_ends_with($path,'capabilities')?$caps:$state]);};
    $control=new Control($c,false,$send,fn()=>$now,function()use(&$mono){return $mono;});
    try {
        settled($control->refresh());$v=$control->view($overview['extensions'],$now,$overview['call_statistics']);eq(Contract::valid('Overview',$v),true);eq($v['live_counters']['waiting'],2);eq($v['routing_control']['available'],true);
        $mono+=10;$v=$control->view($overview['extensions'],$now,$overview['call_statistics']);eq($v['live_counters']['waiting'],null);eq($v['routing_control']['available'],false);
        settled($control->refresh());$state['routing_control']['revision']='bad';settled($control->refresh());$v=$control->view($overview['extensions'],$now,$overview['call_statistics']);eq($v['live_counters']['status'],'current');eq($v['routing_control']['available'],false);eq($v['extensions'][0]['state'],'idle');eq($v['call_statistics'],$overview['call_statistics']);eq(Contract::valid('Overview',$v),true);
        $state['pbx_id']='wrong';settled($control->refresh());$v=$control->view([],$now,[]);eq($v['live_counters']['status'],'unavailable');eq($v['capabilities']['live_counters'],true);
        $mode='offline';settled($control->refresh());eq($control->view([],null,[])['routing_control']['reason_code'],'source_disconnected');
    }finally{cleanControl($dir);}
});
test('Control: eine inaktive Nebenstelle aus der Fon-Anlage erscheint nicht als Arbeitsplatz',function(){
    [$dir,$config,$state,$caps,$command,$now]=controlEnv();
    $hidden=$state['extensions'][0]['id'];
    $config['telephony']['inactive_extensions']=[$hidden];
    $send=fn($method,$path)=>React\Promise\resolve(['status'=>200,'body'=>str_ends_with($path,'capabilities')?$caps:$state]);
    $control=new Control($config,false,$send,fn()=>$now);
    try {
        settled($control->refresh());
        $view=$control->view([],null,[]);
        eq($view['routing_control']['available'],true);
        eq(in_array($hidden,array_column($view['extensions'],'id'),true),false);
        failsCode(fn()=>$control->routing(),'not_supported');
    } finally {cleanControl($dir);}
});
test('Control: scoped app token cannot access bootstrap, FHIR, patient search, GDT or dialing',function(){
    [$dir,$c]=controlEnv();$c['app_access']=['enabled'=>true,'token_file'=>$dir.'/app.token','allowed_clients'=>['empfang-1'],'allowed_networks'=>['127.0.0.1/32']];$secret=str_repeat('a',64);file_put_contents($dir.'/app.token',$secret);chmod($dir.'/app.token',0600);
    $runtime=new Runtime($c,true);$api=new HttpApi($runtime);
    $req=function($path,$method='GET',$headers=[],$body='')use($api,$secret){return settled(React\Promise\resolve($api(new ServerRequest($method,'http://localhost:8766'.$path,['Authorization'=>'Bearer '.$secret]+$headers,$body,'1.1',['REMOTE_ADDR'=>'127.0.0.1']))));};
    try{
        $r=$req('/api/v1/telephony/overview');eq($r->getStatusCode(),200);$v=json_decode((string)$r->getBody(),true);eq(Contract::valid('Overview',$v),true);eq(isset($v['calls']),false);eq(isset($v['patient_directory']),false);
        foreach(['/api/v1/bootstrap','/api/v1/telephony','/api/v1/fhir/status','/api/v1/patients/search','/api/v1/patient-open','/api/v1/calls'] as $path)eq($req($path)->getStatusCode(),403);
        eq($req('/api/v1/extension-routing','POST',['Content-Type'=>'text/plain'])->getStatusCode(),404);
        eq($req('/api/v1/telephony/overview','GET',['Origin'=>'http://evil.example'])->getStatusCode(),403);
        file_put_contents($dir.'/app.token',str_repeat('b',64));eq($req('/api/v1/telephony/overview')->getStatusCode(),401);
    }finally{$runtime->stop();cleanControl($dir);}
});

test('Control: key modes, distinct secrets and private independent journal paths',function(){
    [$dir,$c]=controlEnv();
    try{
        $file=$dir.'/key';file_put_contents($file,str_repeat('a',64));chmod($file,0640);rejects(fn()=>Contract::secret($file));chmod($file,0600);eq(strlen(Contract::secret($file)),64);
        $c['telephony_control']['token_file']=$file;$c['app_access']['token_file']=$dir.'/second';file_put_contents($dir.'/second',str_repeat('a',64));chmod($dir.'/second',0600);$c['app_access']['enabled']=true;rejects(fn()=>Config::checkServiceKeys($c));
        $c['app_access']['enabled']=false;$c['telephony_control']['request_database']=$c['fhir']['database'];rejects(fn()=>Config::validate($c));
        $c['telephony_control']['request_database']=$dir.'/../requests.sqlite';rejects(fn()=>Config::validate($c));
        $foreign=$dir.'/foreign.sqlite';$db=new PDO('sqlite:'.$foreign);$db->exec('CREATE TABLE personal (value TEXT); INSERT INTO personal VALUES ("keep")');unset($db);$hash=hash_file('sha256',$foreign);rejects(fn()=>new RoutingJournal($foreign));eq(hash_file('sha256',$foreign),$hash);
    }finally{cleanControl($dir);}
});
test('Control: future response properties are discarded, never exposed',function(){
    $job=controlFixture('overview-current');$job['patient_name']='not-for-app';$job['extensions'][0]['patient']='private';$job['live_counters']['secret']='private';
    eq(Contract::valid('Overview',$job,true),true);$safe=Contract::project('Overview',$job);eq(isset($safe['patient_name']),false);eq(isset($safe['extensions'][0]['patient']),false);eq(isset($safe['live_counters']['secret']),false);
    $reply=['request'=>null,'error'=>(new ControlError('request_not_found'))->payload()];eq(Contract::project('CommandResponse',$reply),$reply);
});

test('Practice lookup works without phone but legacy GDT header cannot open a record',function(){
    [$dir,$c]=controlEnv();
    $base=$dir.'/app.token';
    $c['app_access']=array_replace($c['app_access'],['enabled'=>true,'token_file'=>$base,'allowed_clients'=>[],'allowed_networks'=>['127.0.0.1/32']]);
    $keys=['lookup'=>bin2hex(random_bytes(32)), 'workplace'=>bin2hex(random_bytes(32))];
    foreach ($keys as $role=>$key) {file_put_contents($base.'.'.$role,$key);chmod($base.'.'.$role,0600);}
    $api=new HttpApi(new Runtime($c,true));
    $req=static function(string $action,string $role,array $data)use($api,$keys){
        $r=settled(React\Promise\resolve($api(new ServerRequest('POST','http://localhost:8766/api/v1/practice/'.$action,
            ['Authorization'=>'Bearer '.$keys[$role],'Content-Type'=>'application/json',
             'X-Kienzlefon-User'=>str_repeat('a',64),'X-Kienzlefon-Pbx-Id'=>'test-pbx','X-Kienzlefon-GDT-Extension'=>'201'],json_encode($data),'1.1',['REMOTE_ADDR'=>'127.0.0.1']))));
        return [$r->getStatusCode(),json_decode((string)$r->getBody(),true)];
    };
    $uuid=static fn()=>sprintf('00000000-0000-4000-8000-%012x',random_int(1,PHP_INT_MAX>>20));
    $phone=['number'=>'03055501022']; $seat=['client_id'=>'empfang-1'];
    try {
        eq($req('dial','lookup',$seat+$phone)[0],401);
        eq($req('lookup','workplace',$phone)[0],401);
        eq($req('lookup','lookup',['abfrage'=>'namensfelder']),[200,['namensfelder'=>true]]);
        [$status,$matches]=$req('lookup','lookup',$phone);
        eq($status,200); eq($matches['status'],'ambiguous');
        eq(array_column($matches['treffer'],'patientennummer'),[90002,90003]);
        eq($matches['treffer'][0]['geburtsdatum'],'1977-08-03');
        eq($req('patient','workplace',$phone+['patient_number'=>90001,'request_id'=>$uuid()])[0],400);
        eq($req('patient','workplace',$phone+['patient_number'=>90003,'request_id'=>$uuid()])[0],400);
        eq($matches['namensfelder'],true);
        $caps=$req('capabilities','workplace',['abfrage'=>'telefonie'])[1];
        eq($caps['phone_selection'],'directory');
        eq($caps['desk_available'],false);
        eq($caps['gdt_mode'],'selected_extension');
        eq($caps['gdt_available'],false);
        eq($caps['gdt_reason_code'],'gdt_unassigned');
        foreach (['desk','dial','transfer','cancel','complete','select-phone'] as $action) {
            eq($req($action,'workplace',$seat+$phone)[0],503);
        }
    } finally {cleanControl($dir);}
});
