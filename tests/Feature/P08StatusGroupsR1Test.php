<?php

namespace Tests\Feature;

use App\Support\DocumentTimestamp;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\AuditLog\Models\AuditLog;
use Modules\Auth\Models\Permission;
use Modules\Auth\Models\Role;
use Modules\Auth\Models\User;
use Modules\Warehouse\Models\Warehouse;
use Modules\Warehouse\Support\HistoryTimestamp;
use Modules\Warehouse\Support\P08StatusGroups as Groups;
use Modules\Warehouse\Support\WarrantyCasePii;
use Modules\Warehouse\Support\WarrantyWarehouseScope;
use Tests\Feature\Concerns\InteractsWithBrowserSession;
use Tests\Feature\Concerns\PreparesOutboundFixtures;
use Tests\TestCase;

/** No live account/token or business data. Both drivers are disposable and guarded before refresh. */
class P08StatusGroupsR1Test extends TestCase
{
    use InteractsWithBrowserSession, PreparesOutboundFixtures, RefreshDatabase;

    private const RIGHTS = ['history.read', 'inbound.view', 'outbound.view', 'documents.read', 'inventory.view', 'inventory.trace', 'warranty.view'];

    protected function setUp(): void
    {
        $app = $this->createApplication();
        $driver = $app['config']->get('database.default');
        $db = $app['config']->get('database.connections.'.$driver);
        $safe = $app['config']->get('app.env') === 'testing' && empty($db['url'])
            && (($db['driver'] === 'sqlite' && $db['database'] === ':memory:')
                || ($db['driver'] === 'pgsql' && $db['host'] === '127.0.0.1' && (int) $db['port'] === 55439
                    && $db['database'] === 'p12_contract_test' && $db['username'] === 'hn_p08_status_test'));
        $app->flush();
        if (! $safe) {
            throw new \LogicException('R1 requires memory or the dedicated owned localhost55439 test cluster.');
        }
        parent::setUp();
        Http::preventStrayRequests();
        config(['app.url' => 'https://khohoanamdev.lptech.info.vn', 'notification_delivery.tier' => 'dev-test']);
        $this->travelTo(now('UTC')->setDate(2026, 12, 1)->setTime(12, 0, 0));
    }

    public function test_legacy_raw_status_remains_exact_and_group_query_requires_opt_in(): void
    {
        $f = $this->actor();
        [$doc] = $this->document($f, 'SCANNING', true);
        $legacy = $this->getJson($this->url($f, ['source' => 'DOCUMENT', 'status' => 'SCANNING']), $this->headers($f, false))->assertOk()->assertJsonPath('meta.total', 1);
        $this->assertArrayNotHasKey('status_filter_contract', $legacy->json('meta'));
        $this->assertArrayNotHasKey('status_group_evidence', $legacy->json('data.0'));
        $this->fixture('LEGACY_RAW_STATUS_200.json', $legacy);
        $this->getJson($this->url($f, ['status' => 'WAITING_WEB']), $this->headers($f, false))->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson($this->url($f, ['status_group' => 'WAITING_WEB']), $this->headers($f, false))->assertStatus(422)->assertJsonPath('error.code', 'HISTORY_UNKNOWN_FILTER');
    }

    public function test_discovery_and_waiting_need_exact_persisted_handoff_and_latest_global_event(): void
    {
        $f = $this->actor();
        [$doc, $event] = $this->document($f, 'SCANNING', true);
        $this->document($f, 'SCANNING', false);
        $before = $this->protected();
        $r = $this->getJson($this->url($f, ['business' => 'INBOUND', 'status_group' => 'WAITING_WEB']), $this->headers($f))
            ->assertOk()->assertJsonPath('meta.status_filter_contract', Groups::CONTRACT)->assertJsonPath('meta.status_filter_revision', Groups::REVISION)
            ->assertJsonPath('meta.total', 1)->assertJsonPath('meta.availableTotal', 1)->assertJsonPath('data.0.status', 'SCANNING')
            ->assertJsonPath('data.0.status_group_evidence.kind', 'CURRENT_WEB_SUBMISSION')
            ->assertJsonPath('data.0.document_web_handoff.latest_activity_id', 'DOCUMENT:'.$event)
            ->assertJsonPath('data.0.document_web_handoff.document_id', $doc)->assertJsonPath('data.0.document_web_handoff.current_waiting_for_web', true);
        $this->assertSame($before, $this->protected());
        $this->assertStringContainsString(Groups::HEADER, $r->headers->get('Vary'));
        $this->assertStringContainsString('Authorization', $r->headers->get('Vary'));
        $this->assertStringContainsString('Origin', $r->headers->get('Vary'));
        $this->assertStringNotContainsString('_p08_document_id', $r->getContent());
        $this->fixture('WAITING_WEB_RECORDS_200.json', $r);
        $d = $this->getJson($this->url($f, ['business' => 'INBOUND']), $this->headers($f))->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.status_group_scope.business', 'INBOUND')->assertJsonPath('meta.status_group_selection', 'ALL');
        $this->assertSame('NOT_APPLICABLE', collect($d->json('meta.status_group_options'))->firstWhere('key', 'PROCESSING')['applicability']);
        $this->fixture('DISCOVERY_200.json', $d);
    }

    public function test_bad_handoff_version_returns_unknown_total_not_zero_and_does_not_change_raw_status(): void
    {
        $f = $this->actor();
        $this->document($f, 'SCANNING', true, recordVersion: 99);
        $r = $this->getJson($this->url($f, ['business' => 'INBOUND', 'status_group' => 'WAITING_WEB']), $this->headers($f))
            ->assertOk()->assertJsonPath('meta.total', null)->assertJsonPath('meta.availableTotal', 0)
            ->assertJsonPath('meta.status_group_coverage.total_complete', false)->assertJsonPath('meta.status_group_coverage.unknown_activity_count', 1)->assertJsonCount(0, 'data');
        $this->fixture('WAITING_WEB_PARTIAL_NULL_TOTAL_200.json', $r);
        $s = $this->getJson($this->url($f, ['business' => 'INBOUND', 'status_group' => 'WAITING_WEB'], 'summary'), $this->headers($f))
            ->assertOk()->assertJsonPath('data.grandTotal', null)->assertJsonPath('data.availableTotal', 0)->assertJsonPath('data.coverage', 'PARTIAL');
        $this->fixture('WAITING_WEB_PARTIAL_SUMMARY_200.json', $s);
    }

