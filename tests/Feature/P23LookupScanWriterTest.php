<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Auth\Models\Permission;
use Modules\Auth\Models\RefreshToken;
use Modules\Auth\Models\Role;
use Modules\Auth\Models\User;
use Modules\Warehouse\Models\Warehouse;
use Tests\Feature\Concerns\InteractsWithBrowserSession;
use Tests\Feature\Concerns\PreparesOutboundFixtures;
use Tests\TestCase;

class P23LookupScanWriterTest extends TestCase
{
    use InteractsWithBrowserSession, PreparesOutboundFixtures, RefreshDatabase;

    private const PATH = '/api/v1/mini-app/scan-sessions/lookup';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['app.url' => 'https://khohoanamdev.lptech.info.vn']);
        $this->travelTo(now()->startOfSecond());
    }

    public function test_atomic_lookup_receipt_replay_and_r3_read_do_not_mutate_inventory(): void
    {
        $f = $this->fixture();
        $body = $this->body($f);
        $key = (string) Str::uuid();
        $before = $this->inventory();
        $r = $this->postJson(self::PATH, $body, $this->headers($f, $key))->assertCreated()
            ->assertJsonPath('data.receipt.state', 'SUCCEEDED')->assertJsonPath('data.receipt.session_id', $body['session_id'])
            ->assertJsonPath('data.receipt.stock_effect', 'NONE')->assertJsonPath('data.target.kind', 'SKU')
            ->assertJsonPath('data.target.id', $f['sku']->sku_id)->assertHeader('Idempotent-Replay', 'false');
        $this->example('POST_SUCCEEDED.json', $r);
        $again = $this->postJson(self::PATH, $body, $this->headers($f, $key))->assertCreated()->assertHeader('Idempotent-Replay', 'true');
        $this->assertSame($r->json('data'), $again->json('data'));
        $get = $this->getJson(self::PATH.'/requests/'.$key.'?warehouse_id='.$f['warehouse']->id, $this->headers($f))
            ->assertOk()->assertJsonPath('data.receipt.state', 'SUCCEEDED');
        $this->example('GET_RECEIPT_SUCCEEDED.json', $get);
        $session = $body['session_id'];
        $detail = $this->getJson($this->detail($f, $session), $this->headers($f, r3: true))->assertOk()
            ->assertJsonPath('meta.p23_revision', 'p23-session-evidence-r3')
            ->assertJsonPath('data.p23.batch.sourceType', 'LOOKUP')
            ->assertJsonPath('data.p23.batch.status', 'COMPLETED')
            ->assertJsonPath('data.p23.batch.scanners.0.userId', $f['user']->user_id)
            ->assertJsonPath('data.p23.batch.scanners.0.displayName', 'Lookup TEST operator')
            ->assertJsonPath('data.p23.batch.fieldSources.startedAt.status', 'CLIENT_REPORTED_NOT_SERVER_ATTESTED')
            ->assertJsonPath('data.p23.events.0.status', 'RESOLVED')
            ->assertJsonPath('data.p23.events.0.acceptanceStatus', 'RESOLVED_NOT_ACCEPTED')
            ->assertJsonPath('data.p23.events.0.quantity', null)
            ->assertJsonPath('data.p23.events.0.targetSnapshot.skuCode', 'LOOKUP-TEST-SKU')
            ->assertJsonPath('data.p23.summary.resolvedLookupCodes.value', 1)
            ->assertJsonPath('data.p23.summary.verifiedValidCodes.value', null)
            ->assertJsonCount(0, 'data.p23.relatedDocuments');
        $this->assertSame(now()->utc()->toISOString(), $detail->json('data.p23.events.0.occurredAt'));
        $this->example('DETAIL_R3_LOOKUP.json', $detail);
        $list = $this->getJson($this->list($f), $this->headers($f, r3: true))->assertOk()
            ->assertJsonPath('meta.revision', 'p23-session-evidence-r3')->assertJsonPath('data.0.sessionId', $session);
        $this->example('LIST_R3_LOOKUP.json', $list);
        $this->assertSame($before, $this->inventory());
        $this->assertSame(1, DB::table('mini_app_lookup_scan_receipts')->count());
        $this->assertSame(1, DB::table('scan_batches')->where('source_type', 'LOOKUP')->count());
        $this->assertSame(1, DB::table('scan_record_events')->where('scan_batch_id', $session)->count());
    }

    public function test_changed_body_or_session_cannot_reuse_a_key_and_same_session_cannot_use_another_key(): void
    {
        $f = $this->fixture();
        $b = $this->body($f);
        $key = (string) Str::uuid();
        $this->postJson(self::PATH, $b, $this->headers($f, $key))->assertCreated();
        $this->postJson(self::PATH, array_replace($b, ['input_method' => 'MANUAL']), $this->headers($f, $key))
            ->assertStatus(409)->assertJsonPath('error.code', 'LOOKUP_IDEMPOTENCY_CONFLICT');
        $this->postJson(self::PATH, array_replace($b, ['session_id' => (string) Str::uuid()]), $this->headers($f, $key))->assertStatus(409);
        $this->postJson(self::PATH, $b, $this->headers($f, (string) Str::uuid()))->assertStatus(409)
            ->assertJsonPath('error.code', 'LOOKUP_SESSION_ID_CONFLICT');
        $this->assertSame(1, DB::table('scan_batches')->where('source_type', 'LOOKUP')->count());
    }

    public function test_rejected_observation_has_durable_safe_receipt_and_no_batch_or_event(): void
    {
        $f = $this->fixture();
        $b = array_replace($this->body($f), ['raw_code' => 'mailto:private@example.test?token=secret']);
        $key = (string) Str::uuid();
        $r = $this->postJson(self::PATH, $b, $this->headers($f, $key))->assertStatus(422)
            ->assertJsonPath('data.receipt.state', 'REJECTED')->assertJsonPath('data.receipt.error_code', 'LOOKUP_CODE_FORMAT_UNSAFE');
        $this->assertStringNotContainsString('private@example', $r->getContent());
        $this->assertNull(DB::table('mini_app_lookup_scan_receipts')->value('raw_code'));
        $this->postJson(self::PATH, $b, $this->headers($f, $key))->assertStatus(422)->assertHeader('Idempotent-Replay', 'true');
        $get = $this->getJson(self::PATH.'/requests/'.$key.'?warehouse_id='.$f['warehouse']->id, $this->headers($f))
            ->assertOk()->assertJsonPath('data.receipt.state', 'REJECTED');
        $this->example('POST_REJECTED.json', $r);
        $this->example('GET_RECEIPT_REJECTED.json', $get);
        $this->assertSame(0, DB::table('scan_batches')->where('source_type', 'LOOKUP')->count());
        $this->assertSame(0, DB::table('scan_record_events')->count());
    }

    public function test_unknown_is_check_only_and_never_a_license_to_create_another_observation(): void
    {
        $f = $this->fixture();
        $r = $this->getJson(self::PATH.'/requests/'.Str::uuid().'?warehouse_id='.$f['warehouse']->id, $this->headers($f))
            ->assertOk()->assertJsonPath('data.receipt.state', 'UNKNOWN')->assertJsonPath('data.receipt.retry_policy', 'CHECK_ONLY');
        $this->example('GET_RECEIPT_UNKNOWN.json', $r);
        $this->assertDatabaseCount('mini_app_lookup_scan_receipts', 0);
    }

    public function test_device_clock_is_preserved_with_provenance_and_invalid_or_future_ranges_are_rejected(): void
    {
        $f = $this->fixture();
        foreach ([['started_at' => '2026-11-29 10:00:00'], ['decoded_at' => now()->addHours(7)->toISOString()],
            ['ended_at' => now()->subHours(1)->toISOString()], ['started_at' => '2026-02-30T10:00:00+07:00']] as $change) {
            $b = $this->body($f);
            $b['device_timing'] = array_replace($b['device_timing'], $change);
            $this->postJson(self::PATH, $b, $this->headers($f, (string) Str::uuid()))->assertStatus(422)
                ->assertJsonPath('data.receipt.state', 'REJECTED')->assertJsonPath('data.receipt.error_code', 'LOOKUP_DEVICE_TIMING_INVALID');
        }
        $b = $this->body($f);
        $b['device_timing'] = ['started_at' => now()->subSeconds(9)->setTimezone('Asia/Ho_Chi_Minh')->toIso8601String(),
            'decoded_at' => now()->subSeconds(1)->utc()->toISOString(), 'ended_at' => now()->subSeconds(1)->utc()->toISOString()];
        $this->postJson(self::PATH, $b, $this->headers($f, (string) Str::uuid()))->assertCreated();
        $this->getJson($this->detail($f, $b['session_id']), $this->headers($f, r3: true))->assertOk()
            ->assertJsonPath('data.p23.batch.startedAt', now()->subSeconds(9)->utc()->toISOString())
            ->assertJsonPath('data.p23.events.0.scannedAt', now()->subSeconds(1)->utc()->toISOString());
    }

    public function test_unknown_manual_code_type_is_null_not_faked_as_qr(): void
    {
        $f = $this->fixture();
        $b = array_replace($this->body($f), ['input_method' => 'MANUAL', 'code_type' => null]);
        $this->postJson(self::PATH, $b, $this->headers($f, (string) Str::uuid()))->assertCreated();
        $this->getJson($this->detail($f, $b['session_id']), $this->headers($f, r3: true))->assertOk()
            ->assertJsonPath('data.p23.events.0.codeType', null)->assertJsonPath('data.p23.events.0.inputMethod', 'MANUAL')
            ->assertJsonPath('data.p23.events.0.fieldSources.codeType.status', 'NOT_RECORDED');
    }

    public function test_server_snapshot_survives_master_change_but_read_permissions_and_names_still_redact(): void
    {
        $f = $this->fixture();
        $b = $this->body($f);
        $this->postJson(self::PATH, $b, $this->headers($f, (string) Str::uuid()))->assertCreated();
        $f['sku']->update(['sku_name' => 'Changed current name']);
        $f['user']->update(['display_name' => 'Changed current person']);
        $this->getJson($this->detail($f, $b['session_id']), $this->headers($f, r3: true))->assertOk()
            ->assertJsonPath('data.p23.events.0.sku.name', 'Product outbound test')
            ->assertJsonPath('data.p23.events.0.actor.displayName', 'Lookup TEST operator');
        $f['role']->permissions()->detach(Permission::whereIn('permission_key', ['sku.view', 'iam.user.view'])->pluck('permission_id'));
        // Mirror the IAM owner's committed version bump which invalidates RBAC caches.
        $f['user']->increment('version');
        $this->getJson($this->detail($f, $b['session_id']), $this->headers($f, r3: true))->assertOk()
            ->assertJsonPath('data.p23.events.0.targetSnapshot', null)
            ->assertJsonPath('data.p23.events.0.displayCode', null)
            ->assertJsonPath('data.p23.events.0.actor.displayName', null);
    }

    public function test_new_revision_is_explicit_and_legacy_null_fields_are_not_backfilled(): void
    {
        $f = $this->fixture();
        $id = (string) Str::uuid();
        DB::table('scan_batches')->insert(['scan_batch_id' => $id, 'source_type' => 'MANUAL',
            'warehouse_id' => $f['warehouse']->id, 'created_by' => $f['user']->user_id, 'created_at' => now()]);
        $this->getJson($this->list($f), $this->headers($f))->assertOk()->assertJsonPath('meta.contract', 'mini-app-p23-read-v3');
        $headers = $this->headers($f) + ['X-Scan-Session-Contract' => 'mini-app-p23-read-v4'];
        $this->getJson($this->detail($f, $id), $headers)->assertOk()->assertJsonPath('meta.p23_revision', 'p23-session-evidence-r2');
        $this->getJson($this->detail($f, $id), $this->headers($f, r3: true))->assertOk()
            ->assertJsonPath('data.p23.batch.scanners', null)->assertJsonPath('data.p23.batch.startedAt', null)
            ->assertJsonPath('data.p23.batch.status', null);
        $this->getJson($this->list($f), $this->headers($f) + ['X-Scan-Session-Revision' => 'invented'])->assertStatus(422);
    }

    public function test_missing_identity_permission_or_foreign_warehouse_does_not_admit_a_command(): void
    {
        $f = $this->fixture();
        $b = $this->body($f);
        $this->postJson(self::PATH, $b, $this->headers($f))->assertStatus(428);
        $other = Warehouse::create(['code' => 'LOOKUP-OTHER', 'name' => 'Other', 'status' => 'INACTIVE']);
        $this->postJson(self::PATH, array_replace($b, ['warehouse_id' => $other->id]), $this->headers($f, (string) Str::uuid()))->assertStatus(403);
        $f['role']->permissions()->detach(Permission::where('permission_key', 'inventory.trace')->value('permission_id'));
        $f['user']->increment('version');
        $this->postJson(self::PATH, $b, $this->headers($f, (string) Str::uuid()))->assertForbidden();
        $this->assertDatabaseCount('mini_app_lookup_scan_receipts', 0);
    }

    public function test_unapproved_origin_is_disabled_without_changing_environment_or_data(): void
    {
        $f = $this->fixture();
        config(['app.url' => 'https://production.example.test']);
        $this->postJson(self::PATH, $this->body($f), $this->headers($f, (string) Str::uuid()))
            ->assertStatus(503)->assertJsonPath('error.code', 'LOOKUP_NOT_ENABLED');
        $this->assertDatabaseCount('mini_app_lookup_scan_receipts', 0);
    }

    public function test_auth_and_p03_session_ids_cannot_be_repurposed_as_lookup_batch_ids(): void
    {
        $f = $this->fixture();
        $family = RefreshToken::query()->where('user_id', $f['user']->user_id)->active()->value('auth_session_id');
        $this->assertNotNull($family);
        $draftScan = (string) Str::uuid();
        DB::table('mini_app_drafts')->insert(['document_id' => (string) Str::uuid(), 'actor_id' => $f['user']->user_id,
            'auth_session_id' => $family, 'warehouse_id' => $f['warehouse']->id, 'scan_session_id' => $draftScan,
            'operation' => 'INBOUND', 'status' => 'DRAFT', 'version' => 1, 'codes' => '[]', 'form' => '{}',
            'last_request_id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        $before = $this->inventory();
        foreach ([$family, $draftScan] as $notLookupSession) {
            $body = array_replace($this->body($f), ['session_id' => $notLookupSession]);
            $this->postJson(self::PATH, $body, $this->headers($f, (string) Str::uuid()))->assertStatus(409)
                ->assertJsonPath('error.code', 'LOOKUP_SESSION_ID_CONFLICT');
        }
        $this->assertDatabaseCount('mini_app_lookup_scan_receipts', 0);
        $this->assertSame($before, $this->inventory());
    }

    public function test_unexpected_fields_and_resolution_failure_are_durable_rejections(): void
    {
        $f = $this->fixture();
        foreach ([['actor_id' => (string) Str::uuid()], ['quantity' => 1], ['raw_code' => 'UNREGISTERED-LOOKUP-TEST']] as $change) {
            $r = $this->postJson(self::PATH, array_replace($this->body($f), $change), $this->headers($f, (string) Str::uuid()));
            $this->assertContains($r->status(), [404, 422]);
            $r->assertJsonPath('data.receipt.state', 'REJECTED');
        }
        $this->assertSame(0, DB::table('scan_batches')->where('source_type', 'LOOKUP')->count());
    }

    public function test_item_snapshot_requires_persisted_warehouse_provenance_and_remains_lookup_not_stock_admission(): void
    {
        $f = $this->fixture();
        $item = $this->seedItemInStock($f['sku']->sku_id);
        $serial = 'LOOKUP-TEST-SERIAL';
        DB::table('item_instances')->where('item_id', $item)->update(['serial_number' => $serial, 'item_code' => $serial]);
        $this->movement($f, $item);
        $body = array_replace($this->body($f), ['raw_code' => 'HN1|SKU=LOOKUP-TEST-SKU|ITEM='.$serial.'|SER='.$serial]);
        $before = $this->inventory();
        $this->postJson(self::PATH, $body, $this->headers($f, (string) Str::uuid()))->assertCreated()
            ->assertJsonPath('data.target.kind', 'ITEM')->assertJsonPath('data.target.id', $item);
        $response = $this->getJson($this->detail($f, $body['session_id']), $this->headers($f, r3: true))->assertOk()
            ->assertJsonPath('data.p23.events.0.targetSnapshot.serial', $serial)
            ->assertJsonPath('data.p23.events.0.targetSnapshot.itemCode', $serial)
            ->assertJsonPath('data.p23.events.0.resolvedReference.id', $item)
            ->assertJsonPath('data.p23.events.0.quantity', null)->assertJsonPath('data.p23.events.0.rawCode', null);
        $this->example('DETAIL_R3_ITEM_LOOKUP.json', $response);
        $this->assertSame($before, $this->inventory());
        $foreign = $this->seedItemInStock($f['sku']->sku_id);
        $code = DB::table('item_instances')->where('item_id', $foreign)->value('serial_number');
        $this->postJson(self::PATH, array_replace($this->body($f), ['raw_code' => $code]), $this->headers($f, (string) Str::uuid()))
            ->assertNotFound()->assertJsonPath('data.receipt.state', 'REJECTED');
        $key = DB::table('mini_app_lookup_scan_receipts')->where('session_id', $body['session_id'])->value('request_id');
        $f['role']->permissions()->detach(Permission::where('permission_key', 'item_instance.view')->value('permission_id'));
        $f['user']->increment('version');
        $this->getJson(self::PATH.'/requests/'.$key.'?warehouse_id='.$f['warehouse']->id, $this->headers($f))->assertOk()
            ->assertJsonPath('data.receipt.state', 'SUCCEEDED')->assertJsonPath('data.target', null)
            ->assertJsonPath('meta.target_availability', 'REDACTED_PERMISSION');
    }

    public function test_receipts_cannot_be_read_or_replayed_by_another_actor_or_new_auth_family(): void
    {
        $f = $this->fixture();
        $body = $this->body($f);
        $key = (string) Str::uuid();
        $this->postJson(self::PATH, $body, $this->headers($f, $key))->assertCreated();
        $other = $this->fixtureOtherActor($f);
        $this->getJson(self::PATH.'/requests/'.$key.'?warehouse_id='.$f['warehouse']->id, $this->headers($other))
            ->assertOk()->assertJsonPath('data.receipt.state', 'UNKNOWN')->assertJsonPath('data.target', null);
        $this->postJson(self::PATH, $body, $this->headers($other, $key))->assertStatus(409)
            ->assertJsonPath('error.code', 'LOOKUP_REQUEST_IDENTITY_CONFLICT');
        DB::table('mini_app_lookup_scan_receipts')->where('request_id', $key)->update(['auth_session_id' => (string) Str::uuid()]);
        $this->getJson(self::PATH.'/requests/'.$key.'?warehouse_id='.$f['warehouse']->id, $this->headers($f))
            ->assertOk()->assertJsonPath('data.receipt.state', 'UNKNOWN');
        $this->postJson(self::PATH, $body, $this->headers($f, $key))->assertStatus(409);
        $this->assertDatabaseCount('mini_app_lookup_scan_receipts', 1);
    }

    public function test_r3_keyword_paging_and_opt_in_revision_do_not_change_r2_or_legacy_fields(): void
    {
        $f = $this->fixture();
        $sessions = [];
        foreach (range(1, 3) as $n) {
            $b = $this->body($f);
            $sessions[] = $b['session_id'];
            $this->postJson(self::PATH, $b, $this->headers($f, (string) Str::uuid()))->assertCreated();
            $this->travel(1)->seconds();
        }
        $page = $this->getJson($this->list($f).'&per_page=1', $this->headers($f, r3: true))->assertOk()->assertJsonPath('meta.total', 3);
        $batchNo = $page->json('data.0.batchNo');
        $this->assertNotEmpty($batchNo);
        $this->getJson($this->list($f).'&keyword='.urlencode($batchNo), $this->headers($f, r3: true))->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.batchNo', $batchNo);
        $this->getJson($this->list($f).'&per_page=1&page=2', $this->headers($f, r3: true))->assertOk()
            ->assertJsonPath('meta.total', 3)->assertJsonCount(1, 'data');
        $this->getJson($this->list($f).'&source_type=LOOKUP&status=COMPLETED', $this->headers($f, r3: true))->assertOk()
            ->assertJsonPath('meta.total', 3)->assertJsonPath('meta.lookupFilterScope', 'VERIFIED_NEW_LOOKUP_WRITER_RECEIPTS_ONLY');
        $r2 = $this->headers($f) + ['X-Scan-Session-Contract' => 'mini-app-p23-read-v4'];
        $this->getJson($this->detail($f, $sessions[0]), $r2)->assertOk()
            ->assertJsonPath('meta.p23_revision', 'p23-session-evidence-r2')
            ->assertJsonPath('data.p23.batch.startedAt', null)->assertJsonPath('data.p23.batch.scanners', null);
    }

    public function test_broken_receipt_event_join_or_missing_source_fails_closed_without_inventing_fields(): void
    {
        $f = $this->fixture();
        $b = $this->body($f);
        $this->postJson(self::PATH, $b, $this->headers($f, (string) Str::uuid()))->assertCreated();
        DB::table('scan_record_events')->where('scan_batch_id', $b['session_id'])->update(['resolved_object_id' => (string) Str::uuid()]);
        $this->getJson($this->detail($f, $b['session_id']), $this->headers($f, r3: true))->assertStatus(503)
            ->assertJsonPath('error.code', 'P23_LOOKUP_EVIDENCE_MISMATCH');
        Schema::table('mini_app_lookup_scan_receipts', fn ($t) => $t->uuid('tenant_id')->nullable());
        $this->postJson(self::PATH, $this->body($f), $this->headers($f, (string) Str::uuid()))->assertStatus(503);
        $this->assertDatabaseCount('mini_app_lookup_scan_receipts', 1);
    }

    private function movement(array $f, string $item): void
    {
        $id = (string) Str::uuid();
        DB::table('stock_movements')->insert(['id' => $id, 'movement_no' => 'LKP-'.$id,
            'business_key' => 'LOOKUP-'.$id, 'movement_type' => 'OPENING', 'warehouse_id' => $f['warehouse']->id,
            'product_id' => $f['sku']->sku_id, 'sku_id' => $f['sku']->sku_id, 'item_id' => $item,
            'stock_status' => 'AVAILABLE', 'qty_before' => 0, 'qty_delta' => 1, 'qty_after' => 1,
            'quantity' => 1, 'created_by' => $f['user']->user_id, 'occurred_at' => now()->subHour(),
            'created_at' => now()->subHour(), 'source_type' => 'OPENING', 'source_id' => $id]);
    }

    private function fixtureOtherActor(array $f): array
    {
        $secret = bin2hex(random_bytes(24));
        $user = User::create(['username' => 'lookup_other_'.Str::lower(Str::random(8)), 'email' => Str::lower(Str::random(8)).'@example.test',
            'display_name' => 'Other TEST actor', 'password_hash' => Hash::make($secret), 'status' => 'ACTIVE', 'version' => 1]);
        $user->roles()->attach($f['role']->role_id, ['user_role_id' => (string) Str::uuid(), 'scope_ref' => $f['warehouse']->id]);
        $this->headers(['token' => '']);
        $token = $this->browserLogin($user->email, $secret)->assertOk()->json('data.access_token');
        $token = $this->postJson('/api/v1/auth/switch-context', ['context_type' => 'WAREHOUSE', 'context_id' => $f['warehouse']->id],
            ['Authorization' => 'Bearer '.$token])->assertOk()->json('data.access_token');

        return ['token' => $token, 'user' => $user, 'warehouse' => $f['warehouse'], 'role' => $f['role']];
    }

    private function fixture(): array
    {
        $warehouse = $this->warehouseFixture();
        $secret = bin2hex(random_bytes(24));
        $suffix = Str::lower(Str::random(10));
        $user = User::create(['username' => 'lookup_'.$suffix, 'email' => 'lookup_'.$suffix.'@example.test',
            'display_name' => 'Lookup TEST operator', 'password_hash' => Hash::make($secret), 'status' => 'ACTIVE', 'version' => 1]);
        $role = Role::create(['role_code' => 'LOOKUP_'.$suffix, 'role_name' => 'Lookup isolated TEST', 'scope_type' => 'WAREHOUSE', 'status' => 'ACTIVE']);
        $user->roles()->attach($role->role_id, ['user_role_id' => (string) Str::uuid(), 'scope_ref' => $warehouse->id]);
        foreach (['history.read', 'inventory.view', 'sku.view', 'inventory.trace', 'item_instance.view', 'iam.user.view'] as $key) {
            $p = Permission::firstOrCreate(['permission_key' => $key], ['permission_name' => $key, 'scope_type' => 'FUNCTION', 'status' => 'ACTIVE']);
            $role->permissions()->attach($p->permission_id, ['role_permission_id' => (string) Str::uuid()]);
        }
        $this->headers(['token' => '']);
        $token = $this->browserLogin($user->email, $secret)->assertOk()->json('data.access_token');
        $token = $this->postJson('/api/v1/auth/switch-context', ['context_type' => 'WAREHOUSE', 'context_id' => $warehouse->id],
            ['Authorization' => 'Bearer '.$token])->assertOk()->json('data.access_token');
        $sku = $this->productSkuFixture('LOOKUP-TEST-SKU');

        return compact('warehouse', 'user', 'role', 'token', 'sku');
    }

    private function body(array $f): array
    {
        return ['warehouse_id' => $f['warehouse']->id, 'session_id' => (string) Str::uuid(), 'raw_code' => $f['sku']->sku_code,
            'input_method' => 'CAMERA', 'code_type' => 'QR', 'device_timing' => [
                'started_at' => now()->subSeconds(6)->utc()->toISOString(), 'decoded_at' => now()->subSeconds(1)->utc()->toISOString(),
                'ended_at' => now()->subSeconds(1)->utc()->toISOString()]];
    }

    private function headers(array $f, ?string $key = null, bool $r3 = false): array
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();

        return ['Authorization' => 'Bearer '.$f['token'], 'X-Lookup-Scan-Contract' => 'mini-app-lookup-scan-v1']
            + ($key === null ? [] : ['Idempotency-Key' => $key, 'X-Request-ID' => $key])
            + ($r3 ? ['X-Scan-Session-Contract' => 'mini-app-p23-read-v4', 'X-Scan-Session-Revision' => 'p23-session-evidence-r3'] : []);
    }

    private function detail(array $f, string $id): string
    {
        return '/api/v1/mini-app/history/scan-sessions/'.$id.'?warehouse_id='.$f['warehouse']->id;
    }

    private function list(array $f): string
    {
        return '/api/v1/mini-app/scan-sessions?warehouse_id='.$f['warehouse']->id;
    }

    private function inventory(): array
    {
        $result = [];
        foreach (['stock_documents', 'stock_document_lines', 'stock_movements', 'inventory_balances', 'item_instances', 'outbound_item_matches', 'mini_app_drafts', 'mini_app_draft_receipts'] as $name) {
            $rows = DB::table($name)->get()->map(fn ($row) => json_encode($row))->all();
            sort($rows);
            $result[$name] = hash('sha256', json_encode($rows));
        }

        return $result;
    }

    private function example(string $name, $response): void
    {
        $dir = getenv('LOOKUP_EVIDENCE_DIR');
        if (is_string($dir) && $dir !== '' && app()->environment('testing')) {
            file_put_contents($dir.'/'.$name, json_encode(['evidence_kind' => 'ISOLATED_TEST_FIXTURE_NOT_DEV_HTTP',
                'http_status' => $response->status(), 'body' => $response->json()], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
    }
}
