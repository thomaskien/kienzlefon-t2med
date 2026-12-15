<?php
declare(strict_types=1);
namespace Kienzlefon\Installer;

use Kienzlefon\{CallContract,Config,ControlError,ControlTransport,TelephonyContract,UnifiedControl};
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
require_once __DIR__.'/configure.php';

function waitFor(PromiseInterface $promise): mixed
{
    $result = $error = null;
    $promise->then(static function ($value) use (&$result) { $result = $value; },
        static function ($e) use (&$error) { $error = $e; });
    Loop::run();
    if ($error) throw $error;
    return $result;
}

function localAddresses(array $interfaces): array
{
    $addresses = [];
    foreach ($interfaces as $name=>$interface) {
        if (empty($interface['up'])) continue;
        foreach ($interface['unicast'] ?? [] as $address) {
            $ip = $address['address'] ?? '';
            if (ControlTransport::privateAddress($ip)) {
                $addresses[$ip] = $name;
            }
        }
    }
    return $addresses;
}

function chooseConnection(array $config): array
{
    $c = $config['telephony_control'];
    $existing = $c['mode'] === 'unified';
    $local = localAddresses(net_get_interfaces() ?: []);
    foreach ($local as $ip=>$name) fwrite(STDERR,"  $ip ($name)\n");
    [$host,$port] = appAddress($config);
    $prev = trim($host,'[]');
    $url = trim(parse_url($config['http']['public_url'],PHP_URL_HOST),'[]');
    $default = isset($local[$url]) && !$existing ? $url : $prev;
    $bind = prompt("Bind-IP der Middleware für die App (Port $port)",$default);
    if (!isset($local[$bind])) throw new ConfigurationError('Eine angezeigte lokale Bind-IP wählen.');
    $config['http']['listen'] = (str_contains($bind,':') ? "[$bind]" : $bind).":$port";
    if (!in_array($bind,$config['http']['allowed_hosts'],true)) $config['http']['allowed_hosts'][] = $bind;
    $c['mode'] = 'unified';
    $c['base_url'] = prompt('Kienzlefon-Ziel mit Protokoll, IP und Port',$existing ? $c['base_url'] : 'https://127.0.0.1:8767');
    $source = prompt('Lokale Quell-IP zu Fon oder auto',$c['source_ip'] ?: 'auto');
    if ($source !== 'auto' && !isset($local[$source])) throw new ConfigurationError('Lokale Quell-IP ist nicht verfügbar.');
    $c['source_ip'] = $source === 'auto' ? '' : $source;
    $c['tls_fingerprint'] = str_starts_with($c['base_url'],'https://')
        ? prompt('SHA-256-Zertifikatfingerabdruck aus dem Fon-Webadmin',$c['tls_fingerprint']) : '';
    ControlTransport::validateEndpoint($c);
    $config['telephony_control'] = $c;
    return $config;
}

function persistentToken(string $path): string
{
    // Keep the key across interrupted installs, including a lost /pair response.
    if (!file_exists($path) && !is_link($path)) {
        $old = umask(0077);
        try {
            $file = @fopen($path,'xb');
            if (!$file || fwrite($file,bin2hex(random_bytes(32))."\n") !== 65 || !fsync($file)) {
                throw new ConfigurationError('Privater Fon-Schlüssel konnte nicht gespeichert werden.');
            }
            fclose($file);
        } finally { umask($old); }
    }
    return TelephonyContract::secret($path);
}

function restrictByApp(array $config, array $policy): array
{
    $pbx = $policy['pbx_id'] ?? '';
    if ($pbx !== '') {
        $old = $config['telephony_control']['pbx_id'];
        if (!TelephonyContract::valid('PbxId',$pbx) || ($old !== '' && $old !== $pbx)) {
            throw new ConfigurationError('Abweichende Anlagenkennung in der App.');
        }
        $config['telephony_control']['pbx_id'] = $pbx;
    }
    return $config;
}

