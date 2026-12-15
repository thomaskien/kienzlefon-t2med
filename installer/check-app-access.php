<?php
declare(strict_types=1);

// Run as www-data. Never include the App's executable PHP config as root.
use Kienzlefon\TelephonyContract;
require dirname(__DIR__) . '/vendor/autoload.php';

try {
    $expected = json_decode(stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
    $app = require $argv[1];
    if (($app['enabled'] ?? false) !== true || ($app['middleware_url'] ?? null) !== $expected['url']
        || ($expected['pbx'] !== '' && ($app['pbx_id'] ?? '') !== $expected['pbx'])) {
        throw new RuntimeException();
    }
    foreach (['workplace' => 'capabilities', 'lookup' => 'lookup'] as $role => $endpoint) {
        $path = $app['token_file'] . '.' . $role;
        if (!$expected['v2'] && !is_file($path)) continue; // Pre-1.5.7 display-only installations.
        $token = TelephonyContract::secret($path);
        $request = curl_init($expected['url'] . '/api/v1/practice/' . $endpoint);
        curl_setopt_array($request, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_PROXY => '',
            CURLOPT_POSTFIELDS => json_encode(['abfrage' => $role === 'lookup' ? 'namensfelder' : 'telefonie']),
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
        ]);
        $answer = json_decode((string)curl_exec($request), true, 8, JSON_THROW_ON_ERROR);
        $wanted = $role === 'lookup' ? ['namensfelder' => true] : ['call_control_version' => 2, 'phone_selection' => 'directory'];
        if (curl_getinfo($request, CURLINFO_RESPONSE_CODE) !== 200 || !is_array($answer)) throw new RuntimeException();
        if ($expected['v2'] && $role === 'workplace') $wanted['directory_available'] = true;
        foreach ($wanted as $key => $value) {
            if (($answer[$key] ?? null) !== $value) throw new RuntimeException();
        }
    }
    if ($expected['v2'] && ($argv[3] ?? '') !== 'update') {
        $proxy = file_get_contents($argv[2]);
        if (!str_contains($proxy, 'phone_selection')
            || !str_contains($proxy, 'call_control_version')) {
            throw new RuntimeException();
        }
        echo "Dienstzugang der Praxis-App zu Control v2 geprüft.\n";
    }
} catch (Throwable) {
    fwrite(STDERR, "App-Zugang, Middleware-Adresse, Anlagenkennung und Telefonieversion prüfen.\n");
    exit(1);
}
