<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Modules\Auth\Mail\LoginOtpMail;
use Modules\Auth\Models\RefreshToken;
use Modules\Auth\Models\User;
use Modules\Auth\Support\DeviceVerification;
use Tests\TestCase;

/** Two independent HTTP kernels and shared file-cache locks, on disposable PostgreSQL only. */
class NativeDeviceOtpConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function runDatabaseMigrations(): void
    {
        $this->artisan('migrate:fresh', $this->migrateFreshUsing());
        $this->beforeApplicationDestroyed(function (): void {
            RefreshDatabaseState::$migrated = false;
        });
    }

    public function test_parallel_valid_submissions_of_one_device_otp_create_only_one_session(): void
    {
        $this->assertSame('pgsql', DB::getDriverName());
        $cache = storage_path('framework/cache/native-otp-race/'.Str::uuid());
        File::makeDirectory($cache.'/locks', 0755, true);
        config(['cache.default' => 'file', 'cache.stores.file.path' => $cache, 'cache.stores.file.lock_path' => $cache.'/locks']);
        Cache::purge('file');
        Mail::fake();
        $u = User::create(['username' => 'otp_race_'.Str::random(10), 'email' => Str::uuid().'@example.test',
            'display_name' => 'Isolated OTP Race', 'password_hash' => Hash::make(bin2hex(random_bytes(24))),
            'status' => 'ACTIVE', 'must_change_password' => false]);
        $device = (string) Str::uuid();
        $installation = (string) Str::uuid();
        DB::table('auth_client_installations')->insert(['id' => $installation, 'user_id' => $u->user_id, 'client_device_id' => $device,
            'client_type' => 'app', 'platform' => 'IOS', 'first_seen_at' => now('UTC'), 'last_seen_at' => now('UTC')]);
        $challenge = app(DeviceVerification::class)->issue($u, $installation, '127.0.0.1',
            ['transport' => 'body', 'client_device_id' => $device]);
        $code = Mail::sent(LoginOtpMail::class)->last()->otp;
        $connection = config('database.connections.'.config('database.default'));
        $env = array_merge(getenv(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_URL' => '',
            'DB_HOST' => $connection['host'], 'DB_PORT' => (string) $connection['port'], 'DB_DATABASE' => $connection['database'],
            'DB_USERNAME' => $connection['username'], 'DB_PASSWORD' => $connection['password'], 'DB_SSLMODE' => 'disable',
            'APP_CONFIG_CACHE' => storage_path('framework/nonexistent-otp-race-'.Str::uuid().'.php'),
            'APP_KEY' => (string) config('app.key'), 'JWT_SECRET' => bin2hex(random_bytes(32)),
            'CACHE_STORE' => 'file', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
            'BROADCAST_CONNECTION' => 'null', 'MAIL_MAILER' => 'array']);
        $workers = [];
        DB::beginTransaction();
        try {
            User::whereKey($u->user_id)->lockForUpdate()->firstOrFail();
            for ($i = 0; $i < 2; $i++) {
                $pipes = [];
                $process = proc_open([PHP_BINARY, base_path('tests/Support/native-device-otp-race-worker.php')],
                    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path(), $env);
                $this->assertIsResource($process);
                stream_set_timeout($pipes[1], 20);
                fwrite($pipes[0], json_encode(['cache_path' => $cache, 'device_id' => $device,
                    'device_token' => $challenge['device_token'], 'code' => $code], JSON_THROW_ON_ERROR));
                fclose($pipes[0]);
                $workers[] = [$process, $pipes];
            }
            foreach ($workers as [$process,$pipes]) {
                $this->assertSame("READY\n", fgets($pipes[1]));
            }
            DB::commit();
            $results = [];
            foreach ($workers as [$process,$pipes]) {
                $raw = stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                stream_get_contents($pipes[2]);
                fclose($pipes[2]);
                $this->assertSame(0, proc_close($process));
                $results[] = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            }
            $statuses = array_column($results, 'status');
            sort($statuses);
            $this->assertSame([200, 422], $statuses, json_encode($results, JSON_THROW_ON_ERROR));
            $this->assertCount(1, array_filter($results, fn ($r) => $r['has_access_token'] === true));
            $this->assertSame(1, RefreshToken::where('user_id', $u->user_id)->count());
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            foreach ($workers as [$process,$pipes]) {
                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
                if (is_resource($process)) {
                    proc_terminate($process);
                    proc_close($process);
                }
            }
            $resolved = realpath($cache);
            $owned = realpath(storage_path('framework/cache'));
            if ($resolved && $owned && str_starts_with($resolved, $owned.DIRECTORY_SEPARATOR.'native-otp-race'.DIRECTORY_SEPARATOR)) {
                File::deleteDirectory($resolved);
            }
        }
    }
}
