<?php

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! app()->environment('testing') || DB::getDriverName() !== 'pgsql' || ! str_contains(DB::connection()->getDatabaseName(), 'test')) {
    exit(2);
}
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$base = realpath(storage_path('framework/cache'));
$cache = realpath((string) ($input['cache_path'] ?? ''));
if (! $base || ! $cache || ! str_starts_with($cache, $base.DIRECTORY_SEPARATOR.'native-otp-race'.DIRECTORY_SEPARATOR)) {
    exit(3);
}
config(['cache.default' => 'file', 'cache.stores.file.path' => $cache, 'cache.stores.file.lock_path' => $cache.'/locks',
    'login_security.trusted_device.enabled' => true, 'login_security.trusted_device.native_enabled' => true,
    'refresh_token.body_transport.enabled' => true, 'refresh_token.single_active_session.enabled' => true,
    'refresh_token.controlled_multi_session.enabled' => false]);
Cache::purge('file');
$challengeSeen = Cache::has('login-device-verify:'.hash('sha256', $input['device_token']));
echo "READY\n";
flush();
try {
    $request = Request::create('/api/v1/auth/device/verify', 'POST', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_WMS_TOKEN_TRANSPORT' => 'body', 'HTTP_X_DEVICE_ID' => $input['device_id'],
        'HTTP_X_CLIENT_PLATFORM' => 'IOS', 'HTTP_X_CLIENT_TYPE' => 'app'],
        json_encode(['device_token' => $input['device_token'], 'code' => $input['code']], JSON_THROW_ON_ERROR));
    $kernel = $app->make(Kernel::class);
    $response = $kernel->handle($request);
    $data = json_decode($response->getContent(), true);
    // No access/refresh/trust credential or OTP ever leaves the worker output.
    echo json_encode(['status' => $response->getStatusCode(), 'has_access_token' => isset($data['data']['access_token']),
        'challenge_seen' => $challengeSeen, 'error_code' => $data['error_code'] ?? null], JSON_THROW_ON_ERROR);
    $kernel->terminate($request, $response);
} catch (Throwable) {
    exit(4);
}
