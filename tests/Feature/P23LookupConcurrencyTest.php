<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\Auth\Models\Permission;
use Modules\Auth\Models\Role;
use Modules\Auth\Models\User;
use Symfony\Component\Process\Process;
use Tests\Feature\Concerns\InteractsWithBrowserSession;
use Tests\Feature\Concerns\PreparesOutboundFixtures;
use Tests\TestCase;

/** Explicitly executed on the owned disposable PG cluster, never the live DEV DB. */
class P23LookupConcurrencyTest extends TestCase
{
    use DatabaseMigrations, InteractsWithBrowserSession, PreparesOutboundFixtures;

    public function runDatabaseMigrations(): void
    {
        if (config('database.default') !== 'pgsql' || config('database.connections.pgsql.database') !== 'hn_lookup_test_20261129'
            || config('database.connections.pgsql.host') !== '127.0.0.1') {
            throw new \RuntimeException('Concurrency migration is restricted to the owned disposable PG database.');
        }
        // Existing numbering migrations intentionally forbid down(). Recreate only
        // this disposable database before tests; never weaken those live guards.
        $this->refreshTestDatabase();
        $this->beforeApplicationDestroyed(function (): void {
            RefreshDatabaseState::$migrated = false;
        });
    }

    public function test_concurrent_same_key_and_same_session_do_not_duplicate_lookup_events(): void
    {
        $this->assertSame('pgsql', DB::getDriverName());
        $this->assertSame('hn_lookup_test_20261129', DB::connection()->getDatabaseName());
        $this->assertSame('127.0.0.1', config('database.connections.pgsql.host'));
        config(['app.url' => 'https://khohoanamdev.lptech.info.vn']);
        $warehouse = $this->warehouseFixture();
        $secret = bin2hex(random_bytes(24));
        $name = 'lookup_race_'.Str::lower(Str::random(8));
        $user = User::create(['username' => $name, 'email' => $name.'@example.test', 'display_name' => 'Concurrent TEST actor',
            'password_hash' => Hash::make($secret), 'status' => 'ACTIVE', 'version' => 1]);
        $role = Role::create(['role_code' => strtoupper($name), 'role_name' => 'Lookup concurrency TEST', 'scope_type' => 'WAREHOUSE', 'status' => 'ACTIVE']);
        $user->roles()->attach($role->role_id, ['user_role_id' => (string) Str::uuid(), 'scope_ref' => $warehouse->id]);
        foreach (['history.read', 'inventory.view', 'sku.view', 'inventory.trace'] as $key) {
            $p = Permission::firstOrCreate(['permission_key' => $key], ['permission_name' => $key, 'scope_type' => 'FUNCTION', 'status' => 'ACTIVE']);
            $role->permissions()->attach($p->permission_id, ['role_permission_id' => (string) Str::uuid()]);
        }
        $token = $this->browserLogin($user->email, $secret)->assertOk()->json('data.access_token');
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/v1/auth/switch-context', ['context_type' => 'WAREHOUSE', 'context_id' => $warehouse->id],
            ['Authorization' => 'Bearer '.$token])->assertOk()->json('data.access_token');
        $sku = $this->productSkuFixture('LOOKUP-CONCURRENT-TEST');
        DB::unprepared('CREATE FUNCTION lookup_test_delay() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN PERFORM pg_sleep(0.3); RETURN NEW; END; $$');
        DB::unprepared('CREATE TRIGGER lookup_test_delay BEFORE INSERT ON mini_app_lookup_scan_receipts FOR EACH ROW EXECUTE FUNCTION lookup_test_delay()');
        try {
            $body = ['warehouse_id' => $warehouse->id, 'session_id' => (string) Str::uuid(), 'raw_code' => $sku->sku_code,
                'input_method' => 'MANUAL', 'code_type' => null, 'device_timing' => [
                    'started_at' => now()->subSeconds(10)->utc()->toISOString(),
                    'decoded_at' => now()->subSeconds(2)->utc()->toISOString(), 'ended_at' => now()->subSeconds(2)->utc()->toISOString()]];
            $key = (string) Str::uuid();
            $same = $this->race($token, $body, [$key, $key]);
            $this->assertSame([201, 201], array_column($same, 'http_status'));
            $replays = array_column($same, 'replay');
            sort($replays);
            $this->assertSame(['false', 'true'], $replays);
            $this->assertSame($same[0]['event_id'], $same[1]['event_id']);
            $this->assertSame(1, DB::table('scan_record_events')->where('scan_batch_id', $body['session_id'])->count());
            $body['session_id'] = (string) Str::uuid();
            $conflict = $this->race($token, $body, [(string) Str::uuid(), (string) Str::uuid()]);
            $statuses = array_column($conflict, 'http_status');
            sort($statuses);
            $this->assertSame([201, 409], $statuses);
            $this->assertSame(1, DB::table('scan_record_events')->where('scan_batch_id', $body['session_id'])->count());
            $this->assertSame(2, DB::table('mini_app_lookup_scan_receipts')->count());
            $this->assertSame(2, DB::table('scan_batches')->where('source_type', 'LOOKUP')->count());
            $this->assertSame(0, DB::table('stock_movements')->count());
            config(['p14.shift_enabled' => true]);
            $this->app['auth']->forgetGuards();
            $this->app['tymon.jwt']->unsetToken();
            $this->app['tymon.jwt.auth']->unsetToken();
            $shift = $this->postJson('/api/v1/mini-app/work-shifts/start', ['warehouse_id' => $warehouse->id],
                ['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.shift_id');
            $body['session_id'] = (string) Str::uuid();
            $key = (string) Str::uuid();
            $tracked = $this->race($token, $body, [$key, $key], $shift);
            $this->assertSame([201, 201], array_column($tracked, 'http_status'));
            $this->assertSame($tracked[0]['event_id'], $tracked[1]['event_id']);
            $body['session_id'] = (string) Str::uuid();
            $body['raw_code'] = 'LOOKUP-CONCURRENT-MISSING';
            $key = (string) Str::uuid();
            $rejected = $this->race($token, $body, [$key, $key], $shift);
            $this->assertSame([404, 404], array_column($rejected, 'http_status'));
            $this->assertSame(['REJECTED', 'REJECTED'], array_column($rejected, 'state'));
            $this->assertDatabaseHas('mini_app_lookup_scan_receipts', ['request_id' => $key, 'state' => 'REJECTED']);
            $this->assertSame(4, DB::table('mini_app_lookup_scan_receipts')->count());
            $this->assertSame(3, DB::table('scan_batches')->where('source_type', 'LOOKUP')->count());
            $this->assertSame(2, DB::table('p14_shift_operations')->where('shift_id', $shift)->count());
            $this->assertDatabaseHas('mini_app_work_shifts', ['shift_id' => $shift, 'version' => 3]);
            $this->assertSame(0, DB::table('stock_movements')->count());
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS lookup_test_delay ON mini_app_lookup_scan_receipts');
            DB::unprepared('DROP FUNCTION IF EXISTS lookup_test_delay()');
        }
    }

