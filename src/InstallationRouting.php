<?php
declare(strict_types=1);
namespace Kienzlefon;

use React\Promise\PromiseInterface;

/** Control v2 routing is scoped to the paired installation, independently of phones and counters. */
final class InstallationRouting
{
    private const PREFIX = '/control/v2/routing/';
    private ?RoutingJournal $journal = null;

    public function __construct(
        private array $control,
        private \Closure $send,
        private \Closure $wall,
        private \Closure $mono
    ) {}

    private function journal(): RoutingJournal
    {
        return $this->journal ??= new RoutingJournal($this->control['request_database']);
    }

    private static function check(bool $valid): void
    {
        if (!$valid) throw new ControlError('state_unavailable');
    }

    /** Fetch a fresh grant even for historical results. Never use /plant/state as authorization. */
    public function access(): PromiseInterface
    {
        $start = ($this->mono)();
        return ($this->send)('GET', self::PREFIX.'access', null)->then(function ($response) use ($start) {
            if ($response['status'] !== 200) throw new ControlError(match ($response['status']) {
                401,403 => 'upstream_authentication_failed',
                404,405,501 => 'not_supported',
                default => 'state_unavailable',
            });
            $a = $response['body'];
            $r = $a['routing_control'] ?? null;
            $rows = $a['extensions'] ?? null;
            $now = ($this->wall)();
            $generated = TelephonyContract::timestamp($a['generated_at'] ?? null);
            self::check(($a['schema_version'] ?? null) === 2 && ($a['scope'] ?? null) === 'installation'
                && ($a['pbx_id'] ?? null) === $this->control['pbx_id']
                && ($a['installation_id'] ?? null) === $this->control['installation_id']
                && ($a['migration_required'] ?? null) === false
                && is_bool($a['granted'] ?? null) && is_bool($a['remote_enabled'] ?? null)
                && array_key_exists('reason_code', $a) && array_key_exists('pbx_epoch', $a)
                && $generated !== null && $generated <= $now + 5 && $generated > $now - 10
                && TelephonyContract::valid('RoutingControl', $r)
                && $r['pbx_epoch'] === $a['pbx_epoch'] && $r['enabled'] === $a['remote_enabled']
                && is_array($rows) && array_is_list($rows) && count($rows) <= 1000
                && ($a['granted'] || !$rows));
            $reason = !$a['granted'] ? 'routing_forbidden' : (!$a['remote_enabled'] ? 'global_disabled' : $r['reason_code']);
            self::check($a['reason_code'] === $reason);
            foreach ($rows as $row) {
                self::check(is_array($row) && count($row) === 2
                    && TelephonyContract::valid('ExtensionId', $row['id'] ?? null)
                    && TelephonyContract::valid('Routing', $row['routing'] ?? null));
            }
            self::check(TelephonyContract::routingSemantics($r, $rows));
            if ($r['available']) {
                $at = TelephonyContract::timestamp($r['as_of']);
                self::check($at !== null && $at <= $generated + 1 && $r['supported'] && $r['reason_code'] === null);
                $r['age_ms'] = (int)ceil(max($r['age_ms'] + 1000 * (($this->mono)() - $start), 1000 * ($now - $at)));
                self::check($r['age_ms'] >= 0 && $r['age_ms'] < $r['max_age_ms']);
            }
            return [
                'schema_version'=>2, 'scope'=>'installation', 'pbx_id'=>$a['pbx_id'], 'pbx_epoch'=>$a['pbx_epoch'],
                'generated_at'=>$a['generated_at'], 'granted'=>$a['granted'], 'remote_enabled'=>$a['remote_enabled'],
                'migration_required'=>false, 'reason_code'=>$reason, 'routing_control'=>$r, 'extensions'=>$rows,
            ];
        });
    }

    private static function authorize(array $access, array $intent, bool $write): void
    {
        if (!$access['granted']) throw new ControlError('routing_forbidden');
        if (!$access['remote_enabled']) throw new ControlError('global_disabled');
        $control = $access['routing_control'];
        if (!$control['available']) throw new ControlError('state_unavailable');
        $fail = static fn($code) => new ControlError($code, $control['revision'], $access['pbx_epoch']);
        $route = $intent['route'];
        $extension = array_column($access['extensions'], 'routing', 'id')[$intent['extension']] ?? null;
        if (!$extension) throw $fail('unknown_extension');
        $direction = $intent['member'] ? 'enable' : 'disable';
        $rights = $extension['permissions'][$route];
        // Last-member protection applies to a change, never to reading its result.
        if (!$rights['can_'.$direction]) {
            $reason = $rights[$direction.'_reason'];
            if ($write || $reason !== 'last_member') throw $fail($reason);
        }
        if ($write && !$intent['member'] && $extension[$route] === true
            && count(array_filter($access['extensions'], static fn($e) => $e['routing'][$route] === true)) <= 1) {
            throw $fail('last_member');
        }
    }