    public function test_tied_latest_time_is_unknown_and_latest_outside_date_filter_is_not_an_older_anchor(): void
    {
        $f = $this->actor();
        [$doc] = $this->document($f, 'SCANNING', true);
        $this->history($doc, $f, 'SCANNING', now('UTC')->subHour());
        $this->getJson($this->url($f, ['status_group' => 'WAITING_WEB']), $this->headers($f))->assertOk()
            ->assertJsonPath('meta.total', null)->assertJsonPath('meta.status_group_coverage.unknown_activity_count', 2);
        // Fresh fixture: latest on today, earlier event yesterday must not gain current waiting label.
        [$other] = $this->document($f, 'SCANNING', true, at: now('UTC')->subDay());
        $this->history($other, $f, 'SCANNING', now('UTC')->subMinutes(5));
        $this->getJson($this->url($f, ['status_group' => 'WAITING_WEB', 'date_mode' => 'DATE', 'date' => now('Asia/Ho_Chi_Minh')->subDay()->toDateString()]), $this->headers($f))
            ->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0);
    }

    public function test_cursor_filters_scope_and_current_membership_are_bound_with_explicit_reset_errors(): void
    {
        $f = $this->actor();
        [$doc] = $this->document($f, 'SCANNING', true);
        $this->document($f, 'SCANNING', true, at: now('UTC')->subHours(2));
        $first = $this->getJson($this->url($f, ['status_group' => 'WAITING_WEB', 'limit' => 1]), $this->headers($f))->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('meta.hasMore', true);
        $cursor = $first->json('meta.nextCursor');
        $this->getJson($this->url($f, ['status_group' => 'WAITING_WEB', 'limit' => 1, 'cursor' => $cursor]), $this->headers($f))->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson($this->url($f, ['status_group' => 'RECORDED', 'limit' => 1, 'cursor' => $cursor]), $this->headers($f))->assertStatus(422)->assertJsonPath('error.code', 'HISTORY_CURSOR_SCOPE_MISMATCH');
        DB::table('stock_documents')->where('id', $doc)->update(['version' => 3]);
        $error = $this->getJson($this->url($f, ['status_group' => 'WAITING_WEB', 'limit' => 1, 'cursor' => $cursor]), $this->headers($f))->assertStatus(422)->assertJsonPath('error.code', 'HISTORY_STATUS_MEMBERSHIP_STALE');
        $this->fixture('MEMBERSHIP_STALE_422.json', $error);
    }

    public function test_raw_group_conflict_wrong_header_and_unsupported_matrix_fail_before_false_empty_success(): void
    {
        $f = $this->actor();
        $this->document($f, 'SCANNING', false);
        $this->getJson($this->url($f, ['status' => 'SCANNING', 'status_group' => 'WAITING_WEB']), $this->headers($f))->assertStatus(422)->assertJsonPath('error.code', 'HISTORY_STATUS_FILTER_AMBIGUOUS');
        $this->getJson($this->url($f), $this->headers($f, false) + [Groups::HEADER => 'bad'])->assertStatus(422)->assertJsonPath('error.code', 'HISTORY_STATUS_CONTRACT_UNSUPPORTED');
        $r = $this->getJson($this->url($f, ['business' => 'INBOUND', 'status_group' => 'PROCESSING']), $this->headers($f))->assertStatus(422)->assertJsonPath('error.code', 'HISTORY_STATUS_GROUP_NOT_APPLICABLE');
        $this->fixture('GROUP_NOT_APPLICABLE_422.json', $r);
        $this->getJson($this->url($f, ['business' => 'WARRANTY', 'status_group' => 'RECORDED']), $this->headers($f))->assertStatus(422)->assertJsonPath('error.code', 'HISTORY_STATUS_GROUP_NOT_APPLICABLE');
    }

    public function test_missing_handoff_adapter_is503_not_empty_list_and_discovery_remains_qualified(): void
    {
        $f = $this->actor();
        $this->document($f, 'SCANNING', false);
        Schema::rename('mini_app_web_post_handoffs', 'isolated_missing_handoff');
        try {
            $r = $this->getJson($this->url($f, ['status_group' => 'WAITING_WEB']), $this->headers($f))->assertStatus(503)->assertJsonPath('error.code', 'HISTORY_STATUS_GROUP_SOURCE_UNAVAILABLE');
            $this->fixture('GROUP_SOURCE_UNAVAILABLE_503.json', $r);
            $d = $this->getJson($this->url($f, ['source' => 'DOCUMENT']), $this->headers($f))->assertOk()->assertJsonPath('meta.total', 1);
            $this->assertSame('SOURCE_UNAVAILABLE', collect($d->json('meta.status_group_options'))->firstWhere('key', 'WAITING_WEB')['applicability']);
        } finally {
            Schema::rename('isolated_missing_handoff', 'mini_app_web_post_handoffs');
        }
    }

    public function test_scan_accepted_is_recorded_but_valid_and_legacy_resolved_are_not_accepted(): void
    {
        $f = $this->actor();
        $batch = (string) Str::uuid();
        DB::table('scan_batches')->insert(['scan_batch_id' => $batch, 'source_type' => 'MANUAL', 'warehouse_id' => $f['wh']->id, 'created_by' => $f['user']->user_id, 'created_at' => now()->subHour()]);
        foreach (['ACCEPTED', 'VALID', 'RESOLVED', 'REJECTED', 'DUPLICATE'] as $status) {
            DB::table('scan_record_events')->insert([
                'scan_event_id' => (string) Str::uuid(), 'scan_batch_id' => $batch, 'result_status' => $status,
                'raw_code' => 'SECRET-PRIVATE-CODE', 'message' => 'SECRET-PRIVATE-NOTE', 'created_at' => now()->subHour()]);
        }
        $r = $this->getJson($this->url($f, ['source' => 'SCAN', 'status_group' => 'RECORDED']), $this->headers($f))->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.status', 'ACCEPTED')->assertJsonPath('data.0.status_group_evidence.kind', 'SCAN_ACCEPTANCE');
        $this->assertStringNotContainsString('SECRET-PRIVATE', $r->getContent());
        $this->fixture('SCAN_ACCEPTANCE_200.json', $r);
    }

    public function test_source_rights_wrong_warehouse_and_revocation_are_not_bypassed_by_group_header(): void
    {
        $f = $this->actor(['history.read', 'inbound.view']);
        $this->document($f, 'SCANNING', true);
        $this->getJson($this->url($f, ['business' => 'INBOUND', 'status_group' => 'WAITING_WEB']), $this->headers($f))->assertForbidden()->assertJsonPath('error.code', 'HISTORY_STATUS_GROUP_FORBIDDEN');
        $f = $this->actor();
        $this->getJson($this->url($f, ['warehouse_id' => (string) Str::uuid()]), $this->headers($f))->assertForbidden();
        $f['role']->permissions()->detach();
        $f['user']->increment('version');
        $this->getJson($this->url($f), $this->headers($f))->assertForbidden();
    }

    public function test_nfc_only_successful_assignments_are_linked_not_revocations_or_failures(): void
    {
        $f = $this->actor();
        $id = (string) Str::uuid();
        DB::table('physical_codes')->insert(['physical_code_id' => $id, 'code_value' => 'ISOLATED-NFC-SECRET-CODE', 'code_type' => 'ITEM',
            'carrier_type' => 'NFC', 'status' => 'ACTIVE', 'nfc_warehouse_id' => $f['wh']->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([['ASSIGN_ITEM_NFC', 'SUCCESS'], ['REVOKE_ITEM_NFC', 'SUCCESS'], ['ASSIGN_ITEM_NFC', 'FAILED']] as [$action, $result]) {
            AuditLog::recordPayload(['actor_id' => $f['user']->user_id, 'action' => $action, 'object_type' => 'physical_code', 'object_id' => $id,
                'result' => $result, 'reason' => 'SECRET-PRIVATE-REASON', 'created_at' => now()->subHour()]);
        }
        $r = $this->getJson($this->url($f, ['business' => 'NFC', 'status_group' => 'LINKED']), $this->headers($f))->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.action', 'ASSIGN_ITEM_NFC')->assertJsonPath('data.0.status', 'SUCCESS')
            ->assertJsonPath('data.0.status_group_evidence.kind', 'NFC_ASSIGNMENT_EVENT');
        $this->assertStringNotContainsString('SECRET-PRIVATE', $r->getContent());
        $this->fixture('NFC_LINKED_200.json', $r);
    }

    public function test_warranty_processing_uses_event_state_not_the_current_case_and_recorded_is_unsupported(): void
    {
        $f = $this->actor();
        $case = (string) Str::uuid();
        DB::table('warranty_case')->insert(WarrantyCasePii::encode(['warranty_case_id' => $case, 'warranty_case_code' => 'BH-20261201100000',
            'identification_status' => 'TEMP_ONLY', 'temporary_item_code' => 'TEMP-SG-'.$case, 'missing_code_reason' => 'Isolated fixture',
            'manual_product_description' => 'Isolated status group fixture', 'status' => 'RETURNED', 'created_by' => $f['user']->user_id,
            'version' => 5, 'created_at' => now()->subDay(), 'updated_at' => now()]));
        DB::table(WarrantyWarehouseScope::TABLE)->insert(['warranty_case_id' => $case, 'warehouse_id' => $f['wh']->id, 'source' => 'EXPLICIT_REQUEST',
            'actor_id' => $f['user']->user_id, 'auth_session_id' => null, 'assigned_at' => now(), 'evidence' => null]);
        foreach (['RECEIVED', 'CHECKING', 'REPAIRING', 'COMPLETED', 'RETURNED'] as $status) {
            DB::table('warranty_event')->insert([
                'warranty_event_id' => (string) Str::uuid(), 'warranty_case_id' => $case, 'event_type' => 'STATUS_CHANGED',
                'to_status' => $status, 'created_by' => $f['user']->user_id, 'event_at' => now()->subHour(), 'note' => 'SECRET-PRIVATE-NOTE']);
        }
        $r = $this->getJson($this->url($f, ['business' => 'WARRANTY', 'status_group' => 'PROCESSING']), $this->headers($f))->assertOk()->assertJsonPath('meta.total', 2);
        $this->assertEqualsCanonicalizing(['CHECKING', 'REPAIRING'], array_column($r->json('data'), 'status'));
        $this->assertStringNotContainsString('SECRET-PRIVATE', $r->getContent());
        $this->fixture('WARRANTY_PROCESSING_EVENT_200.json', $r);
    }

    public function test_recorded_document_needs_exact_post_event_and_posted_ledger_line_and_warehouse(): void
    {
        $f = $this->actor();
        [$valid] = $this->document($f, 'POSTED', false);
        $this->document($f, 'POSTED', false);
        [$wrong] = $this->document($f, 'POSTED', false);
        $this->postedMovement($f, $valid);
        $other = Warehouse::create(['code' => 'SG-INACTIVE', 'name' => 'Isolated foreign', 'status' => 'INACTIVE']);
        $this->postedMovement($f, $wrong, $other->id);
        $before = $this->protected();
        $r = $this->getJson($this->url($f, ['business' => 'INBOUND', 'status_group' => 'RECORDED']), $this->headers($f))->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.recordId', 'DOCUMENT:'.$valid)->assertJsonPath('data.0.status', 'POSTED')
            ->assertJsonPath('data.0.status_group_evidence.kind', 'STOCK_POST_EVENT');
        $this->assertSame($before, $this->protected());
        $this->fixture('POSTED_DOCUMENT_RECORDED_200.json', $r);
    }

    public function test_lookup_observation_has_separate_verified_kind_and_raw_resolved_is_preserved(): void
    {
        $f = $this->actor([...self::RIGHTS, 'sku.view']);
        $sku = $this->productSkuFixture('SG-LOOKUP-SKU');
        $session = (string) Str::uuid();
        $key = (string) Str::uuid();
        $at = now('UTC')->subSeconds(2)->toISOString();
        $body = ['warehouse_id' => $f['wh']->id, 'session_id' => $session, 'raw_code' => $sku->sku_code, 'input_method' => 'MANUAL', 'code_type' => null,
            'device_timing' => ['started_at' => $at, 'decoded_at' => $at, 'ended_at' => $at]];
        $this->postJson('/api/v1/mini-app/scan-sessions/lookup', $body, $this->headers($f, false) + ['X-Lookup-Scan-Contract' => 'mini-app-lookup-scan-v1',
            'X-Request-ID' => $key, 'Idempotency-Key' => $key])->assertCreated();
        $before = $this->protected();
        $r = $this->getJson($this->url($f, ['source' => 'SCAN', 'status_group' => 'RECORDED']), $this->headers($f))->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.status', 'RESOLVED')->assertJsonPath('data.0.status_group_evidence.kind', 'LOOKUP_OBSERVATION');
        $this->assertSame($before, $this->protected());
        $this->assertArrayNotHasKey('target_snapshot', $r->json('data.0.status_group_evidence'));
        $this->assertArrayNotHasKey('targetSnapshot', $r->json('data.0.status_group_evidence'));
        $this->fixture('LOOKUP_OBSERVATION_RECORDED_200.json', $r);
        $stored = DB::table('mini_app_lookup_scan_receipts')->where('request_id', $key)->first();
        $snapshot = json_decode($stored->target_snapshot, true, flags: JSON_THROW_ON_ERROR);
        $wrongWarehouse = $snapshot;
        $wrongWarehouse['warehouseId'] = (string) Str::uuid();
        $wrongTarget = $snapshot;
        $wrongTarget['readTarget']['url'] = '/api/v1/auth/me';
        foreach (['{malformed', json_encode($wrongWarehouse), json_encode($wrongTarget)] as $invalidSnapshot) {
            DB::table('mini_app_lookup_scan_receipts')->where('request_id', $key)->update(['target_snapshot' => $invalidSnapshot]);
            $partial = $this->getJson($this->url($f, ['source' => 'SCAN', 'status_group' => 'RECORDED']), $this->headers($f))->assertOk()
                ->assertJsonPath('meta.total', null)->assertJsonPath('meta.availableTotal', 0)
                ->assertJsonPath('meta.status_group_coverage.unknown_activity_count', 1)->assertJsonCount(0, 'data');
        }
        $this->fixture('LOOKUP_IDENTITY_MISMATCH_PARTIAL_200.json', $partial);
        DB::table('mini_app_lookup_scan_receipts')->where('request_id', $key)->update(['target_snapshot' => $stored->target_snapshot]);
        $suffix = substr((string) Str::uuid(), 0, 8);
        $other = User::create(['username' => 'sg_other_'.$suffix, 'display_name' => 'Other isolated actor',
            'email' => 'sg_other_'.$suffix.'@wms-hoanam.test', 'password_hash' => Hash::make(Str::random(32)), 'status' => 'ACTIVE', 'version' => 1]);
        DB::table('scan_batches')->where('scan_batch_id', $session)->update(['created_by' => $other->user_id]);
        $this->getJson($this->url($f, ['source' => 'SCAN', 'status_group' => 'RECORDED']), $this->headers($f))->assertOk()
            ->assertJsonPath('meta.total', null)->assertJsonPath('meta.availableTotal', 0);
        $this->assertSame($before, $this->protected());
    }

    public function test_optin_all_partial_source_keeps_available_total_but_legacy_validation_is_unchanged(): void
    {
        $f = $this->actor();
        $this->document($f, 'SCANNING', true);
        $restore = $this->removeScanAdapter();
        try {
            $r = $this->getJson($this->url($f), $this->headers($f))->assertOk()->assertJsonPath('meta.total', null)->assertJsonPath('meta.availableTotal', 1)
                ->assertJsonPath('meta.status_group_coverage.total_complete', false)->assertJsonPath('meta.sources.SCAN.status', 'PARTIAL');
            $this->fixture('ALL_PARTIAL_SOURCE_200.json', $r);
            $this->getJson($this->url($f), $this->headers($f, false))->assertOk()->assertJsonPath('meta.total', 1);
            $this->getJson($this->url($f, ['status_group' => 'WAITING_WEB']), $this->headers($f))->assertOk()->assertJsonPath('meta.total', 1);
            $this->getJson($this->url($f, ['status_group' => 'RECORDED']), $this->headers($f))->assertStatus(503);
            $this->getJson($this->url($f, ['business' => 'INBOUND']), $this->headers($f))->assertOk()->assertJsonPath('meta.total', 1);
        } finally {
            $restore();
        }
    }

    public function test_p23_detail_p22_axes_do_not_silently_accept_group_header_and_old_cursors_stay_separate(): void
    {
        $f = $this->actor();
        [$doc] = $this->document($f, 'SCANNING', true);
        $this->document($f, 'SCANNING', true, at: now()->subHours(2));
        $this->getJson('/api/v1/mini-app/history/records/DOCUMENT:'.$doc.'?warehouse_id='.$f['wh']->id, $this->headers($f))
            ->assertStatus(422)->assertJsonPath('error.code', 'HISTORY_STATUS_OPERATION_UNSUPPORTED');
        $this->getJson('/api/v1/mini-app/history/scan-sessions/'.Str::uuid().'?warehouse_id='.$f['wh']->id, $this->headers($f))
            ->assertStatus(422)->assertJsonPath('error.code', 'HISTORY_STATUS_OPERATION_UNSUPPORTED');
        $this->getJson($this->url($f), $this->headers($f) + ['X-NFC-History-Contract' => 'p22-nfc-history-v1'])
            ->assertStatus(422)->assertJsonPath('error.code', 'HISTORY_STATUS_OPERATION_UNSUPPORTED');
        $old = $this->getJson($this->url($f, ['limit' => 1]), $this->headers($f, false))->assertOk()->json('meta.nextCursor');
        $this->getJson($this->url($f, ['limit' => 1, 'cursor' => $old]), $this->headers($f))->assertStatus(422)->assertJsonPath('error.code', 'HISTORY_CURSOR_SCOPE_MISMATCH');
        $new = $this->getJson($this->url($f, ['limit' => 1]), $this->headers($f))->assertOk()->json('meta.nextCursor');
        $this->getJson($this->url($f, ['limit' => 1, 'cursor' => $new]), $this->headers($f, false))->assertStatus(422)->assertJsonPath('error.code', 'HISTORY_CURSOR_SCOPE_MISMATCH');
    }

    public function test_whole_set_total_summary_and_query_count_do_not_use_one_page_or_n_plus_one(): void
    {
        $f = $this->actor();
        foreach (range(1, 12) as $n) {
            $this->document($f, 'SCANNING', true, at: now()->subMinutes(30 + $n));
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $one = $this->getJson($this->url($f, ['source' => 'DOCUMENT', 'status_group' => 'WAITING_WEB', 'limit' => 1]), $this->headers($f))->assertOk()->assertJsonPath('meta.total', 12)->assertJsonCount(1, 'data');
        $small = count(DB::getQueryLog());
        DB::flushQueryLog();
        $many = $this->getJson($this->url($f, ['source' => 'DOCUMENT', 'status_group' => 'WAITING_WEB', 'limit' => 100]), $this->headers($f))->assertOk()->assertJsonPath('meta.total', 12)->assertJsonCount(12, 'data');
        $large = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertLessThanOrEqual($small + 2, $large, 'Evidence projection must not query for each row.');
        $this->assertCount(12, array_unique(array_column($many->json('data'), 'activityId')));
        $summary = $this->getJson($this->url($f, ['source' => 'DOCUMENT', 'status_group' => 'WAITING_WEB'], 'summary'), $this->headers($f))->assertOk()
            ->assertJsonPath('meta.total', 12)->assertJsonPath('data.grandTotal', 12)->assertJsonPath('data.availableTotal', 12);
        $this->fixture('WAITING_WEB_SUMMARY_200.json', $summary);
        $this->fixture('WAITING_WEB_PAGE_1_200.json', $one);
    }

    public function test_wrong_handoff_source_and_warehouse_do_not_establish_waiting_even_with_scanning_status(): void
    {
        $f = $this->actor();
        [$doc] = $this->document($f, 'SCANNING', false);
        DB::table('mini_app_web_post_handoffs')->insert(['stock_document_id' => $doc, 'source' => 'OUTBOUND', 'warehouse_id' => $f['wh']->id,
            'document_version_at_record' => 2, 'submitted_at' => now()->subHour()->toIso8601String()]);
        $this->getJson($this->url($f, ['status_group' => 'WAITING_WEB']), $this->headers($f))->assertOk()->assertJsonPath('meta.total', 0);
        $other = Warehouse::create(['code' => 'SG-WRONG-HANDOFF', 'name' => 'Foreign TEST', 'status' => 'INACTIVE']);
        [$doc] = $this->document($f, 'SCANNING', false);
        DB::table('mini_app_web_post_handoffs')->insert(['stock_document_id' => $doc, 'source' => 'INBOUND', 'warehouse_id' => $other->id,
            'document_version_at_record' => 2, 'submitted_at' => now()->subHour()->toIso8601String()]);
        $this->getJson($this->url($f, ['status_group' => 'WAITING_WEB']), $this->headers($f))->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_missing_time_and_future_handoff_do_not_invent_chronology_or_repair_evidence(): void
    {
        $f = $this->actor();
        [$doc, $event] = $this->document($f, 'SCANNING', false);
        DB::table('mini_app_web_post_handoffs')->insert(['stock_document_id' => $doc, 'source' => 'INBOUND', 'warehouse_id' => $f['wh']->id,
            'document_version_at_record' => 2, 'submitted_at' => now()->addDay()->toIso8601String()]);
        $before = $this->protected();
        $this->getJson($this->url($f, ['status_group' => 'WAITING_WEB']), $this->headers($f))->assertOk()->assertJsonPath('meta.total', null)
            ->assertJsonPath('meta.availableTotal', 0)->assertJsonPath('meta.status_group_coverage.unknown_activity_count', 1);
        $this->assertSame($before, $this->protected());
    }

    public function test_date_filter_keeps_vietnam_midnight_and_persisted_instant_equivalence(): void
    {
        $f = $this->actor();
        $inside = CarbonImmutable::parse('2026-11-30T17:00:00.123456Z');
        $outside = CarbonImmutable::parse('2026-11-30T16:59:59Z');
        [$yes] = $this->document($f, 'SCANNING', true, at: $inside);
        $this->document($f, 'SCANNING', true, at: $outside);
        foreach (['UTC', 'Asia/Ho_Chi_Minh'] as $zone) {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement("SET LOCAL TIME ZONE '$zone'");
            }
            $r = $this->getJson($this->url($f, ['business' => 'INBOUND', 'status_group' => 'WAITING_WEB', 'date_mode' => 'DATE', 'date' => '2026-12-01']), $this->headers($f))
                ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.recordId', 'DOCUMENT:'.$yes);
            $stored = DB::table('document_status_history')->where('stock_document_id', $yes)->value('created_at');
            $this->assertSame(DocumentTimestamp::utc($stored, 'Asia/Ho_Chi_Minh'), $r->json('data.0.time'));
        }
    }

    public function test_group_evidence_header_is_orthogonal_and_cursors_cannot_cross_its_shape(): void
    {
        $f = $this->actor();
        $this->document($f, 'SCANNING', true);
        $this->document($f, 'SCANNING', true, at: now()->subHours(2));
        $first = $this->getJson($this->url($f, ['status_group' => 'WAITING_WEB', 'limit' => 1]), $this->headers($f))->assertOk();
        $both = $this->headers($f) + ['X-History-Evidence-Contract' => 'p08-event-evidence-v1'];
        $this->getJson($this->url($f, ['status_group' => 'WAITING_WEB', 'limit' => 1, 'cursor' => $first->json('meta.nextCursor')]), $both)
            ->assertStatus(422)->assertJsonPath('error.code', 'HISTORY_CURSOR_SCOPE_MISMATCH');
        $r = $this->getJson($this->url($f, ['status_group' => 'WAITING_WEB']), $both)->assertOk()
            ->assertJsonPath('meta.event_evidence_contract', 'p08-event-evidence-v1')->assertJsonPath('data.0.status_group_evidence.groups.0', 'WAITING_WEB');
        $this->assertArrayHasKey('fieldSources', $r->json('data.0'));
        $this->fixture('STATUS_AND_EVENT_EVIDENCE_200.json', $r);
    }

    public function test_new_evidence_source_tenant_cannot_be_ignored_or_taken_from_query(): void
    {
        $f = $this->actor();
        $this->document($f, 'SCANNING', true);
        Schema::table('mini_app_web_post_handoffs', fn ($table) => $table->uuid('tenant_id')->nullable());
        try {
            $this->getJson($this->url($f, ['status_group' => 'WAITING_WEB']), $this->headers($f))->assertStatus(503)->assertJsonPath('error.code', 'HISTORY_TENANCY_UNRESOLVED');
            $this->getJson($this->url($f, ['status_group' => 'WAITING_WEB', 'tenant_id' => (string) Str::uuid()]), $this->headers($f))->assertStatus(422)->assertJsonPath('error.code', 'HISTORY_UNKNOWN_FILTER');
        } finally {
            Schema::table('mini_app_web_post_handoffs', fn ($table) => $table->dropColumn('tenant_id'));
        }
    }

    public function test_forged_lookup_label_with_accepted_status_does_not_become_scan_acceptance(): void
    {
        $f = $this->actor();
        $batch = (string) Str::uuid();
        DB::table('scan_batches')->insert(['scan_batch_id' => $batch, 'source_type' => 'LOOKUP', 'warehouse_id' => $f['wh']->id,
            'created_by' => $f['user']->user_id, 'created_at' => now()->subHour()]);
        DB::table('scan_record_events')->insert(['scan_event_id' => (string) Str::uuid(), 'scan_batch_id' => $batch,
            'result_status' => 'ACCEPTED', 'raw_code' => 'PRIVATE-LOOKUP-MARKER', 'created_at' => now()->subHour()]);
        $this->getJson($this->url($f, ['source' => 'SCAN', 'status_group' => 'RECORDED']), $this->headers($f))->assertOk()->assertJsonPath('meta.total', 0);
        $raw = $this->getJson($this->url($f, ['source' => 'SCAN', 'status' => 'ACCEPTED']), $this->headers($f, false))->assertOk()->assertJsonPath('meta.total', 1);
        $this->assertSame('ACCEPTED', $raw->json('data.0.status'));
    }

    public function test_unknown_status_groups_do_not_fall_back_to_raw_status_or_empty_success(): void
    {
        $f = $this->actor();
        foreach (['POSTED', '', 'waiting_web', 'UNKNOWN'] as $invalid) {
            $r = $this->getJson($this->url($f, ['status_group' => $invalid]), $this->headers($f))->assertStatus(422)->assertJsonPath('error.code', 'HISTORY_STATUS_GROUP_INVALID');
        }
        $this->fixture('GROUP_INVALID_422.json', $r);
        $this->getJson($this->url($f), $this->headers($f))->assertOk()->assertJsonPath('meta.total', 0)->assertJsonPath('meta.availableTotal', 0);
    }

    public function test_document_only_group_does_not_read_unrelated_lookup_receipt_tenant_source(): void
    {
        $f = $this->actor();
        $this->document($f, 'SCANNING', true);
        Schema::table('mini_app_lookup_scan_receipts', fn ($table) => $table->uuid('tenant_id')->nullable());
        try {
            $this->getJson($this->url($f, ['source' => 'DOCUMENT', 'status_group' => 'WAITING_WEB']), $this->headers($f))->assertOk()->assertJsonPath('meta.total', 1);
        } finally {
            Schema::table('mini_app_lookup_scan_receipts', fn ($table) => $table->dropColumn('tenant_id'));
        }
    }

    public function test_performance_unrelated_groups_do_not_reference_lookup_receipts_in_data_queries(): void
    {
        $f = $this->actor();
        $this->document($f, 'SCANNING', true);
        $lookupStatements = 0;
        DB::listen(static function ($event) use (&$lookupStatements): void {
            if (str_contains($event->sql, 'mini_app_lookup_scan_receipts') && str_contains($event->sql, '"sr"')) {
                $lookupStatements++;
            }
        });
        foreach (['WAITING_WEB' => 1, 'PROCESSING' => 0, 'LINKED' => 0] as $group => $total) {
            $this->getJson($this->url($f, ['status_group' => $group]), $this->headers($f))->assertOk()
                ->assertJsonPath('meta.total', $total)->assertJsonPath('meta.status_group_selection', $group);
        }
        $this->assertSame(0, $lookupStatements, 'ALL source/business must not load or join lookup receipts for unrelated selected groups.');
    }

    public function test_deleted_owner_keeps_historical_latest_but_redacts_current_owner_projection(): void
    {
        $f = $this->actor();
        [$doc, $event] = $this->document($f, 'SCANNING', true);
        DB::table('stock_documents')->where('id', $doc)->update(['deleted_at' => now()]);
        $r = $this->getJson($this->url($f, ['source' => 'DOCUMENT']), $this->headers($f))->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.status_group_evidence.groups', [])
            ->assertJsonPath('data.0.status_group_evidence.current_owner_version', null)
            ->assertJsonPath('data.0.status_group_evidence.latest_activity_id', 'DOCUMENT:'.$event);
        $this->assertArrayNotHasKey('document_web_handoff', $r->json('data.0'));
        $this->getJson($this->url($f, ['source' => 'DOCUMENT', 'status_group' => 'WAITING_WEB']), $this->headers($f))
            ->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_multiple_valid_ledger_rows_do_not_multiply_a_recorded_activity(): void
    {
        $f = $this->actor();
        [$doc] = $this->document($f, 'SCANNING', false);
        $event = $this->history($doc, $f, 'POSTED', now('UTC')->subMinutes(20));
        $this->postedMovement($f, $doc);
        $row = (array) DB::table('stock_movements')->where('stock_document_id', $doc)->first();
        $id = (string) Str::uuid();
        $row['id'] = $id;
        $row['movement_no'] = 'SG-'.str_replace('-', '', $id);
        $row['business_key'] = 'SGPOST-'.str_replace('-', '', $id);
        $row['qty_before'] = 1;
        $row['qty_after'] = 2;
        DB::table('stock_movements')->insert($row);
        DB::table('stock_document_lines')->where('stock_document_id', $doc)->update(['qty_planned' => 2, 'qty_actual' => 2, 'scanned_qty' => 2]);
        $r = $this->getJson($this->url($f, ['source' => 'DOCUMENT', 'status_group' => 'RECORDED']), $this->headers($f))
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.activityId', 'DOCUMENT:'.$event)->assertJsonPath('data.0.quantity', null);
        $this->assertStringNotContainsString('_p08_document_id', $r->getContent());
    }

    public function test_lookup_snapshot_duplicate_keys_preserve_last_value_and_extra_events_remain_unknown(): void
    {
        $f = $this->actor();
        $sku = $this->productSkuFixture('SG-JSON-PARITY');
        $this->performanceLookups($f, $sku->sku_id, 1);
        $receipt = DB::table('mini_app_lookup_scan_receipts')->where('actor_id', $f['user']->user_id)->first();
        $duplicate = '{"kind":"WRONG",'.substr($receipt->target_snapshot, 1);
        DB::table('mini_app_lookup_scan_receipts')->where('request_id', $receipt->request_id)->update(['target_snapshot' => $duplicate]);
        $this->getJson($this->url($f, ['source' => 'SCAN', 'status_group' => 'RECORDED']), $this->headers($f))->assertOk()->assertJsonPath('meta.total', 1);
        $duplicate = substr($receipt->target_snapshot, 0, -1).',"kind":"WRONG"}';
        DB::table('mini_app_lookup_scan_receipts')->where('request_id', $receipt->request_id)->update(['target_snapshot' => $duplicate]);
        $this->getJson($this->url($f, ['source' => 'SCAN', 'status_group' => 'RECORDED']), $this->headers($f))->assertOk()
            ->assertJsonPath('meta.total', null)->assertJsonPath('meta.availableTotal', 0);
        DB::table('mini_app_lookup_scan_receipts')->where('request_id', $receipt->request_id)->update(['target_snapshot' => $receipt->target_snapshot]);
        DB::table('scan_record_events')->insert(['scan_event_id' => (string) Str::uuid(), 'scan_batch_id' => $receipt->session_id,
            'raw_code' => 'ISOLATED-EXTRA-EVENT', 'result_status' => 'RESOLVED', 'created_at' => now()->subHour()]);
        $this->getJson($this->url($f, ['source' => 'SCAN', 'status_group' => 'RECORDED']), $this->headers($f))->assertOk()
            ->assertJsonPath('meta.total', null)->assertJsonPath('meta.availableTotal', 0);
    }

    public function test_performance_lookup_query_shape_and_php_peak_stay_bounded_at_10000_receipts(): void
    {
        $f = $this->actor();
        $sku = $this->productSkuFixture('SG-PERF-LOOKUP');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL statement_timeout = '30s'");
        }
        DB::disableQueryLog();
        DB::flushQueryLog();
        $stats = ['lookup_sql_bytes' => 0, 'expanded_ids' => false, 'receipt_collection' => false];
        $proofQuery = null;
        DB::listen(static function ($event) use (&$stats, &$proofQuery): void {
            if (! str_contains($event->sql, 'mini_app_lookup_scan_receipts') || ! str_contains($event->sql, '"sr"')) {
                return;
            }
            $stats['lookup_sql_bytes'] = max($stats['lookup_sql_bytes'], strlen($event->sql));
            $plain = strtolower(str_replace('"', '', $event->sql));
            $stats['expanded_ids'] = $stats['expanded_ids'] || preg_match('/sg\.event_id\s+in\s*\(/', $plain) === 1;
            $stats['receipt_collection'] = $stats['receipt_collection'] || str_starts_with($plain, 'select sr.request_id');
            if (str_starts_with($plain, 'select count(*) as aggregate')) {
                $proofQuery = ['sql' => $event->sql, 'bindings' => $event->bindings];
            }
        });
        $this->getJson($this->url($f, ['source' => 'SCAN', 'status_group' => 'RECORDED']), $this->headers($f))->assertOk();
        $samples = [];
        $plans = [];
        $loaded = 0;
        $sqlBytes = null;
        foreach ([100, 1000, 10000] as $n) {
            $this->performanceLookups($f, $sku->sku_id, $n - $loaded);
            $loaded = $n;
            $stats = ['lookup_sql_bytes' => 0, 'expanded_ids' => false, 'receipt_collection' => false];
            gc_collect_cycles();
            memory_reset_peak_usage();
            $memory = memory_get_usage(true);
            $start = hrtime(true);
            $response = $this->getJson($this->url($f, ['source' => 'SCAN', 'status_group' => 'RECORDED', 'limit' => 20]), $this->headers($f));
            $elapsed = (hrtime(true) - $start) / 1e6;
            $peak = memory_get_peak_usage(true) - $memory;
            $response->assertOk()->assertJsonPath('meta.total', $n)->assertJsonPath('meta.availableTotal', $n)->assertJsonCount(20, 'data');
            foreach ($response->json('data') as $row) {
                $this->assertSame('LOOKUP_OBSERVATION', $row['status_group_evidence']['kind']);
            }
            $this->assertFalse($stats['expanded_ids']);
            $this->assertFalse($stats['receipt_collection']);
            $this->assertGreaterThan(0, $stats['lookup_sql_bytes']);
            $sqlBytes ??= $stats['lookup_sql_bytes'];
            $this->assertSame($sqlBytes, $stats['lookup_sql_bytes'], 'SQL size must not grow with persisted receipt count.');
            $this->assertLessThan(16 * 1024 * 1024, $peak, 'Fixed-page lookup read must not materialize all receipt snapshots in PHP.');
            $samples[] = ['isolated_receipts' => $n, 'http_in_process_ms' => round($elapsed, 3), 'php_managed_peak_delta_bytes' => $peak, ...$stats];
            unset($response);
            $this->assertNotNull($proofQuery);
            $plans[$n] = $this->performancePlan($proofQuery);
            $this->performanceReceipt('PERFORMANCE_LOOKUP_IN_PROGRESS.json', ['status' => 'IN_PROGRESS_NOT_FINAL', 'samples' => $samples, 'plans' => $plans]);
        }
        $this->performanceReceipt('PERFORMANCE_LOOKUP.json', ['samples' => $samples, 'count_query_plans' => $plans,
            'limits' => 'Synthetic isolated HTTP fixture; no DEV latency/SLO or DB server memory claim. Page size 20; no raw snapshots exported.']);
    }

    public function test_performance_membership_chunk_hash_matches_complete_ordered_set_with_10000_rows(): void
    {
        DB::disableQueryLog();
        DB::flushQueryLog();
        $postgres = DB::getDriverName() === 'pgsql';
        $stats = ['chunks' => 0, 'bounded_fetch' => true];
        DB::listen(static function ($event) use (&$stats, $postgres): void {
            if ($postgres && str_starts_with($event->sql, 'FETCH FORWARD 256 FROM "r1_member_')) {
                $stats['chunks']++;
            } elseif (! $postgres && str_contains($event->sql, 'perf_membership')) {
                $stats['chunks']++;
            }
        });
        app(Groups::class)->membership($this->performanceDocumentQuery(1));
        $samples = [];
        foreach ([100, 1000, 10000] as $n) {
            $expected = hash_init('sha256');
            for ($i = 1; $i <= $n; $i++) {
                hash_update($expected, json_encode(['activity_id' => 'DOCUMENT:'.str_pad((string) $i, 8, '0', STR_PAD_LEFT),
                    '_sg_owner_version' => 2, '_sg_owner_status' => 'SCANNING', '_sg_latest_id' => null,
                    '_sg_handoff_state' => 'NOT_ESTABLISHED', '_sg_submitted' => null, '_sg_record_version' => null, '_sg_unknown_for' => null], JSON_THROW_ON_ERROR)."\n");
            }
            $expected = hash_final($expected);
            $stats = ['chunks' => 0, 'bounded_fetch' => true];
            memory_reset_peak_usage();
            $memory = memory_get_usage(true);
            $start = hrtime(true);
            $actual = app(Groups::class)->membership($this->performanceDocumentQuery($n));
            $elapsed = (hrtime(true) - $start) / 1e6;
            $peak = memory_get_peak_usage(true) - $memory;
            $this->assertSame($expected, $actual, 'Chunking must hash every row in exactly the original order and field shape.');
            $this->assertSame($postgres ? (int) ceil($n / 256) : 1, $stats['chunks']);
            $this->assertTrue($stats['bounded_fetch']);
            $this->assertLessThan(8 * 1024 * 1024, $peak);
            $samples[] = ['isolated_virtual_document_rows' => $n, 'hash_ms' => round($elapsed, 3), 'php_managed_peak_delta_bytes' => $peak, ...$stats];
        }
        $this->performanceReceipt('PERFORMANCE_MEMBERSHIP.json', ['samples' => $samples,
            'driver_stream_mode' => $postgres ? 'SERVER_CURSOR_FETCH_256' : 'SQLITE_LAZY_STATEMENT',
            'limits' => 'Virtual authorized-shape rows verify complete hash/order and bounded driver reads; actual DOCUMENT workload is tested separately.']);
    }

    public function test_document_workload_real_tables_whole_scope_at_100_1000_10000_owners(): void
    {
        $f = $this->actor();
        $sku = $this->productSkuFixture('SG-DOCUMENT-LOAD');
        $sku->update(['is_serial_tracked' => false]);
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL statement_timeout = '18s'");
        }
        $headers = $this->headers($f) + ['X-History-Evidence-Contract' => 'p08-event-evidence-v1'];
        $this->getJson($this->url($f), $headers)->assertOk();
        DB::disableQueryLog();
        DB::flushQueryLog();
        $stats = ['queries' => 0, 'db_ms' => 0, 'indexed_column_cast' => false];
        $unknownQuery = null;
        DB::listen(static function ($event) use (&$stats, &$unknownQuery): void {
            $stats['queries']++;
            $stats['db_ms'] += $event->time;
            $stats['indexed_column_cast'] = $stats['indexed_column_cast']
                || str_contains($event->sql, 'CAST(le.stock_document_id AS VARCHAR') || str_contains($event->sql, 'CAST(sd.id AS VARCHAR');
            $plain = strtolower(str_replace('"', '', $event->sql));
            if (str_contains($plain, 'where (_sg_unknown_for is not null or _sg_state = ?')) {
                $unknownQuery = ['sql' => $event->sql, 'bindings' => $event->bindings];
            }
            if ($event->time > 25) {
                $stats['slow_queries'][] = ['ms' => round($event->time, 3), 'sql_bytes' => strlen($event->sql),
                    'kind' => str_starts_with($plain, 'fetch ') ? 'MEMBERSHIP_FETCH' : (str_starts_with($plain, 'declare ') ? 'MEMBERSHIP_DECLARE' : (str_starts_with($plain, 'select count') ? 'COUNT' : 'SELECT_OR_SCHEMA'))];
                usort($stats['slow_queries'], static fn ($a, $b) => $b['ms'] <=> $a['ms']);
                $stats['slow_queries'] = array_slice($stats['slow_queries'], 0, 5);
            }
        });
        $samples = [];
        $loaded = 0;
        foreach ([100, 1000, 10000] as $n) {
            $this->performanceRealDocuments($f, $sku->sku_id, $loaded, $n - $loaded);
            $loaded = $n;
            $rawCount = DB::table('document_status_history as e')->join('stock_documents as d', 'd.id', '=', 'e.stock_document_id')
                ->where('d.dst_warehouse_id', $f['wh']->id)->whereRaw(HistoryTimestamp::expression('document_status_history', 'e.created_at').' <= ?',
                    [HistoryTimestamp::key(now())])->count();
            $recordedCount = DB::table('document_status_history as e')->join('stock_documents as d', 'd.id', '=', 'e.stock_document_id')
                ->where('d.dst_warehouse_id', $f['wh']->id)->where('e.to_status', 'POSTED')->where('e.action', 'post_receipt')
                ->whereRaw(HistoryTimestamp::expression('document_status_history', 'e.created_at').' <= ?',
                    [HistoryTimestamp::key(now())])->count();
            $timings = [];
            foreach (['ALL' => $rawCount, 'WAITING_WEB' => $n - intdiv($n, 10), 'RECORDED' => $recordedCount] as $group => $expected) {
                $stats = ['queries' => 0, 'db_ms' => 0, 'indexed_column_cast' => false];
                memory_reset_peak_usage();
                $memory = memory_get_usage(true);
                $start = hrtime(true);
                $query = $group === 'ALL' ? ['limit' => 20] : ['limit' => 20, 'status_group' => $group];
                $r = $this->getJson($this->url($f, $query), $this->headers($f) + ['X-History-Evidence-Contract' => 'p08-event-evidence-v1']);
                $ms = (hrtime(true) - $start) / 1e6;
                $peak = memory_get_peak_usage(true) - $memory;
                $this->performanceReceipt('PERFORMANCE_DOCUMENT_LAST_READ.json', ['owner_count' => $n, 'group' => $group,
                    'http_status' => $r->status(), 'http_ms' => round($ms, 3), 'statistics' => $stats, 'status' => 'DIAGNOSTIC_NOT_FINAL_PASS']);
                $r->assertOk()->assertJsonPath('meta.total', $expected)->assertJsonPath('meta.availableTotal', $expected)
                    ->assertJsonCount(min(20, $expected), 'data');
                $this->assertFalse($stats['indexed_column_cast']);
                $this->assertLessThan(20000, $ms, 'Full-source records must finish within the unchanged native client20s budget on this isolated workload.');
                $timings[$group] = ['http_ms' => round($ms, 3), 'peak_php_delta_bytes' => $peak, 'expected_activity_total' => $expected, ...$stats];
                if ($group === 'ALL') {
                    if (DB::getDriverName() === 'pgsql' && $n <= 1000 && $unknownQuery !== null) {
                        $this->performanceReceipt('PERFORMANCE_DOCUMENT_PLAN.json', ['owner_count' => $n, 'unknown_count_plan' => $this->performancePlan($unknownQuery)]);
                    }
                    $start = hrtime(true);
                    $summary = $this->getJson($this->url($f, [], 'summary'), $this->headers($f));
                    $ms = (hrtime(true) - $start) / 1e6;
                    $summary->assertOk()->assertJsonPath('data.grandTotal', $expected)->assertJsonPath('data.availableTotal', $expected);
                    $this->assertLessThan(20000, $ms);
                    $timings['SUMMARY'] = ['http_ms' => round($ms, 3)];
                }
            }
            $samples[] = ['real_stock_documents' => $n, 'manual_history_rows_minimum' => 2 * $n,
                'persisted_handoffs' => $n, 'posted_documents_with_line_and_ledger' => intdiv($n, 10), 'reads' => $timings];
            $this->performanceReceipt('PERFORMANCE_REAL_DOCUMENTS_IN_PROGRESS.json', ['status' => 'IN_PROGRESS_NOT_FINAL', 'samples' => $samples]);
        }
        $this->performanceReceipt('PERFORMANCE_REAL_DOCUMENTS.json', ['samples' => $samples,
            'fixture_kind' => 'ACTUAL_TEST_SCHEMA_OWNERS_HISTORY_HANDOFF_LINES_LEDGER_NOT_VIRTUAL_MEMBERSHIP',
            'limits' => 'Synthetic disposable DB only, no DEV dump/seed/repair. Client budget unchanged20s; timings are not DEV/native acceptance.']);
    }

    private function performanceRealDocuments(array $f, string $sku, int $offset, int $count): void
    {
        $old = now('UTC')->subHours(2);
        $new = now('UTC')->subHour();
        $naive = DB::getDriverName() === 'pgsql' && in_array(strtolower(Schema::getColumnType('document_status_history', 'created_at')), ['timestamp', 'timestamp without time zone'], true);
        $oldHistory = $naive ? $old->copy()->setTimezone('Asia/Ho_Chi_Minh')->format('Y-m-d H:i:s.u') : $old->format('Y-m-d H:i:s.uP');
        $newHistory = $naive ? $new->copy()->setTimezone('Asia/Ho_Chi_Minh')->format('Y-m-d H:i:s.u') : $new->format('Y-m-d H:i:s.uP');
        while ($count > 0) {
            $size = min(200, $count);
            $documents = $events = $handoffs = $lines = $movements = $posted = [];
            for ($i = 1; $i <= $size; $i++) {
                $number = $offset + $i;
                $doc = (string) Str::uuid();
                $post = $number % 10 === 0;
                $documents[] = ['id' => $doc, 'doc_type' => 'receipt', 'doc_no' => 'PN-R1-LOAD-'.str_pad((string) $number, 8, '0', STR_PAD_LEFT),
                    'doc_date' => '2026-12-01', 'status' => 'SCANNING', 'dst_warehouse_id' => $f['wh']->id, 'created_by' => $f['user']->user_id,
                    'updated_by' => $f['user']->user_id, 'version' => 2, 'create_idempotency_key' => (string) Str::uuid(), 'created_at' => $old, 'updated_at' => $new];
                $events[] = ['id' => (string) Str::uuid(), 'stock_document_id' => $doc, 'from_status' => null, 'to_status' => 'DRAFT',
                    'action' => 'create', 'changed_by' => $f['user']->user_id, 'created_at' => $oldHistory];
                $events[] = ['id' => (string) Str::uuid(), 'stock_document_id' => $doc, 'from_status' => 'DRAFT', 'to_status' => $post ? 'POSTED' : 'SCANNING',
                    'action' => $post ? 'post_receipt' : 'scan_start', 'changed_by' => $f['user']->user_id, 'created_at' => $newHistory];
                $handoffs[] = ['stock_document_id' => $doc, 'source' => 'INBOUND', 'warehouse_id' => $f['wh']->id,
                    'document_version_at_record' => 2, 'submitted_at' => $new->toIso8601String()];
                if ($post) {
                    $line = (string) Str::uuid();
                    $id = (string) Str::uuid();
                    $lines[] = ['id' => $line, 'stock_document_id' => $doc, 'line_no' => 1, 'product_id' => $sku,
                        'qty_planned' => 1, 'qty_actual' => 1, 'scanned_qty' => 1, 'created_at' => $new, 'updated_at' => $new];
                    $movements[] = ['id' => $id, 'movement_no' => 'R1-'.str_replace('-', '', $id), 'business_key' => 'R1DOC-'.str_replace('-', '', $id),
                        'movement_type' => 'RECEIPT', 'warehouse_id' => $f['wh']->id, 'product_id' => $sku, 'sku_id' => $sku, 'stock_status' => 'AVAILABLE',
                        'qty_before' => 0, 'qty_delta' => 1, 'qty_after' => 1, 'quantity' => 1, 'stock_document_id' => $doc,
                        'stock_document_line_id' => $line, 'created_by' => $f['user']->user_id, 'source_type' => 'RECEIPT',
                        'source_id' => $doc, 'source_line_id' => $line, 'occurred_at' => $new, 'created_at' => $new];
                    $posted[] = $doc;
                }
            }
            DB::table('stock_documents')->insert($documents);
            DB::table('document_status_history')->insert($events);
            DB::table('mini_app_web_post_handoffs')->insert($handoffs);
            if ($lines !== []) {
                DB::table('stock_document_lines')->insert($lines);
                DB::table('stock_movements')->insert($movements);
                DB::table('stock_documents')->whereIn('id', $posted)->update(['status' => 'POSTED']);
            }
            $offset += $size;
            $count -= $size;
        }
    }

    private function performanceLookups(array $f, string $sku, int $count): void
    {
        $time = now('UTC')->subHour()->format('Y-m-d H:i:s.uP');
        $legacyTime = now('Asia/Ho_Chi_Minh')->subHour()->format('Y-m-d H:i:s');
        $snapshot = json_encode(['id' => $sku, 'kind' => 'SKU', 'skuId' => $sku, 'warehouseId' => $f['wh']->id,
            'readTarget' => ['method' => 'GET', 'url' => '/api/v1/mini-app/catalog/skus/'.$sku, 'requiredQuery' => ['warehouse_id' => $f['wh']->id]]], JSON_THROW_ON_ERROR);
        while ($count > 0) {
            $size = min(250, $count);
            $batches = $events = $receipts = [];
            for ($i = 0; $i < $size; $i++) {
                $session = (string) Str::uuid();
                $event = (string) Str::uuid();
                $key = (string) Str::uuid();
                $batches[] = ['scan_batch_id' => $session, 'source_type' => 'LOOKUP', 'source_id' => null,
                    'warehouse_id' => $f['wh']->id, 'created_by' => $f['user']->user_id, 'created_at' => $legacyTime];
                $events[] = ['scan_event_id' => $event, 'scan_batch_id' => $session, 'raw_code' => 'ISOLATED-LOOKUP',
                    'physical_code_id' => null, 'resolved_object_type' => 'SKU', 'resolved_object_id' => $sku, 'result_status' => 'RESOLVED', 'created_at' => $legacyTime];
                $receipts[] = ['request_id' => $key, 'actor_id' => $f['user']->user_id, 'auth_session_id' => (string) Str::uuid(),
                    'warehouse_id' => $f['wh']->id, 'session_id' => $session, 'event_id' => $event, 'request_hash' => hash('sha256', $key),
                    'state' => 'SUCCEEDED', 'recorded_at' => $time, 'target_type' => 'SKU', 'target_id' => $sku, 'sku_id' => $sku, 'target_snapshot' => $snapshot];
            }
            DB::table('scan_batches')->insert($batches);
            DB::table('scan_record_events')->insert($events);
            DB::table('mini_app_lookup_scan_receipts')->insert($receipts);
            $count -= $size;
        }
    }

    private function performanceDocumentQuery(int $n): Builder
    {
        $id = DB::getDriverName() === 'pgsql' ? "lpad(CAST(i AS TEXT),8,'0')" : "printf('%08d',i)";
        $sql = "WITH RECURSIVE nums(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM nums WHERE i < $n) "
            ."SELECT 'DOCUMENT' AS source, 'DOCUMENT:' || $id AS activity_id, CAST(2 AS INTEGER) AS _sg_owner_version, 'SCANNING' AS _sg_owner_status, "
            ."NULL AS _sg_latest_id, 'NOT_ESTABLISHED' AS _sg_handoff_state, NULL AS _sg_submitted, NULL AS _sg_record_version, NULL AS _sg_unknown_for FROM nums";

        return DB::query()->fromRaw('('.$sql.') AS perf_membership');
    }

    private function performanceReceipt(string $name, array $data): void
    {
        $dir = getenv('P08_GROUP_FIXTURES');
        if (is_string($dir) && $dir !== '') {
            file_put_contents($dir.'/'.$name, json_encode(['kind' => 'ISOLATED_SYNTHETIC_PERFORMANCE_NOT_DEV_SMOKE',
                'driver' => DB::getDriverName(), 'db_version' => DB::getDriverName() === 'pgsql' ? DB::scalar('SELECT version()') : DB::scalar('SELECT sqlite_version()'),
                'source_sha256' => hash_file('sha256', base_path('Modules/Warehouse/app/Support/P08StatusGroups.php')), ...$data], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        }
    }

    private function performancePlan(array $query): array
    {
        if (DB::getDriverName() === 'sqlite') {
            return ['kind' => 'EXPLAIN_QUERY_PLAN_NOT_EXECUTION_LOOPS', 'steps' => array_map(static fn ($row) => $row->detail,
                DB::select('EXPLAIN QUERY PLAN '.$query['sql'], $query['bindings']))];
        }
        $row = DB::selectOne('EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) '.$query['sql'], $query['bindings']);
        $plan = json_decode(array_values((array) $row)[0], true, flags: JSON_THROW_ON_ERROR)[0];
        $nodes = [];
        $visit = static function (array $node) use (&$nodes, &$visit): void {
            $nodes[] = array_intersect_key($node, array_flip(['Node Type', 'Relation Name', 'Alias', 'Actual Rows', 'Actual Loops', 'Actual Total Time', 'Peak Memory Usage', 'Shared Hit Blocks', 'Shared Read Blocks']));
            foreach ($node['Plans'] ?? [] as $child) {
                $visit($child);
            }
        };
        $visit($plan['Plan']);

        return ['kind' => 'ISOLATED_EXPLAIN_ANALYZE_COUNT_NOT_DEV_SMOKE', 'execution_ms' => $plan['Execution Time'],
            'planning_ms' => $plan['Planning Time'] ?? null, 'jit_timing' => $plan['JIT']['Timing'] ?? null, 'nodes' => $nodes];
    }

    private function removeScanAdapter(): \Closure
    {
        if (DB::getDriverName() === 'sqlite') {
            $view = DB::table('sqlite_master')->where('type', 'view')->where('name', 'scan_events')->value('sql');
        } else {
            $row = DB::selectOne("SELECT pg_get_viewdef(c.oid,true) AS definition FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname='public' AND c.relname='scan_events' AND c.relkind='v'");
            $view = $row === null ? null : 'CREATE VIEW scan_events AS '.$row->definition;
        }
        if ($view !== null) {
            DB::statement('DROP VIEW scan_events');

            return static fn () => DB::statement($view);
        }
        Schema::rename('scan_events', 'isolated_missing_scan_events');

        return static fn () => Schema::rename('isolated_missing_scan_events', 'scan_events');
    }

    private function postedMovement(array $f, string $doc, ?string $warehouse = null): void
    {
        $sku = $this->productSkuFixture('SG-POST-'.Str::upper(Str::random(8)));
        $line = (string) Str::uuid();
        $id = (string) Str::uuid();
        DB::table('stock_document_lines')->insert(['id' => $line, 'stock_document_id' => $doc, 'line_no' => 1, 'product_id' => $sku->sku_id,
            'qty_planned' => 1, 'qty_actual' => 1, 'scanned_qty' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('stock_movements')->insert(['id' => $id, 'movement_no' => 'SG-'.str_replace('-', '', $id), 'business_key' => 'SGPOST-'.str_replace('-', '', $id),
            'movement_type' => 'RECEIPT', 'warehouse_id' => $warehouse ?? $f['wh']->id, 'product_id' => $sku->sku_id, 'sku_id' => $sku->sku_id,
            'stock_status' => 'AVAILABLE', 'qty_before' => 0, 'qty_delta' => 1, 'qty_after' => 1, 'quantity' => 1,
            'stock_document_id' => $doc, 'stock_document_line_id' => $line, 'created_by' => $f['user']->user_id, 'source_type' => 'RECEIPT',
            'source_id' => $doc, 'source_line_id' => $line, 'occurred_at' => now()->subHour(), 'created_at' => now()->subHour()]);
    }

    private function actor(array $rights = self::RIGHTS): array
    {
        $wh = $this->warehouseFixture();
        $suffix = substr((string) Str::uuid(), 0, 8);
        $user = User::create(['username' => 'sg_'.$suffix, 'display_name' => 'Isolated R1 Actor', 'email' => 'sg_'.$suffix.'@wms-hoanam.test', 'password_hash' => Hash::make('Isolated-Only-123!'), 'status' => 'ACTIVE', 'version' => 1]);
        $role = Role::create(['role_code' => 'SG_'.$suffix, 'role_name' => 'Isolated status groups', 'scope_type' => 'WAREHOUSE', 'status' => 'ACTIVE']);
        $user->roles()->attach($role->role_id, ['user_role_id' => (string) Str::uuid(), 'scope_ref' => $wh->id]);
        foreach ($rights as $key) {
            $p = Permission::firstOrCreate(['permission_key' => $key], ['permission_name' => $key, 'scope_type' => 'FUNCTION', 'status' => 'ACTIVE']);
            $role->permissions()->attach($p->permission_id, ['role_permission_id' => (string) Str::uuid()]);
        }
        $this->headers(['token' => ''], false);
        $token = $this->browserLogin($user->email, 'Isolated-Only-123!')->assertOk()->json('data.access_token');
        $token = $this->postJson('/api/v1/auth/switch-context', ['context_type' => 'WAREHOUSE', 'context_id' => $wh->id], $this->headers(['token' => $token], false))->assertOk()->json('data.access_token');

        return compact('user', 'token', 'wh', 'role');
    }

    private function document(array $f, string $status, bool $handoff, int $recordVersion = 2, mixed $at = null): array
    {
        $at ??= now('UTC')->subHour();
        $doc = (string) Str::uuid();
        DB::table('stock_documents')->insert(['id' => $doc, 'doc_type' => 'receipt', 'doc_no' => 'PN-SG-'.Str::upper(Str::random(10)), 'doc_date' => '2026-12-01',
            'status' => $status, 'dst_warehouse_id' => $f['wh']->id, 'created_by' => $f['user']->user_id, 'updated_by' => $f['user']->user_id,
            'version' => 2, 'create_idempotency_key' => (string) Str::uuid(), 'created_at' => $at, 'updated_at' => $at]);
        $event = $this->history($doc, $f, $status, $at);
        if ($handoff) {
            DB::table('mini_app_web_post_handoffs')->insert(['stock_document_id' => $doc, 'source' => 'INBOUND', 'warehouse_id' => $f['wh']->id,
                'document_version_at_record' => $recordVersion, 'submitted_at' => $at->toIso8601String()]);
        }

        return [$doc, $event];
    }

    private function history(string $doc, array $f, string $status, mixed $at): string
    {
        $id = (string) Str::uuid();
        $aware = $at->format('Y-m-d H:i:s.uP');
        if (DB::getDriverName() === 'pgsql' && in_array(strtolower(Schema::getColumnType('document_status_history', 'created_at')), ['timestamp', 'timestamp without time zone'], true)) {
            $aware = $at->copy()->setTimezone('Asia/Ho_Chi_Minh')->format('Y-m-d H:i:s.u');
        }
        DB::table('document_status_history')->insert(['id' => $id, 'stock_document_id' => $doc, 'from_status' => 'DRAFT', 'to_status' => $status,
            'action' => $status === 'POSTED' ? 'post_receipt' : 'scan_start', 'changed_by' => $f['user']->user_id,
            'created_at' => $aware]);

        return $id;
    }

    private function headers(array $f, bool $optIn = true): array
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();

        return ['Authorization' => 'Bearer '.$f['token']] + ($optIn ? [Groups::HEADER => Groups::CONTRACT] : []);
    }

    private function url(array $f, array $query = [], string $operation = 'records'): string
    {
        return '/api/v1/mini-app/history/'.$operation.'?'.http_build_query(['warehouse_id' => $f['wh']->id, ...$query]);
    }

    private function protected(): array
    {
        return array_map(fn ($t) => DB::table($t)->orderBy('id')->get()->toJson(), ['stock_documents', 'stock_movements', 'inventory_balances']);
    }

    private function fixture(string $name, $response): void
    {
        $dir = getenv('P08_GROUP_FIXTURES');
        if (! is_string($dir) || $dir === '') {
            return;
        }
        $headers = array_intersect_key($response->headers->all(), array_flip(['content-type', 'cache-control', 'vary', 'x-request-id', 'x-content-type-options', 'etag']));
        file_put_contents($dir.'/'.$name, json_encode(['evidence_kind' => 'ISOLATED_HTTP_TEST_NOT_LIVE_NATIVE_SMOKE', 'http_status' => $response->status(), 'headers' => $headers, 'body' => $response->json()], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }
}
