<?php

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

// A disposable PG test child, not a server, diagnostic API or production command.
if (getenv('LOOKUP_CONCURRENCY_TEST') !== '1' || getenv('DB_DATABASE') !== 'hn_lookup_test_20261129'
    || getenv('DB_HOST') !== '127.0.0.1' || getenv('APP_ENV') !== 'testing') {
    exit(2);
}
require __DIR__.'/../../vendor/autoload.php';
$input = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
$application = require __DIR__.'/../../bootstrap/app.php';
$kernel = $application->make(Kernel::class);
$deadline = microtime(true) + 20;
while (! is_file($input['barrier'])) {
    if (microtime(true) > $deadline) {
        exit(3);
    }
    usleep(10000);
}
$headers = [
    'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
    'HTTP_AUTHORIZATION' => 'Bearer '.$input['token'],
    'HTTP_X_LOOKUP_SCAN_CONTRACT' => 'mini-app-lookup-scan-v1',
    'HTTP_X_REQUEST_ID' => $input['key'], 'HTTP_IDEMPOTENCY_KEY' => $input['key'],
];
if (is_string($input['shift'] ?? null) && Str::isUuid($input['shift'])) {
    $headers['HTTP_X_WORK_SHIFT_ID'] = $input['shift'];
}
$request = Request::create('/api/v1/mini-app/scan-sessions/lookup', 'POST', [], [], [], $headers, json_encode($input['body'], JSON_THROW_ON_ERROR));
$response = $kernel->handle($request);
$body = json_decode($response->getContent(), true);
echo json_encode(['http_status' => $response->getStatusCode(),
    'state' => $body['data']['receipt']['state'] ?? null, 'session_id' => $body['data']['receipt']['session_id'] ?? null,
    'event_id' => $body['data']['receipt']['event_id'] ?? null, 'error_code' => $body['error']['code'] ?? null,
    'replay' => $response->headers->get('Idempotent-Replay')], JSON_THROW_ON_ERROR);
$kernel->terminate($request, $response);
