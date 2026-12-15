<?php
declare(strict_types=1);
namespace Kienzlefon;

use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;

final class HttpApi
{
    private string $token;
    public function __construct(private Runtime $runtime) { $this->token = bin2hex(random_bytes(32)); }
    public function __invoke(ServerRequestInterface $request): Response|PromiseInterface
    {
        $path=$request->getUri()->getPath();
        $controlPath=$path==='/api/v1/telephony/overview'||str_starts_with($path,'/api/v1/extension-routing');
        $service=$request->hasHeader('Authorization');
        try {
            $http = $this->runtime->config['http'];
            $host = trim(strtolower($request->getUri()->getHost()), '[]');
            if (!in_array($host, array_map(static fn($v) => trim(strtolower($v), '[]'), $http['allowed_hosts']), true)) {
                if (!$service && !$controlPath) return self::json(['error'=>'Diese Middleware-Adresse ist nicht freigegeben. Die Adresse des Aufrufs in T2med mit http.allowed_hosts abgleichen.'], 403);
                throw new ControlError('forbidden_origin');
            }
            $address = $request->getServerParams()['REMOTE_ADDR'] ?? '';
            if (!self::allowedAddress($address, $http['allowed_networks'])) throw new ControlError('forbidden_network');
            $origin = $request->getHeaderLine('Origin');
            if ($origin !== '') {
                $expected = $request->getUri()->getScheme() . '://' . $request->getUri()->getAuthority();
                if ($origin !== $expected && $origin !== rtrim($http['public_url'], '/')) throw new ControlError('forbidden_origin');
            }
            if (in_array($request->getHeaderLine('Sec-Fetch-Site'), ['cross-site'], true) && $request->getMethod() !== 'GET') throw new ControlError('forbidden_origin');
            $method = $request->getMethod(); $path = $request->getUri()->getPath();
            if (str_starts_with($path, '/api/v1/practice/')) {
                $result = PracticeApp::handle($this->runtime, $request);
                return \React\Promise\resolve($result)->then(self::json(...), self::controlFailure(...));
            }
            $allowedClients=null;
            if ($service) {
                $app=$this->runtime->config['app_access'];
                if (!$app['enabled']) throw new ControlError('unauthenticated');
                try { $secret=TelephonyContract::secret($app['token_file']); } catch(\Throwable) { throw new ControlError('unauthenticated'); }
                if (!hash_equals('Bearer '.$secret,$request->getHeaderLine('Authorization'))) throw new ControlError('unauthenticated');
                if (!self::allowedAddress($address,$app['allowed_networks'])) throw new ControlError('forbidden_network');
                // A scoped service credential never falls through into the legacy API.
                if (!$controlPath) throw new ControlError('client_forbidden');
                $allowedClients=$app['allowed_clients'];
            }
            if ($controlPath) {
                return $this->control($request,$allowedClients,$service);
            }
            if ($method === 'GET' && $path === '/api/v1/bootstrap') {
                $clients = [];
                foreach ($this->runtime->config['clients'] as $id => $client) {
                    if ($this->runtime->protectedTelephony()) continue;
                    $clients[] = ['id'=>(string)$id,'label'=>$client['label'],'extension'=>$client['extension']];
                }
                return self::json(['token'=>$this->token,'clients'=>$clients,'demo'=>$this->runtime->demo,'version'=>Version::CURRENT,'author'=>Version::AUTHOR]
                    + ($this->runtime->protectedTelephony() ? ['call_control_version'=>2] : []));
            }
            if ($method === 'GET' && $path === '/api/v1/telephony') {
                return self::json($this->runtime->webView());
            }
            if ($method === 'GET' && $path === '/api/v1/fhir/status') return self::json($this->runtime->directoryStatus());
            if ($method === 'GET' && $path === '/healthz') return self::json(['status'=>'ok','demo'=>$this->runtime->demo,'version'=>Version::CURRENT]);
            if ($method === 'POST') {
                if (!hash_equals($this->token, $request->getHeaderLine('X-Kienzlefon-Token'))) return self::json(['error'=>'Sitzung abgelaufen. Seite neu laden.'], 403);
                if (strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0])) !== 'application/json') return self::json(['error'=>'JSON erforderlich.'], 415);
                $body = (string)$request->getBody();
                if (strlen($body) > ($path === '/api/v1/fhir/import' ? 16384 : 8192)) return self::json(['error'=>'Anfrage zu groß.'], 413);
                $input = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
                if (!is_array($input) || array_is_list($input)) throw new \InvalidArgumentException('JSON-Objekt erforderlich.');
                if ($this->runtime->protectedTelephony() && preg_match('~^/api/v1/(calls|transfers|patient-open)(/|$)~', $path)) throw new ControlError('client_forbidden');
                if ($path === '/api/v1/fhir/import') return self::json($this->runtime->importPatients($input), 202);
                if ($path === '/api/v1/patients/search') {
                    if (!is_string($input['query'] ?? null)) throw new \InvalidArgumentException('Suchtext fehlt.');
                    return $this->runtime->searchPatients($input['query'])->then(static function ($result) { $result['patients'] = Patients::publicPatients($result['patients']); unset($result['name']); return self::json($result); }, self::failure(...));
                }
                if ($path === '/api/v1/lookup') {
                    if (!is_string($input['number'] ?? null)) throw new \InvalidArgumentException('Rufnummer fehlt.');
                    return $this->runtime->lookup($input['number'])->then(static function ($result) { $result['patients'] = Patients::publicPatients($result['patients']); unset($result['name']); return self::json($result); }, self::failure(...));
                }
                if ($path === '/api/v1/patient-open') return self::json($this->runtime->openPatient($input));
                if ($path === '/api/v1/calls') return $this->runtime->originate($input)->then(static fn($call) => self::json($call, 202), self::failure(...));
                if ($path === '/api/v1/calls/cleanup') return self::json($this->runtime->cleanupCalls($input));
                if (preg_match('~^/api/v1/calls/([a-fA-F0-9-]{36})/(retry|dismiss)$~D', $path, $match)) {
                    if ($match[2] === 'dismiss') return self::json($this->runtime->dismissCall($match[1], $input));
                    return $this->runtime->retryCall($match[1], $input)->then(static fn($call) => self::json($call, 202), self::failure(...));
                }
                if ($path === '/api/v1/transfers') return $this->runtime->transfer($input)->then(static fn($job) => self::json($job, 202), self::failure(...));
                if (preg_match('~^/api/v1/transfers/([a-fA-F0-9-]{36})/(cancel|complete)$~D',$path,$match)) return $this->runtime->transferControl($match[1],$match[2],$input)->then(static fn($job) => self::json($job,202),self::failure(...));
                return self::json(['error'=>'Endpunkt nicht gefunden.'], 404);
            }
            if ($method !== 'GET' && $method !== 'HEAD') return self::json(['error'=>'Methode nicht erlaubt.'], 405);
            $assets = ['/' => ['index.html','text/html; charset=utf-8'], '/patient-oeffnen'=>['index.html','text/html; charset=utf-8'], '/waehlen'=>['index.html','text/html; charset=utf-8'], '/app.js'=>['app.js','application/javascript; charset=utf-8'], '/style.css'=>['style.css','text/css; charset=utf-8'], '/favicon.svg'=>['favicon.svg','image/svg+xml']];
            $assets += ['/telefonverzeichnis-aktualisieren'=>['fhir.html','text/html; charset=utf-8'], '/telefonverzeichnis-aktualisieren.php'=>['fhir.html','text/html; charset=utf-8'], '/fhir.js'=>['fhir.js','application/javascript; charset=utf-8'], '/fhir.css'=>['fhir.css','text/css; charset=utf-8']];
            if (!isset($assets[$path])) return self::json(['error'=>'Seite nicht gefunden.'], 404);
            [$file,$type] = $assets[$path];
            return new Response(200, self::headers() + ['Content-Type'=>$type], $method === 'HEAD' ? '' : file_get_contents(dirname(__DIR__) . '/public/' . $file));
        } catch (\Throwable $e) {
            if ($controlPath || $service || str_starts_with($path, '/api/v1/practice/')) return self::controlFailure($e);
            if ($e instanceof ControlError) return self::json(['error'=>$e->getMessage()],$e->getCode());
            return self::failure($e);
        }
    }
    private function control(ServerRequestInterface $request,?array $clients,bool $service): Response|PromiseInterface
    {
        $business=false;
        try {
            $path=$request->getUri()->getPath();$method=$request->getMethod();
            if ($path==='/api/v1/telephony/overview') {
                if ($method!=='GET') throw new ControlError('method_not_allowed');
                return self::json($this->runtime->overview($request->getHeaderLine('X-Kienzlefon-Display') === '1'));
            }
            if ($path === '/api/v1/extension-routing/workplaces') {
                if (!$service) throw new ControlError('unauthenticated');
                if ($method !== 'GET') throw new ControlError('method_not_allowed');
                return $this->runtime->routingWorkplaces()->then(self::json(...), self::controlFailure(...));
            }
            if (!$service && $this->runtime->protectedTelephony()) throw new ControlError('client_forbidden');
            return $this->controlBound($request,$clients,$service);
        } catch (\Throwable $e) { return self::controlFailure($e); }
    }

    private function controlBound(ServerRequestInterface $request, ?array $clients, bool $service): Response|PromiseInterface
    {
        $business = false;
        try {
            $path = $request->getUri()->getPath();
            $method = $request->getMethod();
            $unified = ($this->runtime->config['telephony_control']['mode'] ?? '') === 'unified';
            $paired = $service && ($unified || ($this->runtime->config['telephony_control']['routing_token_file'] ?? '') !== '');
            if ($service && !$paired) {
                $clients = array_values(array_filter($clients, fn($id) => isset($this->runtime->config['clients'][$id])));
            }
            if (preg_match('~^/api/v1/extension-routing/requests/([^/]+)$~D',$path,$m)) {
                if ($method!=='GET') throw new ControlError('method_not_allowed');
                $business=true;
                if ($paired) {
                    return $this->withWorkplace($request, null,
                        fn($client, $pbx) => self::json($this->runtime->routingGet($m[1], [$client], $pbx)));
                }
                return self::json($this->runtime->routingGet($m[1],$clients));
            }
            if ($path!=='/api/v1/extension-routing') throw new ControlError('not_found');
            if ($method!=='POST') throw new ControlError('method_not_allowed');
            if (!$service && !hash_equals($this->token,$request->getHeaderLine('X-Kienzlefon-Token'))) throw new ControlError('csrf_failed');
            if (strtolower(trim(explode(';',$request->getHeaderLine('Content-Type'))[0]))!=='application/json') throw new ControlError('json_required');
            $body=(string)$request->getBody();if(strlen($body)>8192)throw new ControlError('payload_too_large');
            try { $input=json_decode($body,true,16,JSON_THROW_ON_ERROR); } catch(\Throwable) { throw new ControlError('invalid_request'); }
            if (!is_array($input)||array_is_list($input)) throw new ControlError('invalid_request');
            $business=true;
            $submit = fn($scope, $pbx) => $this->runtime->routingSubmit($input, $scope, $pbx)->then(static function($result){
                $state=$result['request']['state'];
                $status=$state==='applied'?200:(in_array($state,['accepted','applying','unknown'],true)?202:ControlError::statusFor($result['error']['code']));
                return self::json($result,$status);
            },static fn($e)=>self::controlFailure($e,true));
            if ($paired) {
                $command = TelephonyContract::command($input);
                return $this->withWorkplace($request, $command['client_id'], fn($client, $pbx) => $submit([$client], $pbx));
            }
            return $submit($clients, null);
        } catch(\Throwable $e) { return self::controlFailure($e,$business); }
    }
    /** Only called after authenticating the practice App server. It attests its server-side session. */
    private function withWorkplace(ServerRequestInterface $request, ?string $commandClient, callable $run): PromiseInterface
    {
        $client = $request->getHeaderLine('X-Kienzlefon-Workplace');
        $pbx = $request->getHeaderLine('X-Kienzlefon-Pbx-Id');
        if ($pbx !== $this->runtime->config['telephony_control']['pbx_id'] || !TelephonyContract::valid('ClientId', $client)
            || ($commandClient !== null && $client !== $commandClient)) throw new ControlError('client_forbidden');
        return $this->runtime->routingWorkplaces()->then(static function ($scope) use ($client, $pbx, $run) {
            if (!$scope['remote_enabled']) throw new ControlError('global_disabled');
            if ($scope['mode'] === 'selected' && !in_array($client, $scope['client_ids'], true)) throw new ControlError('client_forbidden');
            return $run($client, $pbx);
        })->then(null, static fn($e) => self::controlFailure($e, true));
    }
    private static function controlFailure(\Throwable $e,bool $command=false): Response
    {
        if (!$e instanceof ControlError) $e=new ControlError($e instanceof \InvalidArgumentException?'invalid_request':'state_unavailable');
        return self::json(($command?['request'=>null]:[])+['error'=>$e->payload()],$e->getCode());
    }
    public static function allowedAddress(string $address, array $networks): bool
    {
        $ip = @inet_pton($address);
        if ($ip === false) return false;
        if (strlen($ip) === 16 && substr($ip, 0, 12) === str_repeat("\0", 10) . "\xff\xff") $ip = substr($ip, 12);
        foreach ($networks as $network) {
            [$base,$bits] = explode('/', $network); $raw = @inet_pton($base); $bits = (int)$bits;
            if ($raw === false || strlen($raw) !== strlen($ip)) continue;
            $bytes = intdiv($bits, 8); $remaining = $bits % 8;
            if (substr($raw, 0, $bytes) !== substr($ip, 0, $bytes)) continue;
            if (!$remaining || ((ord($raw[$bytes]) ^ ord($ip[$bytes])) & (255 << (8 - $remaining))) === 0) return true;
        }
        return false;
    }
    private static function failure(\Throwable $e): Response
    {
        if ($e instanceof ControlError) return self::controlFailure($e);
        $validation = $e instanceof \InvalidArgumentException || $e instanceof \JsonException || $e instanceof \TypeError;
        $message = $e instanceof \TypeError ? 'Ungültige Eingabedaten.' : ($e instanceof \JsonException ? 'Ungültiges JSON.' : $e->getMessage());
        return self::json(['error'=>$message], $validation ? 400 : 503);
    }
    private static function headers(): array
    {
        return ['Cache-Control'=>'no-store','X-Content-Type-Options'=>'nosniff','Referrer-Policy'=>'no-referrer','X-Frame-Options'=>'DENY','Content-Security-Policy'=>"default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'"];
    }
    private static function json(array $body, int $status = 200): Response
    {
        return new Response($status, self::headers() + ['Content-Type'=>'application/json; charset=utf-8'], json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }
}
