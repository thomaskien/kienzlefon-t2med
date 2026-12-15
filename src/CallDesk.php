<?php
declare(strict_types=1);
namespace Kienzlefon;

use React\Promise\PromiseInterface;
use function React\Promise\all;
use function React\Promise\resolve;

/** One confirmed selection with its own event cursor and journal. */
final class CallDesk
{
    private ?array $cursor = null;
    private ?PromiseInterface $reading = null;
    private array $history = [];
    private array $completedTransfers = [];
    private array $inFlight = [];
    private string $pbx;
    private string $extension;
    private \Closure $send;
    private array $settings;
    private ?RoutingJournal $journal = null;

    public function __construct(array $config, private string $owner, ?callable $transport = null)
    {
        $this->settings = $config['telephony_control'];
        $this->pbx = $this->settings['pbx_id'];
        $binding = $this->settings['binding'] ?? [];
        CallContract::check($this->settings['mode'] === 'unified' && CallContract::uuid($binding['session'] ?? null,true)
            && CallContract::digest($binding['instance'] ?? null) && in_array('read',$binding['permissions'] ?? [],true));
        $this->extension = $binding['extension'];
        $settings = $this->settings;
        $this->send = \Closure::fromCallable($transport ?? (new ControlTransport($settings))->request(...));
    }

    private function journal(): RoutingJournal
    {
        try { return $this->journal ??= new RoutingJournal($this->settings['request_database']); }
        catch (\Throwable) { throw new ControlError('state_unavailable'); }
    }

    private function api(string $path, ?array $command = null, array $query = []): PromiseInterface
    {
        $binding = $this->settings['binding'];
        if (!$binding['current']()) throw new ControlError('state_unavailable');
        $url = '/control/v2/' . $path;
        if ($command === null) $url .= '?' . http_build_query(['extension'=>$this->extension] + $query);
        $headers = ['X-Kienzlefon-Session'=>$binding['session'],'X-Kienzlefon-Instance'=>$binding['instance']];
        if ($command !== null) $headers['X-Kienzlefon-Revision'] = $binding['revision'];
        return ($this->send)($command === null ? 'GET' : 'POST', $url, $command, $headers)->then(function ($r) use ($command,$binding) {
            $b = $r['body'];
            if ($r['status'] !== ($command === null ? 200 : 202)) {
                $code = $b['error']['code'] ?? '';
                if (in_array($r['status'],[401,403],true) || $code === 'revision_conflict') {
                    $binding['refresh']();
                }
                if ($r['status'] === 403) throw new ControlError('phone_forbidden');
                if (in_array($code, ['invalid_cursor','invalid_target','invalid_request','extension_busy',
                    'revision_conflict','call_conflict','request_id_conflict','request_not_found','unknown_call','not_found'], true)
                    && ControlError::statusFor($code) === $r['status']) throw new ControlError($code);
                throw new ControlError(in_array($r['status'], [401,403], true) ? 'upstream_authentication_failed' : 'state_unavailable');
            }
            CallContract::check(($b['schema_version'] ?? null) === 2 && ($b['pbx_id'] ?? null) === $this->pbx);
            if (($b['revision'] ?? null) !== $binding['revision'] || ($b['pbx_epoch'] ?? null) !== $binding['pbx_epoch']) {
                $binding['refresh']();
                throw new ControlError($command === null ? 'revision_conflict' : 'state_unavailable');
            }
            CallContract::check($binding['current']() && !isset($b['probe_only'])
                && ($b['extension'] ?? null) === $this->extension && ($b['instance_id'] ?? null) === $binding['instance']);
            if ($command === null) {
                CallContract::check(is_bool($b['available'] ?? null) && is_int($b['event_seq'] ?? null) && $b['event_seq'] >= 0);
                if (!$b['available']) return $b;
            }
            CallContract::check(CallContract::uuid($b['pbx_epoch'] ?? null));
            return $b;
        });
    }

