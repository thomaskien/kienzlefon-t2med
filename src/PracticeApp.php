<?php
declare(strict_types=1);
namespace Kienzlefon;

use Psr\Http\Message\ServerRequestInterface;
use React\Promise\PromiseInterface;

/** Narrow, independently credentialed operations for the practice inbox and personal telephone selection. */
final class PracticeApp
{
    public static function handle(Runtime $runtime, ServerRequestInterface $request): array|PromiseInterface
    {
        $action = substr($request->getUri()->getPath(), strlen('/api/v1/practice/'));
        $access = $runtime->config['app_access'];
        if (!$access['enabled'] || !HttpApi::allowedAddress($request->getServerParams()['REMOTE_ADDR'] ?? '', $access['allowed_networks'])) {
            throw new ControlError('forbidden_network');
        }
        if ($request->getMethod() !== 'POST') throw new ControlError('method_not_allowed');
        $suffix = $action === 'lookup' ? 'lookup' : 'workplace';
        try { $token = TelephonyContract::secret($access['token_file'] . '.' . $suffix); }
        catch (\Throwable) { throw new ControlError('unauthenticated'); }
        if (!hash_equals('Bearer ' . $token, $request->getHeaderLine('Authorization'))) throw new ControlError('unauthenticated');
        if (strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0])) !== 'application/json') throw new ControlError('json_required');
        $body = (string)$request->getBody();
        if (strlen($body) > 8192) throw new ControlError('payload_too_large');
        $input = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($input) || array_is_list($input)) throw new ControlError('invalid_request');
        if ($action === 'lookup') {
            if ($input === ['abfrage'=>'namensfelder']) return ['namensfelder'=>true];
            return $runtime->lookup($input['number'] ?? '')->then(static function ($result) {
                if (!in_array($result['status'], ['resolved','ambiguous','not_found'], true)) throw new ControlError('state_unavailable');
                return ['status'=>$result['status'], 'namensfelder'=>true, 'treffer'=>self::patientMatches($result['patients'])];
            });
        }
        return self::phoneAction($runtime,$runtime->phones(),$request,$action,$input);
    }

    private static function publicDesk(array $view): array
    {
        foreach ($view['calls'] as &$call) {
            $call['treffer'] = self::patientMatches($call['patients']);
            unset($call['patients'], $call['lookup_id']);
        }
        return $view;
    }

    private static function phoneAction(Runtime $runtime, ?PhoneSelection $phones, ServerRequestInterface $request,
                                        string $action, array $input): array|PromiseInterface
    {
        $pbx = $request->getHeaderLine('X-Kienzlefon-Pbx-Id');
        $selection = $request->getHeaderLine('X-Kienzlefon-Selection');
        if ($pbx !== '' && $pbx !== $runtime->config['telephony_control']['pbx_id']) throw new ControlError('phone_forbidden');
        if ($action === 'capabilities' && $input === ['abfrage'=>'telefonie'] && $selection === '') {
            return $phones?->capabilities() ?? PhoneSelection::unavailable();
        }
        $user = $request->getHeaderLine('X-Kienzlefon-User');
        if (!CallContract::digest($user) || $pbx === '') throw new ControlError('phone_forbidden');
        if ($action === 'patient') {
            if ($request->hasHeader('X-Kienzlefon-GDT-Extension') || $request->getUri()->getQuery() !== '') {
                throw new ControlError('invalid_request');
            }
            if ($selection === '' || !$phones) throw new ControlError('gdt_unassigned');
        }
        if (!$phones) throw new ControlError('state_unavailable');
        $owner = $phones->owner($user,$pbx);
        $extension = $input['extension'] ?? null;
        if (!is_string($extension) || !preg_match('/^[0-9]{1,12}$/D',$extension)
            || array_key_exists('client_id',$input) || $request->hasHeader('X-Kienzlefon-Workplace')) {
            throw new ControlError('invalid_request');
        }
        if (in_array($action,['select-phone','release-phone','desk'],true) && count($input) !== 1) throw new ControlError('invalid_request');
        if ($action === 'select-phone') {
            return $phones->choose($owner,$extension);
        }
        if ($action === 'release-phone') return $phones->release($owner,$selection,$extension);
        if ($action === 'patient') {
            if (count($input) !== 4 || !is_string($input['number'] ?? null)
                || !is_int($input['patient_number'] ?? null) || $input['patient_number'] < 1
                || $input['patient_number'] > 999999999999 || !CallContract::uuid($input['request_id'] ?? null,true)) {
                throw new ControlError('invalid_request');
            }
            return $runtime->openSelectedPatient($owner,$selection,$input);
        }
        $desk = $phones->desk($owner,$selection,$extension);
        if ($action === 'capabilities' && ($input['abfrage'] ?? null) === 'telefonie' && count($input) === 2) {
            return $desk->snapshot()->then(static function ($state) use ($phones,$extension) {
                CallContract::check($state['available']);
                return $phones->capabilities($extension);
            });
        }
        if ($action === 'desk') return $runtime->deskView($desk)->then(self::publicDesk(...));
        if ($action === 'request' && count($input) === 2 && CallContract::uuid($input['request_id'] ?? null,true)) {
            return $desk->lookup($input['request_id']);
        }
        if (in_array($action,['dial','transfer','complete','cancel'],true)) return $desk->submit($action,$input);
        throw new ControlError('invalid_request');
    }

    private static function patientMatches(array $patients): array
    {
        return array_map(static fn(array $p) => ['patientennummer'=>$p['patient_number'],
            'vorname'=>trim($p['first_name']), 'nachname'=>trim($p['last_name']),
            'name'=>Patients::displayName($p), 'geburtsdatum'=>self::birthDate($p['birth_date'] ?? '')], $patients);
    }

    private static function birthDate(string $date): ?string
    {
        if (!preg_match('/^(\d{4})-?(\d{2})-?(\d{2})$/D', $date, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return null;
        return "$m[1]-$m[2]-$m[3]";
    }
}
