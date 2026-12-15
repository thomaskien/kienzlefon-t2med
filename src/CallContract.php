<?php
declare(strict_types=1);
namespace Kienzlefon;

/** Validate and project only public v2 fields. Never expose a raw PBX response. */
final class CallContract
{
    private const PHASES = ['offered','calling_employee','calling_target','connected','unconfirmed','consult_requested',
        'transferred','requested','dialing_target','consulting','completing','cancelling','returning','priority_queue',
        'target_connected','returned','ended','failed','cancelled','unknown','dialing','ringing','answered','leg_ended'];
    private const REASONS = ['busy','rejected','no_answer','no_capacity','unavailable','answered_elsewhere','normal','state_lost','unknown'];
    public const TERMINAL = ['ended','failed','cancelled','unknown'];

    public static function session(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 15) | 64);
        $bytes[8] = chr((ord($bytes[8]) & 63) | 128);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    public static function digest(mixed $value): bool
    {
        return is_string($value) && (bool)preg_match('/^[0-9a-f]{64}$/D', $value);
    }

    public static function uuid(mixed $id, bool $request = false): bool
    {
        // Incoming calls and legs are UUIDv5, commands and transfers are UUIDv4.
        return is_string($id) && preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[45][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $id)
            && (!$request || $id[14] === '4');
    }

    public static function check(bool $valid): void
    {
        if (!$valid) throw new ControlError('state_unavailable');
    }

    private static function reason(mixed $reason): ?string
    {
        return $reason === null || in_array($reason, self::REASONS, true) ? $reason : 'unknown';
    }

    private static function extension(mixed $value): bool
    {
        return is_string($value) && (bool)preg_match('/^\d{1,12}$/D', $value);
    }

    private static function number(mixed $value): bool
    {
        return is_string($value) && (bool)preg_match('/^\+?\d{2,32}$/D', $value);
    }

    public static function extensions(array $body, string $own, array $instances): array
    {
        $items = $body['extensions'] ?? null;
        self::check(is_array($items) && array_is_list($items) && count($items) <= 1000);
        $result = [];
        foreach ($items as $item) {
            $id = $item['extension'] ?? null;
            self::check(self::extension($id) && !isset($result[$id]) && is_string($item['label'] ?? null)
                && mb_strlen($item['label']) <= 128 && !preg_match('/[\x00-\x1f\x7f]/', $item['label'])
                && in_array($item['state'] ?? null, ['idle','dialing','ringing','busy','offline','unknown'], true));
            foreach (['own_phone','dial','transfer_target','click_to_dial_source'] as $flag) self::check(is_bool($item[$flag] ?? null));
            if ($item['own_phone'] !== ($id === $own)) throw new ControlError('phone_forbidden');
            self::check(isset($instances[$id]) && ($item['instance_id'] ?? null) === $instances[$id]);
            $result[$id] = ['id'=>$id, 'label'=>$item['label'], 'state'=>$body['available'] ? $item['state'] : 'unknown',
                'own_phone'=>$id === $own, 'dial'=>$body['available'] && $id !== $own && $item['dial'],
                'transfer_target'=>$body['available'] && $id !== $own && $item['transfer_target'],
                'click_to_dial_source'=>$body['available'] && $id === $own && $item['click_to_dial_source']];
        }
        if (!isset($result[$own])) throw new ControlError('phone_forbidden');
        self::check(count($instances) === count($result));
        return $result;
    }

    public static function acknowledgement(array $body, string $extension, string $id): array
    {
        $r = $body['request'] ?? null;
        self::check(($r['request_id'] ?? null) === $id && ($r['extension'] ?? null) === $extension
            && self::uuid($r['pbx_epoch'] ?? null) && in_array($r['state'] ?? null, ['accepted','failed','unknown'], true)
            && self::uuid($r['call_id'] ?? null) && (!isset($r['transfer_id']) || self::uuid($r['transfer_id'], true)));
        return ['request_id'=>$id, 'extension'=>$extension, 'state'=>$r['state'], 'pbx_epoch'=>$r['pbx_epoch'],
            'call_id'=>$r['call_id'], 'transfer_id'=>$r['transfer_id'] ?? null, 'reason'=>self::reason($r['reason'] ?? null)];
    }

    public static function event(array $e): array
    {
        self::check(self::uuid($e['call_id'] ?? null) && is_int($e['event_seq'] ?? null)
            && (!isset($e['leg_id']) || self::uuid($e['leg_id']))
            && (!isset($e['request_id']) || self::uuid($e['request_id'], true))
            && (!isset($e['transfer_id']) || self::uuid($e['transfer_id'], true))
            && (!isset($e['extension']) || self::extension($e['extension']))
            && in_array($e['phase'] ?? null, self::PHASES, true)
            && in_array($e['role'] ?? null, [null,'employee','peer','consult_target'], true)
            && in_array($e['group'] ?? null, [null,'normal','specialist'], true));
        $at = TelephonyContract::timestamp($e['at'] ?? null);
        self::check($at !== null);
        return array_intersect_key($e, array_flip(['event_seq','call_id','leg_id','request_id','transfer_id','extension','role','group','phase']))
            + ['reason'=>self::reason($e['reason'] ?? null),'at'=>gmdate('Y-m-d\TH:i:s\Z', (int)$at)];
    }

    public static function call(array $raw, string $own): array
    {
        $id = $raw['call_id'] ?? null;
        $req = ($raw['request_id'] ?? '') ?: null;
        $phase = $raw['phase'] ?? null;
        $number = $raw['peer_number'] ?? '';
        $group = $raw['group'] ?? null;
        self::check(self::uuid($id) && ($req === null || self::uuid($req, true)) && in_array($phase, self::PHASES, true)
            && ($number === '' || self::number($number)) && in_array($group, [null,'normal','specialist'], true)
            && is_array($raw['legs'] ?? null) && array_is_list($raw['legs'])
            && is_array($raw['allowed_actions'] ?? null) && array_is_list($raw['allowed_actions']));
        $legs = [];
        $employee = $peer = null;
        foreach ($raw['legs'] as $leg) {
            $ext = $leg['extension'] ?? '';
            $uid = $leg['leg_id'] ?? null;
            self::check(self::uuid($uid) && !isset($legs[$uid]) && ($ext === '' || self::extension($ext))
                && in_array($leg['role'] ?? null, ['employee','peer','consult_target'], true)
                && in_array($leg['phase'] ?? null, ['dialing','ringing','answered','connected','ended'], true));
            $leg = $legs[$uid] = ['leg_id'=>$uid, 'extension'=>$ext, 'role'=>$leg['role'], 'phase'=>$leg['phase'],
                'reason'=>self::reason($leg['reason'] ?? null)];
            if ($leg['phase'] === 'ended') continue;
            if ($ext === $own && $leg['role'] !== 'peer') $employee = $leg;
            elseif ($leg['role'] !== 'consult_target') $peer = $leg;
        }
        $transfer = null;
        if (isset($raw['transfer'])) {
            $t = $raw['transfer'];
            self::check(self::uuid($t['transfer_id'] ?? null, true) && self::extension($t['extension'] ?? null)
                && in_array($t['mode'] ?? null, ['blind','attended'], true) && in_array($t['phase'] ?? null, self::PHASES, true)
                && in_array($t['target_type'] ?? null, ['internal','external'], true) && self::number($t['target'] ?? null));
            $transfer = array_intersect_key($t, array_flip(['transfer_id','extension','mode','phase','target_type','target']));
            if ($phase === 'transferred' && $transfer['phase'] === 'requested') $transfer['phase'] = $phase;
        }
        $state = $employee['phase'] ?? 'dialing';
        if ($state === 'connected' && !in_array($phase, ['connected','consulting','returned','target_connected'], true)) $state = 'waiting';
        $actions = [];
        if (!in_array($phase, self::TERMINAL, true) && $phase !== 'unconfirmed' && $employee) {
            if ($state === 'connected') $actions = ['blind','attended'];
            if ($transfer && $transfer['extension'] === $own && $transfer['mode'] === 'attended'
                && in_array($transfer['phase'], ['requested','dialing_target','consulting'], true)) {
                $actions = $phase === 'consulting' && $state === 'connected' ? ['cancel','complete'] : ['cancel'];
            }
        }
        $actions = array_values(array_intersect($actions, array_filter($raw['allowed_actions'], 'is_string')));
        return ['id'=>$id,'call_id'=>$id,'request_id'=>$req,'group'=>$group,'phase'=>$phase,'state'=>$state,
            'reason'=>self::reason($raw['reason'] ?? null),'number'=>$number,'peer_number'=>$number,
            'legs'=>array_values($legs),'leg_id'=>$employee['leg_id'] ?? null,'peer_phase'=>$peer['phase'] ?? null,
            'transfer'=>$transfer,'allowed_actions'=>$actions,'can_transfer'=>(bool)array_intersect(['blind','attended'], $actions)];
    }

    public static function progress(array $call): string
    {
        return match ($call['phase']) {
            'calling_employee' => match ($call['state']) {
                'ringing'=>'ringing_extension', 'answered'=>'employee_answered', default=>'dialing_employee'
            },
            'calling_target' => match ($call['peer_phase']) {
                'ringing'=>'ringing_target', 'answered'=>'target_answered', default=>'dialing_target'
            },
            'unconfirmed'=>'unknown',
            default=>$call['phase']
        };
    }
}