function prepareUnified(string $path, string $tokenPath, string $policyPath, bool $configure): void
{
    $config = Config::load($path);
    $previous = $config['telephony_control'];
    $old = $previous['mode'] === 'unified';
    if ($configure || !$old) $config = chooseConnection($config);
    if ($policyPath !== '') $config = restrictByApp($config,json_decode(file_get_contents($policyPath),true,16,JSON_THROW_ON_ERROR));
    $control = $config['telephony_control'];
    $control['enabled'] = true;
    $config['ami']['secret'] = '';
    if (!$old) $control['token_file'] = $tokenPath;
    if ($config['call_statistics']['enabled']) {
        $statsPbx = $config['call_statistics']['pbx_id'];
        if ($control['pbx_id'] !== '' && $control['pbx_id'] !== $statsPbx) throw new ConfigurationError('Anlagenkennung der Statistik abweichend.');
        $control['pbx_id'] = $statsPbx;
    }
    $transport = new ControlTransport($control);
    $known = is_file($control['token_file']);
    if ($old && $control['token_file'] !== $tokenPath) throw new ConfigurationError('Für diese Einrichtung den verwalteten Fon-Schlüssel verwenden.');
    $repair = $old && $configure;
    if ($old && !$known && (!$repair || !yesNoPrompt('Fon-Schlüssel fehlt. Mit einem neuen Einmalcode erneut koppeln',false))) {
        throw new ConfigurationError('Fon-Schlüssel fehlt. Freigabe und bisherigen Zugang auf der Anlage prüfen.');
    }
    $key = persistentToken($tokenPath);
    $read = static fn()=>waitFor($transport->request('GET','/control/v2/connection'));
    $response = $known ? $read() : ['status'=>401];
    $newPair = false;
    if ($response['status'] === 401 && (!$old || ($repair && (!$known || yesNoPrompt('Zugang ungültig. Mit ausdrücklicher neuer Fon-Freigabe erneut koppeln',false))))) {
        $control['installation_id'] = '';
        $newPair = true;
        $pair = ['phone_access'=>['mode'=>'directory']];
        fwrite(STDERR,"Fon-Webadmin → Übersicht → T2med · Control v2. Nach dem Speichern der Netzwerkbindung „Neue Middleware verbinden“ öffnen, App-Telefonie erlauben und „Einmalcode erzeugen“ wählen.\n");
        $code = prompt('Einmalcode aus Kienzlefon (10 Minuten gültig)','',true);
        if (!preg_match('/^[0-9a-f]{32}$/D',$code)) throw new ConfigurationError('Ungültiges Codeformat.');
        try {
            $response = waitFor($transport->request('POST','/control/v2/pair',$pair + [
                'code'=>$code,'token_sha256'=>hash('sha256',$key)]));
        } catch (ControlError) {
            $response = $read();
        } finally { unset($code); }
    }
    if ($repair && $response['status'] === 200 && $control['installation_id'] !== ''
        && ($response['body']['installation_id'] ?? '') !== $control['installation_id']
        && ($response['body']['pbx_id'] ?? '') === $control['pbx_id']
        && yesNoPrompt('Die Anlage meldet eine andere Installationskennung. Wiederaufnahme einer neuen Kopplung bestätigen',false)) {
        $control['installation_id'] = '';
    }
    $connection = UnifiedControl::connection($response,$control);
    $mode = $connection['phone_access']['mode'] ?? null;
    if ($newPair) {
        $connection = UnifiedControl::connection($read(),array_replace($control,
            array_intersect_key($connection,array_flip(['pbx_id','installation_id']))));
        $mode = $connection['phone_access']['mode'] ?? null;
        if ($mode !== 'directory' || !in_array('read',$connection['phone_access']['permissions'],true)) {
            throw new ConfigurationError('Telefonwahl nicht freigegeben. App-Telefonie und Leserecht in Fon prüfen.');
        }
    }
    $control['pbx_id'] = $config['call_statistics']['pbx_id'] = $connection['pbx_id'];
    $control['installation_id'] = $connection['installation_id'];
    $config['call_statistics']['enabled'] = in_array('statistics',$connection['permissions'],true);
    $config['telephony_control'] = $control;
    $config = Config::validate($config);
    fwrite(STDERR,"Kienzlefon ".$connection['pbx_id']." · Installation ".$connection['installation_id']."\n");
    fwrite(STDERR,"Freigaben ".implode(', ',$connection['permissions'])."\n");
    if ($mode === 'directory') {
        $rights = $connection['phone_access']['permissions'];
        fwrite(STDERR, $rights ? "Telefonwahl direkt aus Fon. Rechte ".implode(', ',$rights)."\n"
            : "App-Telefonie gesperrt. Freigabe und Leserecht in Fon prüfen.\n");
    } elseif ($mode === 'legacy' && $configure && in_array('read',$connection['phone_access']['permissions'],true)) {
        if (!touch(dirname($path).'/control-upgrade')) throw new ConfigurationError('Umstellung konnte nicht vorbereitet werden.');
    } else {
        fwrite(STDERR,"App-Telefonie gesperrt. In Kienzlefon unter T2med · Control v2 freigeben und die Umstellung im Middleware-Installer bestätigen.\n");
    }
    $status = waitFor((new UnifiedControl($config,static function(){}))->verify());
    if ($status['channels'] !== 0) throw new ConfigurationError('Gespräch oder Fax aktiv. Später erneut versuchen.',4);
    writeTables($path,$config,['http','ami','telephony_control','call_statistics','app_access']);
}