    private function stamp(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', (int)($this->wall)());
    }

    private static function result(array $job): array
    {
        return ['schema_version'=>2, 'request'=>$job, 'error'=>$job['error']];
    }

    public function submit(array $intent): PromiseInterface
    {
        if (count($intent) !== 3 || !TelephonyContract::valid('ExtensionId', $intent['extension'] ?? null)
            || !TelephonyContract::valid('Route', $intent['route'] ?? null) || !is_bool($intent['member'] ?? null)) {
            throw new ControlError('invalid_request');
        }
        return $this->access()->then(function ($access) use ($intent) {
            self::authorize($access, $intent, true);
            $command = $intent + [
                'request_id'=>CallContract::session(), 'expected_revision'=>$access['routing_control']['revision'],
                'pbx_epoch'=>$access['pbx_epoch'],
                'expires_at'=>gmdate('Y-m-d\TH:i:s\Z', (int)TelephonyContract::timestamp($access['generated_at']) + 30),
            ];
            $now = $this->stamp();
            $job = $command + ['state'=>'unknown','created_at'=>$now,'updated_at'=>$now,'applied_at'=>null,
                'result_revision'=>null,'changed'=>null,'error'=>(new ControlError('state_unknown'))->payload()];
            $journal = $this->journal();
            $journal->insert($command, $job, ($this->wall)(), $this->control['pbx_id'], $this->control['installation_id']);
            // One POST only. Keep the durable ID even if the PBX never acknowledges it.
            try {
                $post = ($this->send)('POST', self::PREFIX.'requests', $command);
            } catch (\Throwable) {
                return self::result($job);
            }
            return $post->then(function ($response) use ($command, $job) {
                return $this->receive($command, $job, $response, false);
            }, static fn() => self::result($job));
        });
    }

    public function get(string $id): PromiseInterface
    {
        if (!TelephonyContract::valid('UUID', $id)) throw new ControlError('invalid_request');
        return $this->access()->then(function ($access) use ($id) {
            if (!$access['granted']) throw new ControlError('routing_forbidden');
            $row = $this->journal()->get($id);
            if (!$row || $row['paired_pbx'] !== $this->control['pbx_id']
                || $row['installation_id'] !== $this->control['installation_id']) {
                throw new ControlError('request_not_found');
            }
            $command = $row['command'];
            $job = $row['job'];
            self::authorize($access, $command, false);
            if (RoutingJournal::terminal($job)) return self::result($job);
            return ($this->send)('GET', self::PREFIX.'requests/'.$id, null)->then(
                fn($response) => $this->receive($command, $job, $response, true)
            );
        });
    }

    private function receive(array $command, array $previous, array $response, bool $read): array
    {
        $body = $response['body'];
        $status = $response['status'];
        $job = $body['request'] ?? null;
        $error = $body['error'] ?? null;
        $unknown = static function () use ($previous, $read) {
            if ($read) throw new ControlError('state_unavailable');
            return self::result($previous);
        };
        if (($body['schema_version'] ?? null) !== 2 || !array_key_exists('request', $body) || !array_key_exists('error', $body)) return $unknown();
        if ($job === null) {
            $code = $error['code'] ?? null;
            if (!is_string($code) || ControlError::statusFor($code) !== $status) return $unknown();
            if ($read && $status === 404 && $code === 'request_not_found') {
                if (($this->wall)() <= TelephonyContract::timestamp($command['expires_at'])) return self::result($previous);
                $code = 'request_expired';
            } elseif (!in_array($status, [400,403,409,501], true)) return $unknown();
            elseif ($read) throw new ControlError($code);
            $job = $previous;
            $job['state'] = $code === 'request_expired' ? 'expired' : 'rejected';
            $job['updated_at'] = $this->stamp();
        } else {
            if (!is_array($job) || !TelephonyContract::routingJob($job) || $job['error'] !== $error) return $unknown();
            foreach ($command as $key=>$value) if ($job[$key] !== $value) return $unknown();
            $code = $error['code'] ?? null;
            $expected = match ($job['state']) {
                'applied'=>200, 'accepted','applying','unknown'=>202, default=>ControlError::statusFor($code),
            };
            if ($status !== ($read ? 200 : $expected) || ($job['result_revision'] !== null
                && explode(':', $job['result_revision'])[1] !== $command['pbx_epoch'])) return $unknown();
        }
        if ($code !== null) {
            $revision = $error['current_revision'] ?? null;
            $epoch = $error['current_pbx_epoch'] ?? null;
            $job['error'] = (new ControlError($code,
                TelephonyContract::valid('Revision',$revision) ? $revision : null,
                TelephonyContract::valid('UUID',$epoch) ? $epoch : null))->payload();
        }
        $this->journal()->update($job, ($this->wall)());
        return self::result($this->journal()->get($command['request_id'])['job']);
    }
}