    private function events(): PromiseInterface
    {
        if (!$this->cursor) return resolve([]);
        $cursor = $this->cursor;
        return $this->api('events', null, $cursor)->then(function ($b) use ($cursor) {
            if (!$b['available'] || $b['pbx_epoch'] !== $cursor['pbx_epoch']) {
                $this->cursor = null;
                return [];
            }
            $seq = $cursor['after'];
            CallContract::check(is_array($b['events'] ?? null) && array_is_list($b['events']) && count($b['events']) <= 200);
            $events = [];
            foreach ($b['events'] as $raw) {
                $event = CallContract::event($raw);
                CallContract::check($event['event_seq'] > $seq);
                $seq = $event['event_seq'];
                $events[] = $event;
            }
            CallContract::check($b['event_seq'] >= $seq);
            // Invisible events from other workplaces advance the page too.
            $this->cursor['after'] = $b['event_seq'];
            return $events;
        }, function ($e) {
            $this->cursor = null;
            if ($e instanceof ControlError && $e->reason === 'invalid_cursor') return [];
            throw $e;
        });
    }

    /** Confirm ownership against Fon without consuming the event cursor of a polling App. */
    public function confirmExtension(): PromiseInterface
    {
        return $this->api('state')->then(function ($state) {
            CallContract::check($state['available']);
            CallContract::extensions($state, $this->extension, $this->settings['binding']['instances']);
            return $this->extension;
        });
    }

    /** State is authoritative even when an offer disappeared or its last event went to another desk. */
    public function snapshot(): PromiseInterface
    {
        if ($this->reading) return $this->reading;
        $read = $this->events()->then(fn($events) => $this->api('state')->then(function ($b) use ($events) {
            $extensions = CallContract::extensions($b, $this->extension, $this->settings['binding']['instances']);
            $rights = $this->settings['binding']['permissions'];
            foreach ($extensions as &$entry) {
                if (!in_array('dial', $rights, true)) $entry['dial'] = $entry['click_to_dial_source'] = false;
                if (!in_array('transfer', $rights, true)) $entry['transfer_target'] = false;
            }
            unset($entry);
            $calls = [];
            if (!$b['available']) {
                $this->cursor = null;
                $events = [];
            } else {
                if (($this->cursor['pbx_epoch'] ?? null) !== $b['pbx_epoch']) {
                    $this->cursor = ['pbx_epoch'=>$b['pbx_epoch'],'after'=>$b['event_seq']];
                    $events = [];
                }
                CallContract::check($b['event_seq'] >= $this->cursor['after'] && is_array($b['calls'] ?? null) && array_is_list($b['calls']));
                $owners = null;
                foreach ($b['calls'] as $raw) {
                    $call = CallContract::call($raw, $this->extension);
                    if (!in_array('transfer', $rights, true)) {
                        $call['allowed_actions'] = [];
                        $call['can_transfer'] = false;
                    }
                    $source = ($call['transfer']['extension'] ?? null) === $this->extension;
                    if ($source && in_array($call['phase'], ['target_connected','priority_queue'], true)) continue;
                    $mine = $call['leg_id'] || $call['phase'] === 'calling_employee' || $source;
                    if (!$mine || in_array($call['phase'], CallContract::TERMINAL, true)) continue;
                    // Fon lists actions per extension. Two authorised users can share it,
                    // but only the initiating session owns the consultation.
                    if (array_intersect(['complete','cancel'], $call['allowed_actions'])) {
                        $owners ??= $this->ownTransfers();
                        if (!isset($owners[$call['transfer']['transfer_id']])) $call['allowed_actions'] = [];
                    }
                    CallContract::check(!isset($calls[$call['id']]));
                    $calls[$call['id']] = $call;
                }
            }
            return ['call_control_version'=>2, 'extension'=>$this->extension,
                'label'=>$extensions[$this->extension]['label'], 'available'=>$b['available'],
                'pbx_epoch'=>$this->cursor['pbx_epoch'] ?? null, 'event_seq'=>$this->cursor['after'] ?? null,
                'extensions'=>$extensions, 'calls'=>$calls, 'events'=>$events];
        }));
        $this->reading = $read;
        return $read->then(function ($s) { $this->reading = null; return $s; }, function ($e) {
            $this->reading = null;
            $this->cursor = null;
            throw $e instanceof ControlError ? $e : new ControlError('state_unavailable');
        });
    }