/** Run after sealing the verified local software. Fon activation cannot be rolled back locally. */
function activateDirectory(string $path): void
{
    $config = Config::load($path);
    $control = $config['telephony_control'];
    $transport = new ControlTransport($control);
    $read = static fn()=>UnifiedControl::connection(waitFor($transport->request('GET','/control/v2/connection')),$control);
    $connection = $read();
    $link = new UnifiedControl($config,static function(){});
    if (($connection['phone_access']['mode'] ?? '') !== 'directory') {
        $phone = waitFor($link->preview($connection));
        if (waitFor($link->occupancy($connection)) !== 0) throw new ConfigurationError('Anlage belegt. Umstellung später wiederholen.',4);
        fwrite(STDERR,"Leseprobe für $phone erfolgreich. Alle aktuellen und künftigen Telefone werden für die App freigegeben. Die App muss die freie Telefonwahl unterstützen. Rufgruppen und GDT bleiben getrennt.\n");
        if (!yesNoPrompt('Freie Telefonwahl für diese Installation jetzt dauerhaft aktivieren',false)) {
            fwrite(STDERR,"Dienstzugang bleibt erhalten. App-Telefonie bleibt gesperrt.\n");
            return;
        }
        if (waitFor($link->occupancy($connection)) !== 0) throw new ConfigurationError('Anlage belegt. Umstellung später wiederholen.',4);
        try {
            waitFor($transport->request('POST','/control/v2/connection',[
                'revision'=>$connection['revision'],'phone_access'=>['mode'=>'directory']]));
        } catch (ControlError) {
            // A lost response does not imply a failed switch. Never replay the POST.
        }
        $connection = $read();
    }
    if (($connection['phone_access']['mode'] ?? '') !== 'directory'
        || !in_array('read',$connection['phone_access']['permissions'],true)) {
        throw new ConfigurationError('Umstellung nicht bestätigt. Freigabe und Belegung in Fon prüfen, dann erneut konfigurieren.');
    }
    $verified = waitFor($link->verify());
    if (!$verified['directory_mode'] || !$verified['phones'] || !$verified['phone_permissions']) {
        throw new ConfigurationError('Telefonstatus nach der Umstellung nicht bestätigt.');
    }
    fwrite(STDERR,"Freie Telefonwahl bestätigt. ".$verified['phones']." Telefone verfügbar.\n");
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        if ($argv[1] === 'activate') activateDirectory($argv[2]);
        else prepareUnified($argv[2],$argv[3],$argv[4],$argv[5] === '1');
    } catch (ConfigurationError|\InvalidArgumentException $e) {
        fwrite(STDERR,$e->getMessage()."\n");
        exit(in_array($e->getCode(),[2,4],true) ? $e->getCode() : 3);
    } catch (\Throwable $e) {
        $reason = $e instanceof ControlError ? $e->reason : 'state_unavailable';
        fwrite(STDERR,"Control v2 nicht bestätigt ($reason). Adresse, Fingerabdruck, Code und Freigabe prüfen. Der Schlüssel bleibt für die Wiederaufnahme erhalten.\n");
        exit(3);
    }
}
