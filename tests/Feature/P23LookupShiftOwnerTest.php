<?php

namespace Tests\Feature;

use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Auth\Models\Permission;
use Modules\Auth\Models\Role;
use Modules\Auth\Models\User;
use Modules\Warehouse\Http\Controllers\LookupScanSessionController;
use Modules\Warehouse\Models\Sku;
use Tests\Feature\Concerns\InteractsWithBrowserSession;
use Tests\Feature\Concerns\PreparesOutboundFixtures;
use Tests\TestCase;

class P23LookupShiftOwnerTest extends TestCase
{
    use InteractsWithBrowserSession, PreparesOutboundFixtures, RefreshDatabase;

    private const PATH = '/api/v1/mini-app/scan-sessions/lookup';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(now()->startOfSecond());
        config(['app.url' => 'https://khohoanamdev.lptech.info.vn', 'p14.shift_enabled' => true,
            'p14.shift_drain_enabled' => false, 'p14.recovery_enabled' => false]);
        LookupOwnerTamper::$mode = '';
    }

    public function test_tracked_rejection_commits_native_receipt_once_and_get_never_regresses_to_unknown(): void
    {
        $f = $this->fixture();
        $body = $this->body($f, false);
        $key = (string) Str::uuid();
        $before = $this->inventory();
        $post = $this->postJson(self::PATH, $body, $this->headers($f, $key))->assertNotFound()
            ->assertJsonPath('error.code', 'LOOKUP_TARGET_NOT_FOUND')
            ->assertJsonPath('data.receipt.state', 'REJECTED')
            ->assertJsonPath('meta.owner_revision', 'lookup-shift-owner-r2');
        $get = $this->getJson($this->receiptUrl($f, $key), $this->headers($f))->assertOk()
            ->assertJsonPath('data.receipt.state', 'REJECTED')->assertJsonPath('data.receipt.request_id', $key);
        $this->assertSame('"'.hash('sha256', $post->getContent()).'"', $post->headers->get('ETag'));
        $this->assertSame('"'.hash('sha256', $get->getContent()).'"', $get->headers->get('ETag'));
        $this->postJson(self::PATH, $body, $this->headers($f, $key))->assertNotFound()->assertHeader('Idempotent-Replay', 'true');
        $this->assertDatabaseCount('mini_app_lookup_scan_receipts', 1);
        $this->assertDatabaseCount('scan_batches', 0);
        $this->assertDatabaseCount('scan_record_events', 0);
        $this->assertDatabaseHas('p14_shift_operations', ['shift_id' => $f['shift'], 'request_id' => $key, 'operation' => 'OWNER_REJECTED']);
        $this->assertDatabaseCount('p14_shift_operations', 1);
        $this->assertDatabaseHas('mini_app_work_shifts', ['shift_id' => $f['shift'], 'version' => 2, 'ended_at' => null]);
        $this->assertSame($before, $this->inventory());
        $this->example('TRACKED_POST_REJECTED.json', $post);
        $this->example('TRACKED_GET_REJECTED.json', $get);
    }

    public function test_tracked_success_and_replay_keep_one_batch_event_receipt_journal_and_no_stock_effect(): void
    {
        $f = $this->fixture();
        $body = $this->body($f);
        $key = (string) Str::uuid();
        $before = $this->inventory();
        $post = $this->postJson(self::PATH, $body, $this->headers($f, $key))->assertCreated()
            ->assertJsonPath('data.receipt.state', 'SUCCEEDED')->assertJsonPath('data.receipt.stock_effect', 'NONE');
        $replay = $this->postJson(self::PATH, $body, $this->headers($f, $key))->assertCreated()->assertHeader('Idempotent-Replay', 'true');
        $this->assertSame($post->json('data'), $replay->json('data'));
        $get = $this->getJson($this->receiptUrl($f, $key), $this->headers($f))->assertOk()->assertJsonPath('data.receipt.state', 'SUCCEEDED');
        foreach (['mini_app_lookup_scan_receipts', 'scan_batches', 'scan_record_events', 'p14_shift_operations'] as $table) {
            $this->assertDatabaseCount($table, 1);
        }
        $this->assertDatabaseHas('mini_app_work_shifts', ['shift_id' => $f['shift'], 'version' => 2]);
        $this->assertSame($before, $this->inventory());
        $this->example('TRACKED_POST_SUCCEEDED.json', $post);
        $this->example('TRACKED_GET_SUCCEEDED.json', $get);
    }

    public function test_untracked_success_and_rejection_keep_owner_protocol_without_a_shift_journal(): void
    {
        $f = $this->fixture(false);
        foreach ([true, false] as $success) {
            $key = (string) Str::uuid();
            $post = $this->postJson(self::PATH, $this->body($f, $success), $this->headers($f, $key));
            $this->assertSame($success ? 201 : 404, $post->status());
            $this->getJson($this->receiptUrl($f, $key), $this->headers($f))->assertOk()
                ->assertJsonPath('data.receipt.state', $success ? 'SUCCEEDED' : 'REJECTED');
        }
        $this->assertDatabaseCount('mini_app_lookup_scan_receipts', 2);
        $this->assertDatabaseCount('scan_batches', 1);
        $this->assertDatabaseCount('p14_shift_operations', 0);
        $this->assertDatabaseCount('mini_app_work_shifts', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_unknown_is_isolated_and_independent_intents_do_not_manufacture_its_outcome(): void
    {
        $f = $this->fixture();
        $unknown = (string) Str::uuid(); // Synthetic missing key, never the live c183... key.
        $this->getJson($this->receiptUrl($f, $unknown), $this->headers($f))->assertOk()
            ->assertJsonPath('data.receipt.state', 'UNKNOWN')->assertJsonPath('data.receipt.retry_policy', 'CHECK_ONLY')
            ->assertJsonPath('meta.intent_isolation_contract', 'lookup-intent-isolation-v1');
        $one = $this->body($f);
        $two = $this->body($f, false);
        $this->postJson(self::PATH, $one, $this->headers($f, (string) Str::uuid()))->assertCreated();
        $this->postJson(self::PATH, $two, $this->headers($f, (string) Str::uuid()))->assertNotFound();
        $this->getJson($this->receiptUrl($f, $unknown), $this->headers($f))->assertOk()
            ->assertJsonPath('data.receipt.state', 'UNKNOWN')->assertJsonPath('data.receipt.retry_policy', 'CHECK_ONLY');
        $this->assertDatabaseMissing('mini_app_lookup_scan_receipts', ['request_id' => $unknown]);
        $this->assertDatabaseCount('mini_app_lookup_scan_receipts', 2);
        $this->assertNotSame($one['session_id'], $two['session_id']);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_changed_body_or_session_cannot_rekey_an_existing_tracked_command(): void
    {
        $f = $this->fixture();
        $body = $this->body($f);
        $key = (string) Str::uuid();
        $this->postJson(self::PATH, $body, $this->headers($f, $key))->assertCreated();
        $this->postJson(self::PATH, array_replace($body, ['input_method' => 'IMAGE']), $this->headers($f, $key))
            ->assertConflict()->assertJsonPath('error.code', 'SHIFT_REQUEST_CONFLICT');
        $this->postJson(self::PATH, array_replace($body, ['session_id' => (string) Str::uuid()]), $this->headers($f, $key))->assertConflict();
        $this->assertDatabaseCount('mini_app_lookup_scan_receipts', 1);
        $this->assertDatabaseCount('p14_shift_operations', 1);
    }

    public function test_missing_identity_foreign_scope_and_ended_shift_still_fail_before_admission(): void
    {
        $f = $this->fixture();
        $body = $this->body($f);
        $this->postJson(self::PATH, $body, $this->headers($f))->assertStatus(428);
        $h = $this->headers($f, (string) Str::uuid());
        $h['X-Work-Shift-ID'] = (string) Str::uuid();
        $this->postJson(self::PATH, $body, $h)->assertNotFound()->assertJsonPath('error.code', 'SHIFT_NOT_FOUND');
        $this->postJson(self::PATH, array_replace($body, ['warehouse_id' => (string) Str::uuid()]), $this->headers($f, (string) Str::uuid()))
            ->assertConflict()->assertJsonPath('error.code', 'WAREHOUSE_CONTEXT_MISMATCH');
        DB::table('mini_app_work_shifts')->where('shift_id', $f['shift'])->update(['ended_at' => now()]);
        $this->postJson(self::PATH, $body, $this->headers($f, (string) Str::uuid()))->assertConflict()->assertJsonPath('error.code', 'SHIFT_NOT_ACTIVE');
        $this->assertDatabaseCount('mini_app_lookup_scan_receipts', 0);
    }

    public function test_draining_keeps_terminal_owner_receipts_and_disabled_tracked_family_cannot_bypass_fence(): void
    {
        $f = $this->fixture();
        config(['p14.shift_enabled' => false, 'p14.shift_drain_enabled' => true]);
        $this->postJson(self::PATH, $this->body($f, false), $this->headers($f, (string) Str::uuid()))->assertNotFound()
            ->assertJsonPath('data.receipt.state', 'REJECTED');
        config(['p14.shift_drain_enabled' => false]);
        $this->postJson(self::PATH, $this->body($f), $this->headers($f, (string) Str::uuid()))->assertStatus(503)
            ->assertJsonPath('error.code', 'P14_SHIFT_NOT_ENABLED');
        $this->assertDatabaseCount('mini_app_lookup_scan_receipts', 1);
    }

    public function test_forged_or_wrong_scope_native_receipts_are_rolled_back_not_accepted(): void
    {
        $f = $this->fixture();
        app('router')->pushMiddlewareToGroup('api', LookupOwnerTamper::class);
        foreach (['receipt_key', 'receipt_session', 'receipt_warehouse', 'receipt_state', 'native_family', 'native_hash', 'missing_event'] as $mode) {
            LookupOwnerTamper::$mode = $mode;
            $this->postJson(self::PATH, $this->body($f), $this->headers($f, (string) Str::uuid()))->assertStatus(502)
                ->assertJsonPath('error.code', 'SHIFT_OWNER_RECEIPT_INVALID');
            foreach (['mini_app_lookup_scan_receipts', 'scan_batches', 'scan_record_events', 'p14_shift_operations'] as $table) {
                $this->assertDatabaseCount($table, 0);
            }
        }
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseHas('mini_app_work_shifts', ['shift_id' => $f['shift'], 'version' => 1]);
    }

    public function test_deferring_unknown_does_not_let_pending_local_work_be_declared_clean_for_end(): void
    {
        $f = $this->fixture();
        $unknown = (string) Str::uuid();
        $check = $this->getJson('/api/v1/mini-app/work-shifts/'.$f['shift'].'/close-check?warehouse_id='.$f['warehouse']->id, $this->headers($f))->assertOk();
        $this->postJson('/api/v1/mini-app/work-shifts/'.$f['shift'].'/end', ['warehouse_id' => $f['warehouse']->id,
            'check_token' => $check->json('data.check_token'), 'local_state' => 'UNKNOWN', 'pending_request_ids' => [$unknown]],
            $this->headers($f) + ['Idempotency-Key' => (string) Str::uuid(), 'If-Match' => $check->headers->get('ETag')])
            ->assertConflict()->assertJsonPath('error.code', 'SHIFT_LOCAL_WORK_PENDING');
        $this->assertDatabaseMissing('mini_app_lookup_scan_receipts', ['request_id' => $unknown]);
        $this->assertDatabaseHas('mini_app_work_shifts', ['shift_id' => $f['shift'], 'ended_at' => null]);
    }

    public function test_pending_native_response_stays_pending_and_is_never_fabricated_as_rejected(): void
    {
        $f = $this->fixture();
        $body = $this->body($f);
        $key = (string) Str::uuid();
        $family = DB::table('mini_app_work_shifts')->where('shift_id', $f['shift'])->value('auth_session_id');
        DB::table('mini_app_lookup_scan_receipts')->insert(['request_id' => $key, 'actor_id' => $f['user']->user_id,
            'auth_session_id' => $family, 'warehouse_id' => $f['warehouse']->id, 'session_id' => $body['session_id'],
            'request_hash' => LookupScanSessionController::requestHash($body),
            'state' => 'PROCESSING', 'recorded_at' => now()->utc()->format('Y-m-d H:i:s.uP')]);
        $this->postJson(self::PATH, $body, $this->headers($f, $key))->assertStatus(202)->assertJsonPath('data.receipt.state', 'PROCESSING');
        $this->getJson($this->receiptUrl($f, $key), $this->headers($f))->assertOk()->assertJsonPath('data.receipt.state', 'PROCESSING')
            ->assertJsonPath('data.receipt.retry_policy', 'CHECK_ONLY');
        $this->assertDatabaseHas('p14_shift_operations', ['request_id' => $key, 'operation' => 'PENDING_OWNER_RESULT']);
        $this->assertDatabaseCount('scan_batches', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_another_actor_cannot_use_the_shift_or_read_the_receipt_of_the_original_actor(): void
    {
        $f = $this->fixture();
        $other = $this->fixture();
        $key = (string) Str::uuid();
        $headers = $this->headers($other, $key);
        $headers['X-Work-Shift-ID'] = $f['shift'];
        $this->postJson(self::PATH, $this->body($other), $headers)->assertNotFound()->assertJsonPath('error.code', 'SHIFT_NOT_FOUND');
        $this->assertDatabaseCount('mini_app_lookup_scan_receipts', 0);
        $this->postJson(self::PATH, $this->body($f), $this->headers($f, $key))->assertCreated();
        $this->getJson($this->receiptUrl($other, $key), $this->headers($other))->assertOk()
            ->assertJsonPath('data.receipt.state', 'UNKNOWN')->assertJsonPath('data.target', null);
        $this->assertDatabaseCount('mini_app_lookup_scan_receipts', 1);
    }

    private function fixture(bool $tracked = true): array
    {
        config(['p14.shift_enabled' => $tracked]);
        $warehouse = $this->warehouseFixture();
        $secret = bin2hex(random_bytes(24));
        $name = 'lookup_owner_'.Str::lower(Str::random(8));
        $user = User::create(['username' => $name, 'email' => $name.'@example.test', 'display_name' => 'Lookup owner TEST',
            'password_hash' => Hash::make($secret), 'status' => 'ACTIVE', 'version' => 1]);
        $role = Role::create(['role_code' => strtoupper($name), 'role_name' => 'Lookup owner TEST', 'scope_type' => 'WAREHOUSE', 'status' => 'ACTIVE']);
        $user->roles()->attach($role->role_id, ['user_role_id' => (string) Str::uuid(), 'scope_ref' => $warehouse->id]);
        foreach (['history.read', 'inventory.view', 'sku.view', 'inventory.trace', 'iam.user.view'] as $key) {
            $p = Permission::firstOrCreate(['permission_key' => $key], ['permission_name' => $key, 'scope_type' => 'FUNCTION', 'status' => 'ACTIVE']);
            $role->permissions()->attach($p->permission_id, ['role_permission_id' => (string) Str::uuid()]);
        }
        $token = $this->browserLogin($user->email, $secret)->assertOk()->json('data.access_token');
        $this->headers(['token' => $token, 'shift' => null]);
        $token = $this->postJson('/api/v1/auth/switch-context', ['context_type' => 'WAREHOUSE', 'context_id' => $warehouse->id],
            ['Authorization' => 'Bearer '.$token])->assertOk()->json('data.access_token');
        $shift = null;
        if ($tracked) {
            $shift = $this->postJson('/api/v1/mini-app/work-shifts/start', ['warehouse_id' => $warehouse->id],
                $this->headers(compact('token', 'shift')) + ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.shift_id');
        }
        $sku = Sku::where('sku_code', 'LOOKUP-OWNER-TEST')->first() ?? $this->productSkuFixture('LOOKUP-OWNER-TEST');

        return compact('user', 'role', 'token', 'warehouse', 'shift', 'sku');
    }

    private function body(array $f, bool $known = true): array
    {
        return ['warehouse_id' => $f['warehouse']->id, 'session_id' => (string) Str::uuid(),
            'raw_code' => $known ? $f['sku']->sku_code : 'LOOKUP-OWNER-NOT-FOUND', 'input_method' => 'MANUAL', 'code_type' => null,
            'device_timing' => ['started_at' => now()->subSeconds(5)->utc()->toISOString(),
                'decoded_at' => now()->subSecond()->utc()->toISOString(), 'ended_at' => now()->subSecond()->utc()->toISOString()]];
    }

    private function headers(array $f, ?string $key = null): array
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();

        return ['Authorization' => 'Bearer '.$f['token'], 'X-Lookup-Scan-Contract' => 'mini-app-lookup-scan-v1']
            + ($f['shift'] === null ? [] : ['X-Work-Shift-ID' => $f['shift']])
            + ($key === null ? [] : ['X-Request-ID' => $key, 'Idempotency-Key' => $key]);
    }

    private function receiptUrl(array $f, string $key): string
    {
        return self::PATH.'/requests/'.$key.'?warehouse_id='.$f['warehouse']->id;
    }

    private function inventory(): array
    {
        $r = [];
        foreach (['stock_documents', 'stock_document_lines', 'stock_movements', 'inventory_balances', 'item_instances', 'outbound_item_matches', 'mini_app_drafts', 'mini_app_draft_receipts'] as $t) {
            $rows = DB::table($t)->get()->map(fn ($v) => json_encode($v))->all();
            sort($rows);
            $r[$t] = hash('sha256', json_encode($rows));
        }

        return $r;
    }

    private function example(string $name, $response): void
    {
        $dir = getenv('LOOKUP_OWNER_EVIDENCE_DIR');
        if (is_string($dir) && $dir !== '' && app()->environment('testing')) {
            file_put_contents($dir.'/'.$name, json_encode(['evidence_kind' => 'ISOLATED_P14_OWNER_FIXTURE_NOT_LIVE_HTTP',
                'http_status' => $response->status(), 'body' => $response->json()], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
    }
}

class LookupOwnerTamper
{
    public static string $mode = '';

    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        $data = $response->getData(true);
        $key = $request->header('Idempotency-Key');
        switch (self::$mode) {
            case 'receipt_key': $data['data']['receipt']['request_id'] = (string) Str::uuid();
                break;
            case 'receipt_session': $data['data']['receipt']['session_id'] = (string) Str::uuid();
                break;
            case 'receipt_warehouse': $data['data']['receipt']['warehouse_id'] = (string) Str::uuid();
                break;
            case 'receipt_state': $data['data']['receipt']['state'] = 'REJECTED';
                break;
            case 'native_family': DB::table('mini_app_lookup_scan_receipts')->where('request_id', $key)->update(['auth_session_id' => (string) Str::uuid()]);
                break;
            case 'native_hash': DB::table('mini_app_lookup_scan_receipts')->where('request_id', $key)->update(['request_hash' => str_repeat('0', 64)]);
                break;
            case 'missing_event': DB::table('scan_record_events')->where('scan_batch_id', $request->input('session_id'))->delete();
                break;
        }

        return $response->setData($data);
    }
}
