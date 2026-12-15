<?php
declare(strict_types=1);
namespace Kienzlefon;
use React\Http\Browser;
use React\Socket\Connector;
use React\Promise\PromiseInterface;

final class ControlTransport
{
    private Browser $http;
    public function __construct(private array $config)
    {
        $options = ['timeout'=>2, 'tls'=>['verify_peer'=>true, 'verify_peer_name'=>true]];
        if (($config['mode'] ?? '') === 'unified') {
            self::validateEndpoint($config);
            if ($config['tls_fingerprint'] !== '') {
                // The exact DER certificate is the trust anchor, including for self-signed Fon certificates.
                $options['tls'] = ['verify_peer'=>false, 'verify_peer_name'=>false,
                    'peer_fingerprint'=>['sha256'=>$config['tls_fingerprint']],
                    'crypto_method'=>STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT];
            }
            $ip = $config['source_ip'];
            if ($ip !== '') $options['tcp'] = ['bindto'=>str_contains($ip, ':') ? "[$ip]:0" : "$ip:0"];
        }
        $this->http=(new Browser(new Connector($options)))
            ->withTimeout(5)->withFollowRedirects(false)->withRejectErrorResponse(false)->withResponseBuffer(2*1024*1024);
    }
    public static function privateAddress(string $address): bool
    {
        return filter_var($address,FILTER_VALIDATE_IP)
            && !str_starts_with(inet_pton($address),str_repeat("\0",10)."\xff\xff")
            && HttpApi::allowedAddress($address,
            ['127.0.0.0/8','::1/128','10.0.0.0/8','172.16.0.0/12','192.168.0.0/16','fc00::/7']);
    }

    public static function validateEndpoint(array $config): void
    {
        $url = $config['base_url'];
        $parts = parse_url($url);
        $host = trim($parts['host'] ?? '', '[]');
        $source = $config['source_ip'];
        $pin = $config['tls_fingerprint'];
        $loop = static fn(string $ip) => $ip === '::1' || str_starts_with($ip, '127.');
        if (!is_string($source) || !is_string($pin) || !filter_var($host, FILTER_VALIDATE_IP)
            || !preg_match('~^https?://(?:[0-9.]+|\[[0-9a-fA-F:]+\]):[1-9][0-9]{0,4}$~D', $url)
            || ($parts['port'] ?? 0) < 1024 || !self::privateAddress($host)
            || ($source !== '' && (!self::privateAddress($source) || $loop($source) !== $loop($host)
                || strlen(inet_pton($host)) !== strlen(inet_pton($source))))
            || ($parts['scheme'] === 'https' ? !preg_match('/^[0-9a-f]{64}$/D', $pin)
                : ($pin !== '' || !$loop($host) || ($source !== '' && !$loop($source))))) {
            throw new \InvalidArgumentException('Control benötigt eine IP mit Port und HTTPS mit SHA-256-Fingerabdruck. HTTP ist nur auf Loopback zulässig.');
        }
    }

    public function request(string $method,string $path,?array $body=null,array $headers=[]): PromiseInterface
    {
        $unified = ($this->config['mode'] ?? '') === 'unified';
        if ($unified && !str_starts_with($path, '/control/v2/')) throw new ControlError('not_supported');
        $auth = [];
        if (!$unified || $method !== 'POST' || $path !== '/control/v2/pair') {
            try { $auth = ['Authorization'=>'Bearer '.TelephonyContract::secret($this->config['token_file'])]; }
            catch (\Throwable) { return \React\Promise\reject(new ControlError('state_unavailable')); }
        }
        return $this->http->request($method,rtrim($this->config['base_url'],'/').$path,
            $auth + ['Accept'=>'application/json','X-Kienzlefon-Display'=>'1','Content-Type'=>'application/json'] + $headers,
            $body===null ? '' : json_encode($body,JSON_THROW_ON_ERROR))->then(static function($response) use ($path) {
                $status=$response->getStatusCode();
                if ($status>=300 && $status<400) throw new ControlError('state_unavailable');
                try {
                    $json = (string)$response->getBody();
                    if ($path === '/control/v2/routing/access' && $status === 200) {
                        // Numeric keys in a JSON object must not turn it into an authorization list.
                        $access = json_decode($json, false, 32, JSON_THROW_ON_ERROR);
                        if (!is_array($access->extensions ?? null) || !is_array($access->routing_control->groups ?? null)) {
                            throw new ControlError('state_unavailable');
                        }
                    }
                    $value = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
                } catch(\Throwable) { $value=null; }
                return ['status'=>$status,'body'=>$value];
            },static function(\Throwable $e) {
                throw new ControlError(str_contains(strtolower($e->getMessage()),'timed out') ? 'upstream_timeout' : 'upstream_unreachable');
            });
    }
}
