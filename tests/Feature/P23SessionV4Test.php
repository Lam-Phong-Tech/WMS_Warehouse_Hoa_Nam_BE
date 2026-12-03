<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\AuditLog\Services\AuditLogger;
use Modules\Auth\Models\Permission;
use Modules\Auth\Models\Role;
use Modules\Auth\Models\User;
use Modules\Warehouse\Models\Warehouse;
use Tests\Feature\Concerns\BuildsScanDrivenInbound;
use Tests\Feature\Concerns\InteractsWithBrowserSession;
use Tests\Feature\Concerns\OpensWarrantyCaseForComponentIssue;
use Tests\Feature\Concerns\PreparesOutboundFixtures;
use Tests\TestCase;

/** Fixtures exist only in disposable test databases; never live UAT evidence. */
class P23SessionV4Test extends TestCase
{
    use BuildsScanDrivenInbound, InteractsWithBrowserSession, OpensWarrantyCaseForComponentIssue, PreparesOutboundFixtures, RefreshDatabase;

    private const HEADER = 'X-Scan-Session-Contract';

    private const CONTRACT = 'mini-app-p23-read-v4';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        // PG timestamp(0) rounds fractional seconds; pin the fixture instant so
        // an immediately queried fixture is not newer than the read upper bound.
        $this->travelTo(now()->startOfSecond());
    }

    public function test_v4_is_explicit_and_v3_wire_semantics_are_preserved(): void
    {
        $f = $this->reader();
        $id = $this->batch($f);
        $this->getJson($this->url($f), $this->headers($f, false))->assertOk()->assertJsonPath('meta.contract', 'mini-app-p23-read-v3');
        $this->getJson($this->url($f), $this->headers($f))->assertOk()->assertJsonPath('meta.contract', self::CONTRACT)
            ->assertJsonPath('data.0.contract', self::CONTRACT)->assertJsonPath('meta.revision', 'p23-session-evidence-r2');
        $this->getJson($this->url($f, $id), $this->headers($f))->assertOk()->assertJsonPath('meta.contract', 'mini-app-p08-v1')
            ->assertJsonPath('meta.p23_contract', self::CONTRACT)->assertJsonPath('data.p23.contract', self::CONTRACT)
            ->assertJsonPath('meta.p23_revision', 'p23-session-evidence-r2');
        $this->getJson($this->url($f), array_replace($this->headers($f), [self::HEADER => 'unknown']))->assertStatus(422);
        $this->getJson($this->url($f), array_replace($this->headers($f), [self::HEADER => 'mini-app-p23-read-v3']))->assertOk()
            ->assertJsonPath('meta.contract', 'mini-app-p23-read-v3');
        $this->getJson($this->url($f), $this->headers($f) + ['X-Read-Fields-Contract' => 'explicit-read-fields-v1'])->assertStatus(422);
    }

    public function test_legacy_gaps_and_batch_creator_are_never_invented_as_scanner_or_session_clock(): void
    {
        $f = $this->reader();
        $id = $this->batch($f, ['ACCEPTED', 'DUPLICATE', 'RESOLVED', 'REJECTED']);
        $r = $this->getJson($this->url($f, $id), $this->headers($f))->assertOk()
            ->assertJsonPath('data.p23.batch.batchNo', null)->assertJsonPath('data.p23.batch.startedAt', null)
            ->assertJsonPath('data.p23.batch.endedAt', null)->assertJsonPath('data.p23.batch.status', null)
            ->assertJsonPath('data.p23.batch.fieldSources.batchNo.status', 'NOT_RECORDED')
            ->assertJsonPath('data.p23.batch.actor.userId', $f['user']->user_id)
            ->assertJsonPath('data.p23.batch.scanners', null)->assertJsonPath('data.p23.batch.scannersStatus', 'NOT_RECORDED')
            ->assertJsonPath('data.p23.summary.verifiedValidCodes.value', 1)
            ->assertJsonPath('data.p23.summary.explicitRejectedAttempts.value', 1)
            ->assertJsonPath('data.p23.summary.duplicateAttempts.value', 1)
            ->assertJsonPath('data.p23.summary.issuedComponentQuantity.value', null);
        $this->assertSame(4, $r->json('data.p23.counts.total'));
        $this->assertSame('RESOLVED', collect($r->json('data.p23.events'))->firstWhere('status', 'RESOLVED')['status']);
        $this->assertSame('RESOLVED_NOT_ACCEPTED', collect($r->json('data.p23.events'))->firstWhere('status', 'RESOLVED')['acceptanceStatus']);
    }

    public function test_complete_persisted_optional_metadata_and_safe_codes_have_explicit_sources(): void
    {
        $this->optionalMetadata();
        $f = $this->reader(['inventory.trace', 'iam.user.view']);
        $id = $this->batch($f, ['ACCEPTED']);
        DB::table('scan_batches')->where('scan_batch_id', $id)->update(['batch_no' => 'TC41-TEST-0001',
            'started_at' => '2026-11-09 08:00:00', 'ended_at' => '2026-11-09 08:10:00', 'status' => 'ENDED']);
        DB::table('scan_record_events')->where('scan_batch_id', $id)->update(['actor_id' => $f['user']->user_id,
            'actor_display_name' => 'Historical TEST scanner', 'code_type' => 'QR', 'quantity' => 3]);
        $r = $this->getJson($this->url($f, $id), $this->headers($f))->assertOk()
            ->assertJsonPath('data.p23.batch.batchNo', 'TC41-TEST-0001')
            ->assertJsonPath('data.p23.batch.startedAt', '2026-11-09T01:00:00.000000Z')
            ->assertJsonPath('data.p23.batch.endedAt', '2026-11-09T01:10:00.000000Z')
            ->assertJsonPath('data.p23.batch.scanners.0.userId', $f['user']->user_id)
            ->assertJsonPath('data.p23.batch.scanners.0.displayName', 'Historical TEST scanner')
            ->assertJsonPath('data.p23.events.0.displayCode', 'TC41-CODE-001')
            ->assertJsonPath('data.p23.events.0.codeType', 'QR')->assertJsonPath('data.p23.events.0.quantity', 3)
            ->assertJsonPath('data.p23.events.0.actor.source', 'scan_record_events.actor_id');
        $this->writeExample('isolated-complete-not-live.json', $r->json());
    }

    public function test_raw_codes_require_extra_permission_and_secrets_remain_hidden_even_with_it(): void
    {
        $f = $this->reader();
        $id = $this->batch($f, ['ACCEPTED']);
        $this->getJson($this->url($f, $id), $this->headers($f))->assertOk()->assertJsonPath('data.p23.events.0.displayCode', null)
            ->assertJsonPath('data.p23.events.0.fieldSources.displayCode.status', 'REDACTED_PERMISSION');
        $f = $this->reader(['inventory.trace']);
        $id = $this->batch($f, ['ACCEPTED']);
        $this->optionalMetadata();
        foreach (['https://example.test/?token=private-TC41-needle', '0900000000', 'private@example.test', 'eyJprivateJWTneedle'] as $unsafe) {
            DB::table('scan_record_events')->where('scan_batch_id', $id)->update(['raw_code' => $unsafe, 'code_type' => 'QR']);
            foreach ([$this->url($f), $this->url($f, $id)] as $url) {
                $r = $this->getJson($url, $this->headers($f))->assertOk();
                $this->assertStringNotContainsString($unsafe, $r->getContent());
            }
        }
    }

    public function test_valid_codes_are_distinct_not_attempt_count_and_unknown_identity_stays_null(): void
    {
        $f = $this->reader();
        $id = $this->batch($f, ['ACCEPTED', 'ACCEPTED', 'DUPLICATE', 'RESOLVED', 'ERROR']);
        $this->getJson($this->url($f, $id), $this->headers($f))->assertOk()
            ->assertJsonPath('data.p23.summary.verifiedValidCodes.value', 1)
            ->assertJsonPath('data.p23.summary.explicitRejectedAttempts.value', 0)
            ->assertJsonPath('data.p23.summary.duplicateAttempts.value', 1);
        DB::table('scan_record_events')->where('scan_batch_id', $id)->where('result_status', 'ACCEPTED')->update(['raw_code' => '']);
        $this->getJson($this->url($f, $id), $this->headers($f))->assertOk()
            ->assertJsonPath('data.p23.summary.verifiedValidCodes.value', null)
            ->assertJsonPath('data.p23.summary.verifiedValidCodes.status', 'IDENTITY_NOT_RECORDED');
    }

    public function test_source_id_alone_never_creates_a_navigation_link(): void
    {
        $f = $this->reader(['outbound.view', 'documents.read']);
        $id = $this->batch($f);
        DB::table('scan_batches')->where('scan_batch_id', $id)->update(['source_type' => 'ISSUE_DOCUMENT', 'source_id' => (string) Str::uuid()]);
        $this->getJson($this->url($f, $id), $this->headers($f))->assertOk()
            ->assertJsonPath('data.p23.batch.primaryDocument', null)->assertJsonCount(0, 'data.p23.relatedDocuments')
            ->assertJsonPath('data.p23.batch.relatedDocumentsStatus', 'NOT_ESTABLISHED');
    }

    public function test_permissions_warehouse_and_tenant_are_still_enforced(): void
    {
        $f = $this->reader([], false);
        $id = $this->batch($f);
        foreach ([$this->url($f), $this->url($f, $id)] as $url) {
            $this->getJson($url, $this->headers($f))->assertForbidden();
        }
        $f = $this->reader();
        $other = Warehouse::create(['code' => 'TC41-OTHER', 'name' => 'Foreign TEST warehouse', 'status' => 'INACTIVE']);
        $id = $this->batch($f);
        DB::table('scan_batches')->where('scan_batch_id', $id)->update(['warehouse_id' => $other->id]);
        $this->getJson($this->url($f, $id), $this->headers($f))->assertNotFound();
        Schema::table('scan_batches', fn ($t) => $t->uuid('tenant_id')->nullable());
        $this->getJson($this->url($f), $this->headers($f))->assertStatus(503);
    }

    public function test_events_keep_stable_ids_cursor_scope_and_full_session_metrics(): void
    {
        $f = $this->reader();
        $id = $this->batch($f, array_fill(0, 7, 'ACCEPTED'));
        $first = $this->getJson($this->url($f, $id, ['limit' => 2]), $this->headers($f))->assertOk()
            ->assertJsonCount(2, 'data.p23.events')->assertJsonPath('data.p23.counts.total', 7);
        $cursor = $first->json('meta.nextCursor');
        $this->getJson($this->url($f, $id, ['limit' => 2, 'cursor' => $cursor]), $this->headers($f, false))->assertStatus(422);
        $ids = array_column($first->json('data.p23.events'), 'eventId');
        while ($cursor !== null) {
            $page = $this->getJson($this->url($f, $id, ['limit' => 2, 'cursor' => $cursor]), $this->headers($f))->assertOk()
                ->assertJsonPath('data.p23.summary.verifiedValidCodes.value', 1);
            $ids = [...$ids, ...array_column($page->json('data.p23.events'), 'eventId')];
            $cursor = $page->json('meta.nextCursor');
        }
        $this->assertCount(7, $ids);
        $this->assertCount(7, array_unique($ids));
    }

    public function test_partial_source_totals_and_latest_are_not_silently_complete(): void
    {
        $f = $this->reader();
        $id = $this->batch($f);
        Schema::rename('scan_record_events', 'tc41_unavailable');
        try {
            $this->getJson($this->url($f), $this->headers($f))->assertOk()->assertJsonPath('meta.total', null)
                ->assertJsonPath('data.0.summary.verifiedValidCodes.value', null)->assertJsonPath('data.0.latestEvent', null)
                ->assertJsonMissingPath('meta.count_evidence');
        } finally {
            Schema::rename('tc41_unavailable', 'scan_record_events');
        }
    }

    public function test_posted_component_quantity_and_links_require_exact_owner_event_and_ledger(): void
    {
        $f = $this->componentFixture();
        $doc = $this->componentDocument($f, true, 3);
        $id = DB::table('scan_batch')->where('source_type', 'COMPONENT_ISSUE_DOCUMENT')->where('source_id', $doc)->value('scan_batch_id');
        $before = $this->fingerprint();
        $response = $this->getJson($this->url($f, $id), $this->headers($f))->assertOk();
        $this->writeExample('isolated-component-debug.json', $response->json());
        $response
            ->assertJsonPath('data.p23.batch.primaryDocument.id', $doc)
            ->assertJsonPath('data.p23.batch.primaryDocument.kind', 'COMPONENT_ISSUE')
            ->assertJsonCount(2, 'data.p23.relatedDocuments')
            ->assertJsonPath('data.p23.summary.issuedComponentQuantity.value', 3)
            ->assertJsonPath('data.p23.summary.issuedComponentQuantity.status', 'VERIFIED_POSTED_LEDGER')
            ->assertJsonPath('data.p23.summary.verifiedValidCodes.value', 1)
            ->assertJsonPath('data.p23.events.0.quantity', 3);
        $this->assertSame($before, $this->fingerprint());
    }

    public function test_unposted_issue_and_foreign_case_never_prove_issued_quantity_or_links(): void
    {
        $f = $this->componentFixture();
        $doc = $this->componentDocument($f, false, 2);
        $id = DB::table('scan_batch')->where('source_type', 'COMPONENT_ISSUE_DOCUMENT')->where('source_id', $doc)->value('scan_batch_id');
        $response = $this->getJson($this->url($f, $id), $this->headers($f))->assertOk();
        $this->writeExample('isolated-unposted-debug.json', $response->json());
        $response
            ->assertJsonPath('data.p23.summary.issuedComponentQuantity.value', null)
            ->assertJsonPath('data.p23.summary.issuedComponentQuantity.status', 'NOT_POSTED');
        $foreign = Warehouse::create(['code' => 'TC41-CASE-OTHER', 'name' => 'Foreign TEST', 'status' => 'INACTIVE']);
        DB::table('warranty_case_warehouse_owners')->where('warranty_case_id', $f['case_id'])->update(['warehouse_id' => $foreign->id]);
        $this->getJson($this->url($f, $id), $this->headers($f))->assertOk()
            ->assertJsonCount(0, 'data.p23.relatedDocuments')->assertJsonPath('data.p23.summary.issuedComponentQuantity.value', null);
    }

    public function test_posted_receipt_link_does_not_complete_the_batch_or_turn_received_units_into_issued_units(): void
    {
        $f = $this->componentFixture();
        $id = DB::table('scan_batch')->where('source_type', 'RECEIPT_DOCUMENT')->where('source_id', $f['inbound_document'])->value('scan_batch_id');
        $this->assertNotNull($id);
        $this->getJson($this->url($f, $id), $this->headers($f))->assertOk()
            ->assertJsonPath('data.p23.batch.primaryDocument.kind', 'INBOUND')
            ->assertJsonPath('data.p23.batch.primaryDocument.id', $f['inbound_document'])
            ->assertJsonPath('data.p23.batch.primaryDocument.status', 'POSTED')
            ->assertJsonPath('data.p23.batch.status', null)->assertJsonPath('data.p23.batch.endedAt', null)
            ->assertJsonPath('data.p23.summary.issuedComponentQuantity.value', null)
            ->assertJsonPath('data.p23.summary.issuedComponentQuantity.status', 'NOT_APPLICABLE');
    }

    public function test_unknown_event_quantity_and_names_are_not_filled_from_current_catalog(): void
    {
        $f = $this->reader(['inventory.trace', 'iam.user.view']);
        $id = $this->batch($f);
        $before = $this->fingerprint();
        $r = $this->getJson($this->url($f, $id), $this->headers($f))->assertOk()
            ->assertJsonPath('data.p23.events.0.quantity', null)->assertJsonPath('data.p23.events.0.actor.userId', null)
            ->assertJsonPath('data.p23.events.0.actor.displayName', null);
        $this->assertStringNotContainsString('Current name must not fill history', $r->getContent());
        $this->assertSame($before, $this->fingerprint());
        $this->writeExample('isolated-legacy-not-live.json', $r->json());
    }

    public function test_valid_without_readable_owner_relation_is_unknown_not_a_false_zero(): void
    {
        $f = $this->reader();
        $id = $this->batch($f, ['VALID']);
        DB::table('scan_batches')->where('scan_batch_id', $id)->update(['source_type' => 'ISSUE_DOCUMENT', 'source_id' => (string) Str::uuid()]);
        $this->getJson($this->url($f, $id), $this->headers($f))->assertOk()
            ->assertJsonPath('data.p23.summary.verifiedValidCodes.value', null)
            ->assertJsonPath('data.p23.summary.verifiedValidCodes.status', 'REDACTED_PERMISSION')
            ->assertJsonPath('data.p23.batch.relatedDocumentsStatus', 'REDACTED_PERMISSION');
    }

    public function test_command_audit_is_not_promoted_to_event_scanner_and_no_current_name_is_hydrated(): void
    {
        $f = $this->reader(['iam.user.view']);
        $id = $this->batch($f);
        $other = User::create(['username' => 'tc41_other', 'display_name' => 'Current scanner name is not a snapshot',
            'password_hash' => Hash::make(bin2hex(random_bytes(20))), 'status' => 'ACTIVE', 'version' => 1]);
        $event = DB::table('scan_record_events')->where('scan_batch_id', $id)->value('scan_event_id');
        AuditLogger::record('SCAN', 'scan_event', $event, $other->user_id, (string) Str::uuid(),
            afterData: ['scan_batch_id' => $id], result: 'SUCCESS');
        $r = $this->getJson($this->url($f, $id), $this->headers($f))->assertOk()
            ->assertJsonPath('data.p23.batch.actor.userId', $f['user']->user_id)
            ->assertJsonPath('data.p23.events.0.actor.userId', null)
            ->assertJsonPath('data.p23.events.0.actor.displayName', null);
        $this->assertStringNotContainsString('Current scanner name is not a snapshot', $r->getContent());
    }

    public function test_owned_legacy_product_event_has_qualified_recorder_code_and_quantity_not_a_scanner(): void
    {
        $f = $this->ownedProduct();
        $before = $this->fingerprint();
        $r = $this->getJson($this->url($f, $f['batch']), $this->headers($f))->assertOk()
            ->assertJsonPath('data.p23.batch.status', null)->assertJsonPath('data.p23.batch.startedAt', null)
            ->assertJsonPath('data.p23.batch.endedAt', null)->assertJsonPath('data.p23.batch.scanners', null)
            ->assertJsonPath('data.p23.events.0.actor.userId', null)
            ->assertJsonPath('data.p23.events.0.recorderReference.userId', $f['user']->user_id)
            ->assertJsonPath('data.p23.events.0.recorderReference.role', 'SOURCE_DOCUMENT_RECORDER_NOT_EVENT_SCANNER')
            ->assertJsonPath('data.p23.events.0.recorderReference.source', 'outbound_item_matches.matched_by')
            ->assertJsonPath('data.p23.events.0.displayCode', $f['code'])->assertJsonPath('data.p23.events.0.codeType', null)
            ->assertJsonPath('data.p23.events.0.quantity', 1)->assertJsonPath('data.p23.events.0.status', 'VALID')
            ->assertJsonPath('data.p23.events.0.acceptanceStatus', 'VERIFIED_VALID_CODE_NOT_ACCEPTED')
            ->assertJsonPath('data.p23.summary.verifiedValidCodes.value', 1)->assertJsonPath('data.p23.counts.accepted', 0)
            ->assertJsonPath('data.p23.summary.issuedComponentQuantity.value', null)
            ->assertJsonPath('data.p23.summary.issuedComponentQuantity.status', 'NOT_APPLICABLE')
            ->assertJsonPath('data.p23.batch.primaryDocument.id', $f['document'])
            ->assertJsonPath('data.p23.batch.primaryDocument.status', 'SCANNING')
            ->assertJsonPath('data.p23.events.0.occurredAt', null)
            ->assertJsonPath('data.p23.events.0.createdAt', $f['at']->copy()->utc()->toISOString())
            ->assertJsonPath('data.p23.batch.scanActivity.firstScannedAt', null)->assertJsonPath('data.p23.batch.scanActivity.lastScannedAt', null)
            ->assertJsonPath('data.p23.batch.recorders.0.currentDirectoryName', $f['user']->display_name);
        $this->assertSame($before, $this->fingerprint());
        $this->writeExample('tc23-owned-product-qualified-not-live.json', $r->json());
    }

    public function test_wrong_owner_or_resolved_item_does_not_prove_link_or_validity(): void
    {
        $f = $this->ownedProduct();
        DB::table('scan_batch')->where('scan_batch_id', $f['batch'])->update(['source_id' => (string) Str::uuid()]);
        $this->getJson($this->url($f, $f['batch']), $this->headers($f))->assertOk()
            ->assertJsonPath('data.p23.batch.primaryDocument', null)->assertJsonPath('data.p23.summary.verifiedValidCodes.value', null)
            ->assertJsonPath('data.p23.events.0.recorderReference', null)->assertJsonPath('data.p23.events.0.displayCode', null);
        DB::table('scan_batch')->where('scan_batch_id', $f['batch'])->update(['source_id' => $f['document']]);
        DB::table('scan_event')->where('scan_event_id', $f['event'])->update(['resolved_object_id' => (string) Str::uuid()]);
        $this->getJson($this->url($f, $f['batch']), $this->headers($f))->assertOk()
            ->assertJsonPath('data.p23.events.0.relatedDocument', null)->assertJsonPath('data.p23.summary.verifiedValidCodes.value', null);
    }

    public function test_mirrored_event_dedup_never_stitches_a_legacy_actor_or_raw_value_into_canonical_event(): void
    {
        $this->optionalMetadata();
        $f = $this->ownedProduct();
        DB::table('scan_batches')->insert(['scan_batch_id' => $f['batch'], 'source_type' => 'ISSUE_DOCUMENT',
            'source_id' => $f['document'], 'warehouse_id' => $f['warehouse']->id, 'created_at' => $f['at']]);
        DB::table('scan_record_events')->insert(['scan_event_id' => $f['event'], 'scan_batch_id' => $f['batch'],
            'raw_code' => 'PRIVATE-MIRROR-SECRET', 'result_status' => 'REJECTED', 'actor_id' => $f['user']->user_id, 'created_at' => $f['at']]);
        $r = $this->getJson($this->url($f, $f['batch']), $this->headers($f))->assertOk()
            ->assertJsonCount(1, 'data.p23.events')->assertJsonPath('data.p23.events.0.sourceTable', 'scan_events')
            ->assertJsonPath('data.p23.events.0.actor.userId', null)->assertJsonPath('data.p23.events.0.status', 'VALID')
            ->assertJsonPath('data.p23.summary.verifiedValidCodes.value', 1)->assertJsonPath('data.p23.summary.explicitRejectedAttempts.value', 0);
        $this->assertStringNotContainsString('PRIVATE-MIRROR-SECRET', $r->getContent());
    }

    public function test_one_physical_identity_under_different_payloads_is_not_two_valid_codes(): void
    {
        $f = $this->ownedProduct();
        DB::table('scan_event')->insert(['scan_event_id' => (string) Str::uuid(), 'scan_batch_id' => $f['batch'],
            'raw_code' => 'HN1|SKU='.$f['sku']->sku_code.'|ITEM='.$f['code'].'|SER='.$f['code'],
            'physical_code_id' => $f['physical'], 'resolved_object_type' => 'ITEM', 'resolved_object_id' => $f['item'],
            'result_status' => 'ACCEPTED', 'created_at' => $f['at']->copy()->addSecond()]);
        $this->getJson($this->url($f, $f['batch']), $this->headers($f))->assertOk()
            ->assertJsonPath('data.p23.counts.total', 2)->assertJsonPath('data.p23.summary.verifiedValidCodes.value', 1);
    }

    public function test_created_occurred_scanned_and_formal_session_times_are_not_substituted(): void
    {
        $this->optionalMetadata();
        Schema::table('scan_record_events', function ($t): void {
            $t->timestampTz('scanned_at', 6)->nullable();
            $t->timestampTz('occurred_at', 6)->nullable();
        });
        $f = $this->reader(['inventory.trace']);
        $id = $this->batch($f, ['ACCEPTED']);
        DB::table('scan_record_events')->where('scan_batch_id', $id)->update([
            'created_at' => '2026-11-09 08:00:00', 'scanned_at' => '2026-11-09 07:59:58.123456+07:00', 'occurred_at' => '2026-11-09 00:59:59.654321+00:00']);
        $this->getJson($this->url($f, $id), $this->headers($f))->assertOk()
            ->assertJsonPath('data.p23.events.0.createdAt', '2026-11-09T01:00:00.000000Z')
            ->assertJsonPath('data.p23.events.0.occurredAt', '2026-11-09T00:59:59.654321Z')
            ->assertJsonPath('data.p23.events.0.scannedAt', '2026-11-09T00:59:58.123456Z')
            ->assertJsonPath('data.p23.batch.startedAt', null)->assertJsonPath('data.p23.batch.endedAt', null);
    }

    public function test_revoked_code_permission_binds_cursor_and_never_changes_scanner_identity(): void
    {
        $f = $this->ownedProduct();
        $this->batch($f);
        $cursor = $this->getJson($this->url($f, null, ['per_page' => 1]), $this->headers($f))->assertOk()->json('meta.nextCursor');
        $permission = Permission::where('permission_key', 'inventory.trace')->value('permission_id');
        DB::table('role_permission')->where('role_id', $f['role']->role_id)->where('permission_id', $permission)->delete();
        User::whereKey($f['user']->user_id)->increment('version');
        $this->getJson($this->url($f, null, ['per_page' => 1, 'cursor' => $cursor]), $this->headers($f))->assertStatus(422);
        $this->getJson($this->url($f, $f['batch']), $this->headers($f))->assertOk()
            ->assertJsonPath('data.p23.events.0.displayCode', null)->assertJsonPath('data.p23.events.0.actor.userId', null)
            ->assertJsonPath('data.p23.events.0.fieldSources.displayCode.status', 'REDACTED_PERMISSION');
    }

    public function test_enrichment_is_bounded_per_page_not_a_query_per_batch(): void
    {
        $f = $this->reader(['inventory.trace', 'iam.user.view', 'outbound.view', 'documents.read']);
        for ($i = 0; $i < 5; $i++) {
            $this->ownedProduct($f);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->getJson($this->url($f, null, ['per_page' => 1]), $this->headers($f))->assertOk();
        $small = count(DB::getQueryLog());
        DB::flushQueryLog();
        $this->getJson($this->url($f, null, ['per_page' => 20]), $this->headers($f))->assertOk()->assertJsonCount(5, 'data');
        $this->assertLessThanOrEqual($small + 2, count(DB::getQueryLog()));
        DB::disableQueryLog();
    }

    private function ownedProduct(?array $f = null): array
    {
        $f ??= $this->reader(['inventory.trace', 'iam.user.view', 'outbound.view', 'documents.read']);
        $sku = $this->productSkuFixture('TC23-PROD-'.Str::upper(Str::random(6)));
        $item = $this->seedItemInStock($sku->sku_id);
        $code = 'QR-TC23-'.Str::upper(Str::random(8));
        $this->seedScanCode($item, $code);
        $physical = DB::table('physical_codes')->where('code_value', $code)->value('physical_code_id');
        $document = (string) Str::uuid();
        $line = (string) Str::uuid();
        $batch = (string) Str::uuid();
        $event = (string) Str::uuid();
        $at = now()->subDay()->setTime(9, 5, 32);
        DB::table('stock_documents')->insert(['id' => $document, 'doc_type' => 'issue', 'doc_no' => 'PX-TC23-'.Str::upper(Str::random(10)),
            'doc_date' => $at->toDateString(), 'status' => 'SCANNING', 'src_warehouse_id' => $f['warehouse']->id,
            'recipient_name' => 'Isolated TC23', 'recipient_address' => 'Isolated TC23', 'created_by' => $f['user']->user_id,
            'version' => 1, 'created_at' => $at, 'updated_at' => $at]);
        DB::table('stock_document_lines')->insert(['id' => $line, 'stock_document_id' => $document, 'line_no' => 1,
            'product_id' => $sku->sku_id, 'qty_planned' => 1, 'qty_actual' => 1, 'scanned_qty' => 1, 'version' => 1, 'created_at' => $at, 'updated_at' => $at]);
        DB::table('scan_batch')->insert(['scan_batch_id' => $batch, 'source_type' => 'ISSUE_DOCUMENT', 'source_id' => $document,
            'warehouse_id' => $f['warehouse']->id, 'created_by' => $f['user']->user_id, 'created_at' => $at]);
        DB::table('scan_event')->insert(['scan_event_id' => $event, 'scan_batch_id' => $batch, 'raw_code' => $code,
            'physical_code_id' => $physical, 'resolved_object_type' => 'ITEM', 'resolved_object_id' => $item, 'result_status' => 'VALID', 'created_at' => $at]);
        DB::table('outbound_item_matches')->insert(['id' => (string) Str::uuid(), 'outbound_line_id' => $line, 'item_id' => $item,
            'quantity' => 1, 'status' => 'ACTIVE', 'scan_event_id' => $event, 'matched_by' => $f['user']->user_id,
            'matched_at' => $at, 'created_at' => $at, 'updated_at' => $at, 'version' => 1]);

        return $f + compact('sku', 'item', 'code', 'physical', 'document', 'batch', 'event', 'line', 'at');
    }

    private function componentFixture(): array
    {
        $auth = $this->superAdminHeaders();
        $warehouse = $this->warehouseFixture();
        $user = User::findOrFail($auth['__user_id']);
        $secret = bin2hex(random_bytes(20));
        $user->forceFill(['email' => 'tc41-component-'.Str::uuid().'@example.test', 'password_hash' => Hash::make($secret), 'must_change_password' => false])->save();
        $this->headers(['token' => '']);
        $token = $this->browserLogin($user->email, $secret)->assertOk()->json('data.access_token');
        $token = $this->postJson('/api/v1/auth/switch-context', ['context_type' => 'WAREHOUSE', 'context_id' => $warehouse->id],
            ['Authorization' => 'Bearer '.$token])->assertOk()->json('data.access_token');
        $sku = $this->componentSkuFixture('TC41-COMP-'.Str::upper(Str::random(6)), serialTracked: false);
        $f = compact('user', 'warehouse', 'token');
        $f['sku_id'] = $sku->sku_id;
        $f['raw_code'] = 'BOX-TC41-'.Str::upper(Str::random(8));
        $headers = $this->headers($f, false);
        $inbound = $this->createInboundHeader($headers, $warehouse->id, ['source_name' => 'Isolated TC41 component evidence']);
        $received = $this->receiveComponentQuantity($headers, $inbound['document_id'], $sku->sku_id, 7, $inbound['version'], $f['raw_code']);
        $this->postInboundReceipt($headers, $inbound['document_id'], $received['version'], (string) Str::uuid())->assertOk();
        $case = $this->postJson('/api/v1/warranty-cases', ['customer_name' => 'Isolated TC41 customer', 'customer_phone' => '0900000041',
            'description' => 'Isolated TC41 case', 'missing_code_reason' => 'TEST without identifier', 'manual_product_description' => 'TEST product'],
            $this->headers($f, false) + ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
        $f['case_id'] = $this->moveCaseToChecking($this->headers($f, false), (string) $case->json('data.id'));
        $f['inbound_document'] = $inbound['document_id'];

        return $f;
    }

    private function componentDocument(array $f, bool $post, int $quantity): string
    {
        if (! $post) {
            $r = $this->postJson('/api/v1/mini-app/warranty-component-issues', ['warehouse_id' => $f['warehouse']->id,
                'warranty_case_id' => $f['case_id'], 'lines' => [['sku_id' => $f['sku_id'], 'required_qty' => $quantity]]], $this->headers($f, false))->assertCreated();
            $id = $r->json('data.document.id');
            $line = DB::table('component_issue_lines')->where('component_issue_document_id', $id)->first();
            $this->postJson('/api/v1/mini-app/warranty-component-issues/'.$id.'/scans', ['line_id' => $line->id, 'code_value' => $f['raw_code'], 'quantity' => $quantity],
                $this->headers($f, false) + ['If-Match' => '"1"'])->assertOk();

            return $id;
        }
        $draft = (string) Str::uuid();
        $scan = (string) Str::uuid();
        $rows = [['raw_code' => $f['raw_code'], 'quantity' => $quantity, 'scan_source' => 'CAMERA']];
        $this->putJson('/api/v1/mini-app/drafts/'.$draft, ['warehouse_id' => $f['warehouse']->id, 'operation' => 'COMPONENT_ISSUE',
            'scan_session_id' => $scan, 'codes' => $rows, 'form' => ['p19' => ['contract' => 'p19-component-issue-linked-v1', 'warranty_case_id' => $f['case_id']]]],
            $this->headers($f, false) + ['Idempotency-Key' => (string) Str::uuid(), 'If-Match' => '"0"'])->assertCreated();

        return $this->postJson('/api/v1/mini-app/warranty-component-issues/record', ['warehouse_id' => $f['warehouse']->id, 'warranty_case_id' => $f['case_id'],
            'post_immediately' => true, 'items' => $rows], $this->headers($f, false) + ['X-Component-Issue-Contract' => 'p19-component-issue-linked-v1',
                'Idempotency-Key' => (string) Str::uuid(), 'X-Draft-ID' => $draft, 'X-Draft-Scan-Session-ID' => $scan, 'X-Draft-Version' => '1'])
            ->assertCreated()->json('data.component_issue_document_id');
    }

    private function fingerprint(): array
    {
        $result = [];
        foreach (['scan_batch', 'scan_events', 'scan_batches', 'scan_record_events', 'stock_movements', 'inventory_balances', 'component_issue_documents', 'component_issue_items'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($r) => json_encode((array) $r))->all();
            sort($rows);
            $result[$table] = hash('sha256', json_encode($rows));
        }

        return $result;
    }

    private function reader(array $extra = [], bool $inventory = true): array
    {
        $warehouse = $this->warehouseFixture();
        $suffix = Str::lower(Str::random(10));
        $secret = bin2hex(random_bytes(20));
        $user = User::create(['username' => 'tc41_'.$suffix, 'email' => 'tc41_'.$suffix.'@example.test',
            'display_name' => 'Current name must not fill history', 'password_hash' => Hash::make($secret), 'status' => 'ACTIVE', 'version' => 1]);
        $role = Role::create(['role_code' => 'TC41_'.$suffix, 'role_name' => 'Isolated TC41', 'scope_type' => 'WAREHOUSE', 'status' => 'ACTIVE']);
        $user->roles()->attach($role->role_id, ['user_role_id' => (string) Str::uuid(), 'scope_ref' => $warehouse->id]);
        foreach (array_unique(['history.read', ...($inventory ? ['inventory.view'] : []), ...$extra]) as $key) {
            $p = Permission::firstOrCreate(['permission_key' => $key], ['permission_name' => $key, 'scope_type' => 'FUNCTION', 'status' => 'ACTIVE']);
            $role->permissions()->attach($p->permission_id, ['role_permission_id' => (string) Str::uuid()]);
        }
        $this->headers(['token' => '']);
        $token = $this->browserLogin($user->email, $secret)->assertOk()->json('data.access_token');
        $token = $this->postJson('/api/v1/auth/switch-context', ['context_type' => 'WAREHOUSE', 'context_id' => $warehouse->id],
            ['Authorization' => 'Bearer '.$token])->assertOk()->json('data.access_token');

        return compact('user', 'token', 'warehouse', 'role');
    }

    private function batch(array $f, array $statuses = ['RESOLVED']): string
    {
        $id = (string) Str::uuid();
        DB::table('scan_batches')->insert(['scan_batch_id' => $id, 'source_type' => 'MANUAL', 'warehouse_id' => $f['warehouse']->id,
            'created_by' => $f['user']->user_id, 'created_at' => '2026-11-09 08:00:00']);
        foreach ($statuses as $i => $status) {
            DB::table('scan_record_events')->insert(['scan_event_id' => (string) Str::uuid(), 'scan_batch_id' => $id,
                'raw_code' => 'TC41-CODE-001', 'result_status' => $status, 'created_at' => sprintf('2026-11-09 08:00:%02d', $i)]);
        }

        return $id;
    }

    private function optionalMetadata(): void
    {
        Schema::table('scan_batches', function ($t): void {
            $t->string('batch_no')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->string('status')->nullable();
        });
        Schema::table('scan_record_events', function ($t): void {
            $t->uuid('actor_id')->nullable();
            $t->string('actor_display_name')->nullable();
            $t->string('code_type')->nullable();
            $t->integer('quantity')->nullable();
        });
    }

    private function url(array $f, ?string $id = null, array $q = []): string
    {
        return '/api/v1/mini-app/'.($id === null ? 'scan-sessions' : 'history/scan-sessions/'.$id).'?'.http_build_query(['warehouse_id' => $f['warehouse']->id, ...$q]);
    }

    private function headers(array $f, bool $v4 = true): array
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();

        return ['Authorization' => 'Bearer '.$f['token']] + ($v4 ? [self::HEADER => self::CONTRACT] : []);
    }

    private function writeExample(string $name, array $response): void
    {
        $dir = getenv('TC41_EVIDENCE_DIR');
        if (is_string($dir) && $dir !== '' && app()->environment('testing')) {
            file_put_contents($dir.'/'.$name, json_encode(['evidence_kind' => 'ISOLATED_PERSISTED_TEST_FIXTURE_NOT_DEV_HTTP', 'response' => $response], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
    }
}
