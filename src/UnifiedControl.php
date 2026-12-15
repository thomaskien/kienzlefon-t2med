<?php
declare(strict_types=1);
namespace Kienzlefon;

use React\Promise\PromiseInterface;
use function React\Promise\{all,resolve};

/** One Fon installation. Local policy is a ceiling, never a source of PBX permissions. */
final class UnifiedControl
{
    private \Closure $send;
    private array $control;
    private ?float $at = null;
    private array $permissions = [];
    private array $rows = [];
    private bool $directoryMode = false;
    private array $instances = [];
    private array $phoneRights = [];
    private ?array $statistics = null;
    private ?string $revision = null;
    private ?string $epoch = null;
    private bool $reading = false;
    private int $generation = 0;

    public function __construct(private array $config, private \Closure $changed, ?callable $transport = null)
    {
        $this->control = $config['telephony_control'];
        CallContract::check($this->control['mode'] === 'unified');
        $this->send = \Closure::fromCallable($transport ?? (new ControlTransport($this->control))->request(...));
    }

    public static function connection(array $response, array $control): array
    {
        $b = $response['body'] ?? null;
        if (in_array($response['status'], [401,403], true)) throw new ControlError('upstream_authentication_failed');
        if ($response['status'] === 409) throw new ControlError('revision_conflict');
        CallContract::check($response['status'] === 200 && ($b['schema_version'] ?? null) === 2
            && TelephonyContract::valid('PbxId', $b['pbx_id'] ?? null)
            && CallContract::uuid($b['installation_id'] ?? null, true)
            && is_string($b['revision'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $b['revision'])
            && is_bool($b['available'] ?? null) && (!$b['available'] || CallContract::uuid($b['pbx_epoch'] ?? null)));
        foreach (['pbx_id','installation_id'] as $key) {
            if ($control[$key] !== '' && $control[$key] !== $b[$key]) throw new ControlError('pbx_mismatch');
        }
        CallContract::check(is_array($b['permissions'] ?? null) && array_is_list($b['permissions']));
        foreach ($b['permissions'] as $right) CallContract::check(in_array($right, ['read','dial','transfer','routing','statistics','live','directory'],true));
        if (array_key_exists('phone_access',$b)) {
            $access = $b['phone_access'];
            $rights = $access['permissions'] ?? null;
            CallContract::check(in_array($access['mode'] ?? null,['legacy','directory'],true)
                && is_array($rights) && array_is_list($rights) && count($rights) === count(array_unique($rights))
                && (!$rights || in_array('read',$rights,true))
                && !array_diff($rights, ['read','dial','transfer']) && !array_diff($rights, $b['permissions']));
        }
        unset($b['clients'], $b['pending']);
        return $b;
    }

    private function read(string $path, array $connection, array $headers = []): PromiseInterface
    {
        return ($this->send)('GET','/control/v2/'.$path,null,$headers)->then(static function ($r) use ($connection) {
            $b = $r['body'];
            CallContract::check($r['status'] === 200 && ($b['schema_version'] ?? null) === 2
                && ($b['pbx_id'] ?? null) === $connection['pbx_id'] && ($b['pbx_epoch'] ?? null) === $connection['pbx_epoch']);
            return $b;
        });
    }

    private static function parseDirectory(array $c, array $directory, bool $active, bool $probe = false): array
    {
        CallContract::check(($directory['available'] ?? false) === true && ($directory['probe_only'] ?? false) === $probe
            && ($directory['revision'] ?? null) === $c['revision'] && is_array($directory['extensions'] ?? null)
            && array_is_list($directory['extensions']));
        $rows = $instances = [];
        foreach ($directory['extensions'] as $item) {
            $id = $item[$active ? 'extension' : 'id'] ?? null;
            CallContract::check(is_string($id) && preg_match('/^[0-9]{1,12}$/D', $id) && !isset($rows[$id])
                && is_string($item['label'] ?? null) && mb_strlen($item['label']) <= 128
                && !preg_match('/[\x00-\x1f\x7f]/', $item['label'])
                && !array_diff(array_keys($item), $active ? ['extension','label','state','instance_id'] : ['id','label','state'])
                && in_array($item['state'] ?? null, ['idle','busy','ringing','unknown','offline','dialing'], true));
            if ($active) {
                CallContract::check(CallContract::digest($item['instance_id'] ?? null));
                $instances[$id] = $item['instance_id'];
            }
            $rows[$id] = ['id'=>$id,'label'=>$item['label'],'state'=>$item['state'] === 'dialing' ? 'busy' : $item['state']];
        }
        return [$rows,$instances];
    }

    private function accept(array $c, ?array $directory): void
    {
        $active = ($c['phone_access']['mode'] ?? '') === 'directory';
        CallContract::check(!$this->directoryMode || $active);
        [$rows,$instances] = $directory === null ? [[],[]] : self::parseDirectory($c,$directory,$active);
        $rightsForPhones = $active && $directory !== null ? $c['phone_access']['permissions'] : [];
        if ($this->revision !== $c['revision'] || $this->epoch !== $c['pbx_epoch']
            || $instances !== $this->instances || $rightsForPhones !== $this->phoneRights || !$this->current()) {
            $this->invalidate();
        }
        $this->directoryMode = $active;
        $this->instances = $instances;
        $this->phoneRights = $rightsForPhones;
        $this->permissions = $c['permissions'];
        $this->rows = array_values($rows);
        $this->epoch = $c['pbx_epoch'];
        $this->revision = $c['revision'];
        $this->at = microtime(true);
    }

    private function invalidate(): void
    {
        ++$this->generation;
        $this->permissions = $this->rows = $this->instances = $this->phoneRights = [];
        $this->statistics = $this->at = $this->revision = $this->epoch = null;
        ($this->changed)();
    }

    public function poll(): PromiseInterface
    {
        if ($this->reading) return resolve(null);
        $this->reading = true;
        return ($this->send)('GET','/control/v2/connection',null)->then(function ($response) {
            $c = self::connection($response,$this->control);
            CallContract::check($c['available']);
            if ($c['revision'] !== $this->revision || $c['pbx_epoch'] !== $this->epoch) $this->invalidate();
            // An installation with only routing rights has no phone directory to probe.
            $directory = in_array('directory',$c['permissions'],true) ? $this->read('directory',$c) : resolve(null);
            return $directory->then(function ($directory) use ($c) {
                $this->accept($c,$directory);
                if (!in_array('statistics',$c['permissions'],true)) {
                    $this->statistics = null;
                    return $c;
                }
                // Independent full-day snapshot. Never add counts across reconnects.
                return $this->read('statistics',$c)->then(function ($b) {
                    $data = $b['call_statistics'] ?? null;
                    CallContract::check(TelephonyContract::valid('Statistics',$data,true));
                    $this->statistics = TelephonyContract::project('Statistics',$data);
                })->then(fn()=>$c, function () use ($c) { $this->statistics = null; return $c; });
            });
        })->then(function ($c) { $this->reading = false; return $c; }, function () {
            $this->reading = false;
            $this->invalidate();
            return null;
        });
    }

    public function permits(string $right, ?string $epoch = null): bool
    {
        return $this->current() && ($epoch === null || $epoch === $this->epoch) && in_array($right,$this->permissions,true);
    }
    public function phoneRights(): array { return $this->available() ? $this->phoneRights : []; }

    public function instance(string $extension): string
    {
        if (!$this->available()) throw new ControlError('state_unavailable');
        if (!$this->directoryMode || !in_array('read',$this->phoneRights,true)) throw new ControlError('phone_forbidden');
        return $this->instances[$extension] ?? throw new ControlError('phone_removed');
    }

    public function phone(string $extension, string $session, ?\Closure $selected = null): CallDesk
    {
        $instance = $this->instance($extension);
        CallContract::check(CallContract::uuid($session,true));
        $generation = $this->generation;
        $config = $this->config;
        $config['telephony_control']['binding'] = [
            'permissions'=>$this->phoneRights, 'revision'=>$this->revision, 'pbx_epoch'=>$this->epoch,
            'extension'=>$extension, 'instance'=>$instance, 'instances'=>$this->instances, 'session'=>$session,
            'current'=>fn()=> $this->available() && $generation === $this->generation && (!$selected || $selected()),
            'refresh'=>function () use ($generation) {
                if ($generation === $this->generation) {
                    $this->invalidate();
                    $this->poll();
                }
            },
        ];
        // The journal owner is internal and cannot collide with a legacy client ID.
        $owner = '@'.hash('sha256', $this->control['installation_id'].$instance.$session.$this->epoch);
        return new CallDesk($config,$owner,$this->send);
    }

    /** Read-only preview before explicit activation of a pending service connection. */
    public function preview(array $c): PromiseInterface
    {
        CallContract::check($c['available'] && ($c['phone_access']['mode'] ?? '') === 'legacy'
            && in_array('read',$c['phone_access']['permissions'],true));
        $headers = ['X-Kienzlefon-Phone-Mode'=>'directory'];
        return $this->read('directory',$c,$headers)->then(function ($body) use ($headers,$c) {
            [$rows,$instances] = self::parseDirectory($c,$body,true,true);
            CallContract::check($rows !== []);
            $ext = (string)array_key_first($rows);
            $headers += ['X-Kienzlefon-Session'=>CallContract::session(),'X-Kienzlefon-Instance'=>$instances[$ext]];
            return $this->read("state?extension=$ext",$c,$headers)->then(function ($b) use ($instances,$ext,$c) {
                CallContract::check(($b['probe_only'] ?? false) === true && ($b['available'] ?? false) === true
                    && ($b['revision'] ?? null) === $c['revision'] && ($b['calls'] ?? null) === []
                    && ($b['extension'] ?? null) === $ext && ($b['instance_id'] ?? null) === $instances[$ext]);
                CallContract::extensions($b,$ext,$instances);
                foreach ($b['extensions'] as $entry) {
                    CallContract::check(!$entry['dial'] && !$entry['transfer_target'] && !$entry['click_to_dial_source']);
                }
                return $ext;
            });
        });
    }
    public function available(): bool { return $this->permits('directory'); }
    private function current(): bool { return $this->at !== null && microtime(true)-$this->at < 10; }
    public function directory(): array { return $this->available() ? [$this->rows,$this->at] : [[],null]; }
    public function stop(): void { $this->invalidate(); }
    public function statistics(): ?array
    {
        $today = $this->statistics['today'] ?? null;
        $date = (new \DateTimeImmutable('now',new \DateTimeZone('Europe/Berlin')))->format('Y-m-d');
        return $this->permits('statistics') && ($today['date'] ?? null) === $date
            && abs(time() - (TelephonyContract::timestamp($today['as_of'] ?? null) ?? 0)) <= 30 ? $this->statistics : null;
    }
    public function occupancy(?array $expected = null): PromiseInterface
    {
        return ($this->send)('GET','/control/v2/connection',null)->then(function ($response) use ($expected) {
            $c = self::connection($response,$this->control);
            CallContract::check($c['available']);
            if ($expected !== null) CallContract::check($expected['revision'] === $c['revision'] && $expected['pbx_epoch'] === $c['pbx_epoch']);
            return $this->read('occupancy',$c)->then(static function ($b) {
                $n = $b['active_channels'] ?? null;
                CallContract::check(($b['available'] ?? null) === true && is_int($n) && $n >= 0
                    && ($b['busy'] ?? null) === ($n > 0));
                return $n;
            });
        });
    }

    public function verify(): PromiseInterface
    {
        return $this->poll()->then(function ($c) {
            CallContract::check($c !== null && $this->current());
            $plant = new TelephonyControl($this->config,false,$this->send);
            $checks = [];
            if (in_array('live',$c['permissions'],true)) {
                $checks[] = $plant->refresh()->then(fn()=>CallContract::check($plant->verifiedFor($c['pbx_epoch'])));
            }
            // Routing is optional. A mixed installation can still use calls and counters.
            $routing = 'routing_forbidden';
            if (in_array('routing',$c['permissions'],true)) {
                $checks[] = $plant->routing()->access()->then(
                    static function ($access) use (&$routing, $c) {
                        $routing = $access['pbx_epoch'] !== $c['pbx_epoch'] ? 'pbx_restarted'
                            : ($access['reason_code'] ?? ($access['routing_control']['available'] ? 'available' : 'state_unavailable'));
                    },
                    static function () use (&$routing) { $routing = 'state_unavailable'; }
                );
            }
            if (in_array('statistics',$c['permissions'],true)) CallContract::check($this->statistics() !== null);
            // Keep the number of simultaneous TLS handshakes bounded on small PBX hosts.
            $ready = all($checks);
            if ($this->directoryMode && $this->phoneRights && $this->instances) {
                $ready = $ready->then(fn()=> $this->phone((string)array_key_first($this->instances),CallContract::session())
                    ->snapshot()->then(fn($desk)=>CallContract::check($desk['available'] === true)));
            }
            return $ready->then(fn()=>$this->occupancy($c))->then(function ($channels) use ($c, &$routing) {
                return ['channels'=>$channels,'routing'=>$routing,'permissions'=>$c['permissions'],
                    'phones'=>count($this->instances),'directory_mode'=>$this->directoryMode,
                    'phone_permissions'=>$this->phoneRights];
            });
        });
    }
}
