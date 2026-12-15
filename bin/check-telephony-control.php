#!/usr/bin/env php
<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use Kienzlefon\{Config,UnifiedControl,TelephonyControl};
use React\EventLoop\Loop;
$options=getopt('',['config:']);$ok=false;
try {
    $config=Config::load($options['config']??Config::defaultPath());
    Config::checkServiceKeys($config);
    if (!$config['telephony_control']['enabled']) { echo "Anlagensteuerung deaktiviert; keine Verbindung geprüft.\n"; exit(0); }
    if ($config['telephony_control']['mode'] === 'unified') {
        (new UnifiedControl($config,static function(){}))->verify()->then(static function ($status) use (&$ok) {
            if ($status['directory_mode']) {
                echo "Control v2 bestätigt. Freie Telefonwahl aus Fon, ",$status['phones']," Telefone. Telefonrechte ",
                    implode(', ',$status['phone_permissions']) ?: 'keine',". Rufgruppenkennungen ",$status['clients'],".\n";
            } else echo "Control v2 bestätigt. App-Telefonie nicht aktiviert. Rufgruppenkennungen ",$status['clients'],".\n";
            $ok = true;
        },static fn()=>fwrite(STDERR,"Control v2 nicht bestätigt. Ziel, Fingerabdruck, Anlagenstatus und Freigaben prüfen.\n"));
        Loop::run();
        exit($ok ? 0 : 1);
    }
    $control=new TelephonyControl($config);
    $checks = [$control->refresh()];
    if ($config['telephony_control']['routing_token_file'] !== '') {
        $checks[] = $control->workplaces()->then(static fn() => true, static function () {
            fwrite(STDERR, "Rufgruppenzugang oder Arbeitsplatzfreigabe nicht abrufbar.\n");
            return false;
        });
    }
    \React\Promise\all($checks)->then(function($results)use($control,&$ok){
        $ok=$control->connected();
        $v=$control->view([],null,[]);
        echo ($ok?'OK: ':'FEHLER: ')."Anlagen-Control-API / Identität / Vertrag.\n";
        echo 'Live-Zahlen: '.$v['live_counters']['status'].'; Rufgruppen: '.($v['routing_control']['available']?'aktuell':$v['routing_control']['reason_code'])."\n";
        $ok = $ok && !in_array(false, $results, true);
        Loop::stop();
    });
    Loop::run();
} catch(Throwable) { fwrite(STDERR,"Dienstkonfiguration, private Schlüsseldateien und Erreichbarkeit prüfen.\n"); }
exit($ok?0:1);