    private function ownTransfers(): array
    {
        $result = [];
        foreach ($this->journal()->openCalls($this->pbx, $this->owner, $this->extension) as $row) {
            if ($row['operation'] !== 'transfer' || !$row['result']) continue;
            $ack = json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR);
            if (isset($ack['transfer_id'])) $result[$ack['transfer_id']] = true;
        }
        return $result;
    }

    private function target(array $input): string
    {
        $value = $input['target'] ?? $input['number'] ?? null;
        if (!is_string($value)) throw new ControlError('invalid_target');
        if (isset($input['target'], $input['number']) && $input['target'] !== $input['number']) throw new ControlError('invalid_target');
        if (preg_match('/^\d{1,12}$/D', $value)) return $value;
        try { return Phone::normalize($value); }
        catch (\InvalidArgumentException) { throw new ControlError('invalid_target'); }
    }

    private function command(string $action, array $input, array $state): array
    {
        if (!$state['available']) throw new ControlError('state_unavailable');
        $command = ['extension'=>$this->extension, 'pbx_id'=>$this->pbx, 'request_id'=>$input['request_id']];
        if (in_array($action, ['complete','cancel'], true)) {
            $tid = $input['transfer_id'] ?? '';
            if (!CallContract::uuid($tid, true)) throw new ControlError('invalid_request');
            foreach ($state['calls'] as $call) {
                if (($call['transfer']['transfer_id'] ?? null) === $tid && in_array($action, $call['allowed_actions'], true)) {
                    return ["transfers/$tid/$action", $command];
                }
            }
            throw new ControlError('call_conflict');
        }
        $target = $this->target($input);
        $extensions = $state['extensions'];
        $kind = isset($extensions[$target]) ? 'internal' : 'external';
        if (($input['target_type'] ?? $kind) !== $kind || $target === $this->extension
            || ($action === 'transfer' && !isset($input['target_type']))
            || ($kind === 'internal' && !$extensions[$target][$action === 'dial' ? 'dial' : 'transfer_target'])
            || ($kind === 'external' && !Phone::external($target, $extensions))) {
            throw new ControlError('invalid_target');
        }
        $command += ['target_type'=>$kind, 'target'=>$target];
        if ($action === 'dial') {
            $own = $extensions[$this->extension];
            if (!$own['click_to_dial_source'] || $own['state'] === 'unknown') throw new ControlError('state_unavailable');
            if ($own['state'] !== 'idle') throw new ControlError('extension_busy');
            return ['calls', $command];
        }
        $id = $input['call_id'] ?? '';
        $mode = $input['mode'] ?? null;
        if (!CallContract::uuid($id) || !in_array($mode, ['blind','attended'], true)) throw new ControlError('invalid_request');
        if (!in_array($mode, $state['calls'][$id]['allowed_actions'] ?? [], true)) throw new ControlError('call_conflict');
        return ['transfers', $command + ['call_id'=>$id,'mode'=>$mode]];
    }

    public function lookup(string $id): PromiseInterface
    {
        if (!CallContract::uuid($id, true)) throw new ControlError('invalid_request');
        return $this->api("requests/$id")->then(fn($b) => $this->ack($b,$id));
    }

    private function ack(array $body, string $id): array
    {
        $ack = CallContract::acknowledgement($body,$this->extension,$id);
        if ($body['pbx_epoch'] !== $ack['pbx_epoch']) throw new ControlError('pbx_restarted');
        return $ack;
    }

    private function remember(string $action, array $ack): array
    {
        $done = $ack['state'] === 'failed' || ($ack['state'] === 'accepted' && in_array($action, ['cancel','complete'], true));
        $this->journal()->recordCall($this->pbx, $ack['request_id'], $ack, $done);
        return $ack;
    }

    private function uncertain(string $id): array
    {
        return ['extension'=>$this->extension, 'request_id'=>$id,'state'=>'unknown','call_id'=>null,
            'transfer_id'=>null,'pbx_epoch'=>null,'reason'=>'unknown'];
    }

    public function submit(string $action, array $input): PromiseInterface
    {
        $rights = $this->settings['binding']['permissions'];
        if (!in_array($action === 'dial' ? 'dial' : 'transfer', $rights, true)) throw new ControlError('phone_forbidden');
        $id = $input['request_id'] ?? '';
        if (!CallContract::uuid($id, true) || !in_array($action, ['dial','transfer','complete','cancel'], true)) throw new ControlError('invalid_request');
        if (($input['extension'] ?? '') !== $this->extension) throw new ControlError('phone_forbidden');
        $keys = match ($action) {
            'dial'=>['number','target','target_type'], 'transfer'=>['call_id','mode','target_type','target'],
            default=>['transfer_id']
        };
        if (array_diff(array_keys($input), ['extension','request_id', ...$keys])) throw new ControlError('invalid_request');
        ksort($input);
        $signature = hash_hmac('sha256', json_encode([$action,$input], JSON_THROW_ON_ERROR), TelephonyContract::secret($this->settings['token_file']));
        if (isset($this->inFlight[$id])) {
            if ($this->inFlight[$id][0] !== $signature) throw new ControlError('request_id_conflict');
            return $this->inFlight[$id][1];
        }
        $run = $this->snapshot()->then(function ($state) use ($action, $id, $input, $signature) {
            if (!$state['available']) throw new ControlError('state_unavailable');
            $journal = $this->journal();
            $existing = $journal->reserveCall($this->pbx, $this->owner, $this->extension, $id, $action, $signature);
            if ($existing !== null) {
                if (isset($existing['error'])) throw new ControlError($existing['error']);
                if ($existing && $existing['state'] !== 'unknown') return $existing;
                return $this->lookup($id)->then(fn($ack) => $this->remember($action, $ack), fn()=> $this->uncertain($id));
            }
            try { [$path, $command] = $this->command($action, $input, $state); }
            catch (ControlError $e) {
                $journal->recordCall($this->pbx, $id, ['error'=>$e->reason], true);
                throw $e;
            }
            return $this->api($path, $command)->then(function ($b) use ($action, $id, $command, $input) {
                $ack = $this->ack($b,$id);
                CallContract::check($b['pbx_epoch'] === $ack['pbx_epoch'] && ($action === 'dial') === ($ack['transfer_id'] === null)
                    && (!isset($command['call_id']) || $command['call_id'] === $ack['call_id'])
                    && (!isset($input['transfer_id']) || $input['transfer_id'] === $ack['transfer_id']));
                return $ack;
            })->then(null, function ($e) use ($journal, $id) {
                if ($e instanceof ControlError && $e->getCode() < 500) {
                    $journal->recordCall($this->pbx, $id, ['error'=>$e->reason], true);
                    throw $e;
                }
                $this->cursor = null;
                return $this->uncertain($id);
            })->then(fn($ack) => $this->remember($action, $ack));
        })->then(function ($ack) use ($action,$input,$id) {
            $job = $ack + ['extension'=>$this->extension,'phase'=>$ack['state'] === 'accepted' ? 'requested' : $ack['state'],
                'can_complete'=>false,'can_cancel'=>false,'created_at'=>gmdate('c')];
            if ($action === 'dial') {
                $job['number'] = $this->target($input);
                $this->history[$id] ??= $job;
            } elseif ($action === 'transfer') {
                $job += array_intersect_key($input, array_flip(['target','mode','target_type']));
            }
            return $job;
        });
        $this->inFlight[$id] = [$signature,$run];
        return $run->finally(function () use ($id) { unset($this->inFlight[$id]); });
    }

    /** A missing call in state can mean hangup, a transfer or a lost snapshot. Only the PBX may resolve it. */
    private function reconcile(array $row, array $state): PromiseInterface
    {
        $id = $row['id'];
        $ack = $row['result'] === null ? [] : json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR);
        $pending = !$ack || $ack['state'] === 'unknown';
        $read = $pending ? $this->lookup($id)->then(fn($ack) => $this->remember($row['operation'], $ack)) : resolve($ack);
        return $read->then(function ($ack) use ($state) {
            if ($ack['state'] !== 'accepted') return [$ack, null];
            $cid = $ack['call_id'];
            $tid = $ack['transfer_id'];
            $call = $state['calls'][$cid] ?? null;
            if ($call && (!$tid || ($call['transfer']['transfer_id'] ?? null) === $tid)) return [$ack, $call];
            return $this->api($tid ? "transfers/$tid" : "calls/$cid")->then(function ($b) use ($state, $cid, $tid, $ack) {
                CallContract::check($b['available'] && $b['pbx_epoch'] === $state['pbx_epoch']);
                $call = CallContract::call($b['call'], $this->extension);
                CallContract::check($call['id'] === $cid && (!$tid || ($call['transfer']['transfer_id'] ?? null) === $tid));
                // Archived details are for history only, never for authorization.
                $call['allowed_actions'] = [];
                return [$ack, $call];
            });
        })->then(null, fn() => [$ack ?: $this->uncertain($id), null]);
    }

    private function transferJob(array $call, string $requestId): array
    {
        $transfer = $call['transfer'];
        $actions = array_values(array_intersect(['complete','cancel'], $call['allowed_actions']));
        return $transfer + ['extension'=>$this->extension, 'request_id'=>$requestId,'call_id'=>$call['id'],
            'extension'=>$this->extension,'allowed_actions'=>$actions,'can_complete'=>in_array('complete', $actions, true),
            'can_cancel'=>in_array('cancel', $actions, true)];
    }

    private function assemble(array $state, array $rows, array $results): array
    {
        CallContract::check($this->settings['binding']['current']());
        $transfers = $requests = [];
        $now = time();
        foreach ($results as $i => [$ack, $call]) {
            $row = $rows[$i];
            $id = $row['id'];
            $requests[] = $ack;
            $done = $ack['state'] === 'failed' || ($call && in_array($call['phase'], CallContract::TERMINAL, true));
            if ($row['operation'] === 'dial') {
                if (in_array($call['phase'] ?? '', ['target_connected','priority_queue'], true)) $done = true;
                if ($call && $call['request_id'] !== $id) throw new ControlError('state_unavailable');
                $phase = $call ? CallContract::progress($call) : ($ack['state'] === 'failed' ? 'failed' : 'unknown');
                $this->history[$id] = ['phase'=>$phase, 'number'=>$call['peer_number'] ?? $this->history[$id]['number'] ?? '',
                    'extension'=>$this->extension,'reason'=>$call['reason'] ?? $ack['reason'],
                    'created_at'=>gmdate('c', (int)$row['created'])] + $ack;
            } elseif ($row['operation'] === 'transfer' && $call && $call['transfer']) {
                $job = $this->transferJob($call, $id);
                $done = $done || in_array($job['phase'], ['returned','target_connected','priority_queue','failed'], true);
                if ($done) {
                    if (!in_array($job['phase'], ['returned','target_connected','priority_queue'], true)) $job['phase'] = 'unknown';
                    $this->completedTransfers[$job['transfer_id']] = [$now, $job];
                } else $transfers[$job['transfer_id']] = $job;
            }
            if ($done) $this->journal()->recordCall($this->pbx, $id, $ack, true);
        }
        foreach ($this->completedTransfers as $tid => [$at, $job]) {
            if ($at < $now - 60) unset($this->completedTransfers[$tid]);
            else $transfers[$tid] = $job;
        }
        foreach ($state['calls'] as $call) {
            $t = $call['transfer'];
            if ($t && $t['extension'] === $this->extension && !isset($transfers[$t['transfer_id']])
                && array_intersect(['complete','cancel'], $call['allowed_actions'])) {
                $transfers[$t['transfer_id']] = $this->transferJob($call, $t['transfer_id']);
            }
        }
        $outgoing = [];
        foreach ($this->history as $id => $job) {
            $finished = in_array($job['phase'], ['ended','failed','cancelled','target_connected','priority_queue'], true);
            if ($finished && strtotime($job['created_at']) < $now - 600) { unset($this->history[$id]); continue; }
            $outgoing[] = $job + ['can_retry'=>false,'can_delete'=>$finished,'can_cleanup'=>$finished];
        }
        $state['calls'] = array_values($state['calls']);
        $state['extensions'] = array_values($state['extensions']);
        return $state + ['outgoing'=>$outgoing,'transfers'=>array_values($transfers),'requests'=>$requests];
    }

    public function view(): PromiseInterface
    {
        return $this->snapshot()->then(function ($state) {
            if (!$state['available']) {
                $state['extensions'] = array_values($state['extensions']);
                return $state + ['outgoing'=>[],'transfers'=>[],'requests'=>[]];
            }
            $rows = $this->journal()->openCalls($this->pbx, $this->owner, $this->extension);
            $reads = array_map(fn($row) => $this->reconcile($row, $state), $rows);
            return all($reads)->then(fn($results) => $this->assemble($state, $rows, $results));
        });
    }
}