    private function race(string $token, array $body, array $keys, ?string $shift = null): array
    {
        $barrier = tempnam(sys_get_temp_dir(), 'hn-lookup-race-');
        unlink($barrier);
        $processes = [];
        $environment = ['LOOKUP_CONCURRENCY_TEST' => '1', 'APP_ENV' => 'testing',
            'P14_SHIFT_ENABLED' => $shift === null ? 'false' : 'true',
            'APP_URL' => 'https://khohoanamdev.lptech.info.vn',
            'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'hn_lookup_test_20261129', 'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '55437', 'DB_USERNAME' => 'hn_fcm_test', 'DB_PASSWORD' => '', 'DB_SSLMODE' => 'disable',
            'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync',
            'JWT_SECRET' => (string) config('jwt.secret'), 'APP_KEY' => (string) config('app.key')];
        try {
            foreach ($keys as $key) {
                $process = new Process([PHP_BINARY, 'tests/Support/lookup-command-worker.php'], base_path(), $environment, null, 90);
                $process->setInput(json_encode(compact('token', 'body', 'key', 'barrier', 'shift'), JSON_THROW_ON_ERROR));
                $process->start();
                $processes[] = $process;
            }
            touch($barrier);
            $results = [];
            foreach ($processes as $process) {
                $this->assertSame(0, $process->wait(), 'Disposable lookup child failed; no credentials exported.');
                $results[] = json_decode($process->getOutput(), true, 32, JSON_THROW_ON_ERROR);
            }

            return $results;
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
            if (is_file($barrier)) {
                unlink($barrier);
            }
        }
    }
}
