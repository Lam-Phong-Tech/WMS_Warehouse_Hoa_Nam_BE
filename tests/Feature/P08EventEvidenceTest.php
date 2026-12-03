<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Auth\Models\Permission;
use Modules\Auth\Models\Role;
use Modules\Auth\Models\User;
use Modules\Warehouse\Models\Warehouse;
use Modules\Warehouse\Support\P08EventEvidence;
use ReflectionProperty;
use Tests\Feature\Concerns\InteractsWithBrowserSession;
use Tests\Feature\Concerns\PreparesOutboundFixtures;
use Tests\TestCase;

class P08EventEvidenceTest extends TestCase
{
    use InteractsWithBrowserSession;
    use PreparesOutboundFixtures;
    use RefreshDatabase;

    public function test_opt_in_uses_event_actor_and_separates_event_note_from_current_owner_note(): void
    {
        [$viewer, $token, $warehouse] = $this->actor();
        $eventActor = $this->user('Persisted event actor current name');
        [$doc, $event] = $this->document($viewer, $warehouse->id, $eventActor->user_id);
        $batch = $this->batch($doc, $warehouse->id);
        $before = $this->snapshot();
        $detail = $this->getJson($this->url('records/DOCUMENT:'.$doc, $warehouse->id, ['activityId' => 'DOCUMENT:'.$event]), $this->headers($token))
            ->assertOk()->assertJsonPath('meta.contract', 'mini-app-p08-v1')
            ->assertJsonPath('meta.event_evidence_contract', P08EventEvidence::CONTRACT)
            ->assertJsonPath('data.selectedActivity.actorId', $eventActor->user_id)
            ->assertJsonPath('data.selectedActivity.actorName', $eventActor->display_name)
            ->assertJsonPath('data.selectedActivity.fieldSources.actorName.status', 'CURRENT_DIRECTORY_LABEL_NOT_HISTORICAL_SNAPSHOT')
            ->assertJsonPath('data.selectedActivity.note', null)
            ->assertJsonPath('data.selectedActivity.fieldSources.note.status', 'NOT_RECORDED_IN_EVENT')
            ->assertJsonPath('data.selectedActivity.ownerNote', 'Current owner note')
            ->assertJsonPath('data.selectedActivity.fieldSources.ownerNote.version', 1)
            ->assertJsonPath('data.selectedActivity.scanSessionId', $batch)
            ->assertJsonPath('data.selectedActivity.scanSessionReadTarget.query.warehouse_id', $warehouse->id)
            ->assertJsonPath('data.selectedActivity.action', 'scan_start');
        $this->assertSame($detail->json('data.selectedActivity'), $detail->json('data.events.0'));
        $this->getJson($this->url('records', $warehouse->id), $this->headers($token))
            ->assertOk()->assertJsonPath('data.0.actorId', $eventActor->user_id)->assertJsonPath('meta.total', 1);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_legacy_response_is_unchanged_and_cursor_cannot_cross_projection_contract(): void
    {
        [$viewer, $token, $warehouse] = $this->actor();
        $this->document($viewer, $warehouse->id, $viewer->user_id);
        $this->document($viewer, $warehouse->id, $viewer->user_id);
        $plain = $this->getJson($this->url('records', $warehouse->id, ['limit' => 1]), $this->headers($token, false))
            ->assertOk()->assertJsonMissingPath('data.0.actorName')->assertJsonMissingPath('meta.event_evidence_contract');
        $this->getJson($this->url('records', $warehouse->id, ['limit' => 1, 'cursor' => $plain->json('meta.nextCursor')]), $this->headers($token))
            ->assertUnprocessable()->assertJsonPath('error.code', 'HISTORY_CURSOR_SCOPE_MISMATCH');
        $this->getJson($this->url('records', $warehouse->id), $this->headers($token, false) + ['X-History-Evidence-Contract' => 'unknown'])
            ->assertUnprocessable()->assertJsonPath('error.code', 'HISTORY_EVIDENCE_CONTRACT_UNSUPPORTED');
    }

    public function test_missing_actor_is_not_replaced_by_viewer_or_document_creator_and_note_does_not_fallback(): void
    {
        [$viewer, $token, $warehouse] = $this->actor();
        [$doc] = $this->document($viewer, $warehouse->id, $viewer->user_id);
        $model = new P08EventEvidence;
        (new ReflectionProperty($model, 'columns'))->setValue($model, ['document_status_history' => ['id', 'stock_document_id', 'note']]);
        $this->app->instance(P08EventEvidence::class, $model);
        $this->getJson($this->url('records/DOCUMENT:'.$doc, $warehouse->id), $this->headers($token))
            ->assertOk()->assertJsonPath('data.events.0.actorId', null)->assertJsonPath('data.events.0.actorName', null)
            ->assertJsonPath('data.events.0.note', null)->assertJsonPath('data.events.0.ownerNote', 'Current owner note')
            ->assertJsonPath('data.events.0.scanSessionId', null)
            ->assertJsonPath('data.events.0.fieldSources.actorId.status', 'NOT_RECORDED_IN_SOURCE_SCHEMA')
            ->assertJsonPath('data.events.0.fieldSources.scanSessionId.status', 'NO_VERIFIED_BATCH_RELATION');
    }

    public function test_wrong_parent_warehouse_and_source_type_are_not_batch_links_and_ambiguity_is_explicit(): void
    {
        [$viewer, $token, $warehouse] = $this->actor();
        [$doc] = $this->document($viewer, $warehouse->id, $viewer->user_id);
        $foreign = Warehouse::create(['code' => 'EVIDENCE-FOREIGN', 'name' => 'Foreign', 'status' => 'INACTIVE']);
        $this->batch($doc, $foreign->id);
        $this->batch((string) Str::uuid(), $warehouse->id);
        $this->batch($doc, $warehouse->id, 'RECEIPT_DOCUMENT');
        $url = $this->url('records/DOCUMENT:'.$doc, $warehouse->id);
        $this->getJson($url, $this->headers($token))->assertOk()->assertJsonPath('data.events.0.scanSessionId', null);
        $good = $this->batch($doc, $warehouse->id);
        $this->getJson($url, $this->headers($token))->assertOk()->assertJsonPath('data.events.0.scanSessionId', $good);
        $this->batch($doc, $warehouse->id);
        $this->getJson($url, $this->headers($token))->assertOk()->assertJsonPath('data.events.0.scanSessionId', null)
            ->assertJsonPath('data.events.0.fieldSources.scanSessionId.status', 'MULTIPLE_CANONICAL_BATCHES');
    }

    public function test_permissions_redact_names_notes_and_batch_and_revocation_invalidates_cursor(): void
    {
        [$viewer, $token, $warehouse] = $this->actor(['history.read', 'outbound.view']);
        [$doc] = $this->document($viewer, $warehouse->id, $viewer->user_id, 'Event note');
        $this->batch($doc, $warehouse->id);
        $this->getJson($this->url('records/DOCUMENT:'.$doc, $warehouse->id), $this->headers($token))
            ->assertOk()->assertJsonPath('data.events.0.actorName', null)->assertJsonPath('data.events.0.note', null)
            ->assertJsonPath('data.events.0.ownerNote', null)->assertJsonPath('data.events.0.scanSessionId', null)
            ->assertJsonPath('data.events.0.fieldSources.actorName.status', 'REDACTED_DIRECTORY_PERMISSION')
            ->assertJsonPath('data.events.0.fieldSources.ownerNote.status', 'REDACTED_OWNER_PERMISSION');
        DB::table('role_permission')->whereIn('permission_id', Permission::where('permission_key', 'outbound.view')->pluck('permission_id'))->delete();
        // Committed IAM revocations bump this version; reproduce it inside the rollback-only fixture.
        User::whereKey($viewer->user_id)->increment('version');
        $this->getJson($this->url('records/DOCUMENT:'.$doc, $warehouse->id), $this->headers($token))->assertForbidden();
    }

    public function test_directory_revocation_and_parent_deletion_never_use_cached_names(): void
    {
        [$viewer, $token, $warehouse] = $this->actor();
        [$doc] = $this->document($viewer, $warehouse->id, $viewer->user_id, 'Event note');
        $this->document($viewer, $warehouse->id, $viewer->user_id);
        $cursor = $this->getJson($this->url('records', $warehouse->id, ['limit' => 1]), $this->headers($token))
            ->assertOk()->json('meta.nextCursor');
        $this->assertIsString($cursor);
        $this->getJson($this->url('records/DOCUMENT:'.$doc, $warehouse->id), $this->headers($token))
            ->assertOk()->assertJsonPath('data.events.0.note', 'Event note');
        DB::table('role_permission')->whereIn('permission_id', Permission::where('permission_key', 'iam.user.view')->pluck('permission_id'))->delete();
        User::whereKey($viewer->user_id)->increment('version');
        $this->getJson($this->url('records', $warehouse->id, ['limit' => 1, 'cursor' => $cursor]), $this->headers($token))
            ->assertUnprocessable()->assertJsonPath('error.code', 'HISTORY_CURSOR_SCOPE_MISMATCH');
        $this->getJson($this->url('records/DOCUMENT:'.$doc, $warehouse->id), $this->headers($token))
            ->assertOk()->assertJsonPath('data.events.0.actorName', null);
        DB::table('stock_documents')->where('id', $doc)->update(['deleted_at' => now()]);
        $this->getJson($this->url('records/DOCUMENT:'.$doc, $warehouse->id), $this->headers($token))
            ->assertOk()->assertJsonPath('data.events.0.ownerNote', null)->assertJsonPath('data.events.0.actorId', null);
    }

    public function test_projection_does_not_change_paging_totals_or_grow_queries_per_event(): void
    {
        [$viewer, $token, $warehouse] = $this->actor();
        for ($i = 0; $i < 5; $i++) {
            [$doc] = $this->document($viewer, $warehouse->id, $viewer->user_id);
            $this->batch($doc, $warehouse->id);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $first = $this->getJson($this->url('records', $warehouse->id, ['limit' => 1]), $this->headers($token))
            ->assertOk()->assertJsonPath('meta.total', 5);
        $small = count(DB::getQueryLog());
        DB::flushQueryLog();
        $all = $this->getJson($this->url('records', $warehouse->id, ['limit' => 20]), $this->headers($token))
            ->assertOk()->assertJsonPath('meta.total', 5)->assertJsonCount(5, 'data');
        $this->assertLessThanOrEqual($small + 2, count(DB::getQueryLog()), 'No per-event SQL enrichment.');
        $ids = [$first->json('data.0.activityId')];
        $cursor = $first->json('meta.nextCursor');
        while ($cursor !== null) {
            $next = $this->getJson($this->url('records', $warehouse->id, ['limit' => 1, 'cursor' => $cursor]), $this->headers($token))
                ->assertOk()->assertJsonPath('meta.total', 5);
            $ids[] = $next->json('data.0.activityId');
            $cursor = $next->json('meta.nextCursor');
        }
        $this->assertCount(5, array_unique($ids));
        $this->assertEqualsCanonicalizing($ids, array_column($all->json('data'), 'activityId'));
        DB::disableQueryLog();
    }

    public function test_source_specific_enrichment_never_borrows_a_document_actor_or_leaks_raw_scan_data(): void
    {
        [$viewer, , $warehouse] = $this->actor();
        [$doc, $event] = $this->document($viewer, $warehouse->id, $viewer->user_id);
        $rows = [(object) ['source' => 'DOCUMENT', 'event_id' => $event, 'owner_id' => (string) Str::uuid(), 'activity_id' => 'DOCUMENT:'.$event],
            (object) ['source' => 'SCAN', 'source_table' => 'scan_events', 'event_id' => (string) Str::uuid(),
                'owner_id' => $doc, 'activity_id' => 'SCAN:isolated', 'raw_code' => 'PRIVATE-RAW-TOKEN', 'metadata' => '{"secret":"PRIVATE-AUDIT-JSON"}']];
        $result = app(P08EventEvidence::class)->read($rows, $this->scope($warehouse->id), now()->toISOString());
        $this->assertNull($result['DOCUMENT:'.$event]['actorId']);
        $this->assertNull($result['SCAN:isolated']['actorName']);
        $this->assertSame('PERSISTED_EVENT_BATCH', $result['SCAN:isolated']['fieldSources']['scanSessionId']['status']);
        $json = json_encode($result, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('PRIVATE-RAW-TOKEN', $json);
        $this->assertStringNotContainsString('PRIVATE-AUDIT-JSON', $json);
        $this->assertStringNotContainsString('Viewer, not event actor', $json);
    }

    public function test_optional_source_missing_columns_is_explicit_not_filled_from_current_owner(): void
    {
        [$viewer, , $warehouse] = $this->actor();
        [$doc, $event] = $this->document($viewer, $warehouse->id, $viewer->user_id);
        $model = new P08EventEvidence;
        (new ReflectionProperty($model, 'columns'))->setValue($model, ['stock_documents' => ['id']]);
        $result = $model->read([(object) ['source' => 'DOCUMENT', 'event_id' => $event, 'owner_id' => $doc, 'activity_id' => 'DOCUMENT:'.$event]],
            $this->scope($warehouse->id), now()->toISOString());
        $this->assertNull($result['DOCUMENT:'.$event]['actorId']);
        $this->assertNull($result['DOCUMENT:'.$event]['ownerNote']);
        $this->assertSame('SOURCE_UNAVAILABLE_OR_PARENT_NOT_READABLE', $result['DOCUMENT:'.$event]['fieldSources']['actorId']['status']);
    }

    public function test_scan_actor_comes_only_from_the_selected_scan_event_without_raw_payloads(): void
    {
        [$viewer, $token, $warehouse] = $this->actor();
        $actor = $this->user('Actual scan event actor');
        $batch = $this->batch((string) Str::uuid(), $warehouse->id);
        $event = (string) Str::uuid();
        $row = ['scan_batch_id' => $batch, 'result_status' => 'VALID', 'raw_code' => 'PRIVATE-SCAN-SECRET',
            'message' => 'PRIVATE-SCAN-SECRET', 'created_at' => now()->subDay()];
        $canonicalActor = DB::getDriverName() === 'pgsql';
        if ($canonicalActor) {
            DB::table('scan_events')->insert($row + ['id' => $event, 'actor_id' => $actor->user_id,
                'metadata' => json_encode(['secret' => 'PRIVATE-AUDIT-SECRET'])]);
        } else {
            // SQLite's actual scan_events view has no actor_id; exercise honest legacy nulls.
            DB::table('scan_event')->insert($row + ['scan_event_id' => $event]);
        }
        $response = $this->getJson($this->url('records', $warehouse->id, ['source' => 'SCAN']), $this->headers($token))
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.actorId', $canonicalActor ? $actor->user_id : null)
            ->assertJsonPath('data.0.actorName', $canonicalActor ? $actor->display_name : null)->assertJsonPath('data.0.scanSessionId', $batch)
            ->assertJsonPath('data.0.fieldSources.actorId.source', $canonicalActor ? 'scan_events.actor_id' : null)
            ->assertJsonPath('data.0.note', null)->assertJsonPath('data.0.ownerNote', null);
        $this->assertStringNotContainsString('PRIVATE-SCAN-SECRET', $response->getContent());
        $this->assertStringNotContainsString('PRIVATE-AUDIT-SECRET', $response->getContent());
        if ($canonicalActor) {
            DB::table('scan_events')->where('id', $event)->update(['actor_id' => null]);
        }
        DB::table('scan_batch')->where('scan_batch_id', $batch)->update(['created_by' => $viewer->user_id]);
        $this->getJson($this->url('records', $warehouse->id, ['source' => 'SCAN']), $this->headers($token))
            ->assertOk()->assertJsonPath('data.0.actorId', null)->assertJsonPath('data.0.actorName', null);
    }

    public function test_enrichment_rechecks_parent_and_batch_tenant_discriminators(): void
    {
        [$viewer, , $warehouse] = $this->actor();
        [$doc, $event] = $this->document($viewer, $warehouse->id, $viewer->user_id);
        $this->batch($doc, $warehouse->id);
        Schema::table('stock_documents', fn ($table) => $table->string('tenant_id')->nullable());
        Schema::table('scan_batch', fn ($table) => $table->string('tenant_id')->nullable());
        DB::table('stock_documents')->where('id', $doc)->update(['tenant_id' => 'tenant-foreign']);
        DB::table('scan_batch')->where('source_id', $doc)->update(['tenant_id' => 'tenant-foreign']);
        $scope = $this->scope($warehouse->id);
        $scope['dimensions'] = ['tenant_id' => 'tenant-local'];
        $rows = [(object) ['source' => 'DOCUMENT', 'event_id' => $event, 'owner_id' => $doc, 'activity_id' => 'DOCUMENT:'.$event]];
        $model = new P08EventEvidence;
        $result = $model->read($rows, $scope, now()->toISOString());
        $this->assertNull($result['DOCUMENT:'.$event]['actorId']);
        DB::table('stock_documents')->where('id', $doc)->update(['tenant_id' => 'tenant-local']);
        $result = $model->read($rows, $scope, now()->toISOString());
        $this->assertSame($viewer->user_id, $result['DOCUMENT:'.$event]['actorId']);
        $this->assertNull($result['DOCUMENT:'.$event]['scanSessionId']);
    }

    public function test_partial_batch_source_cannot_claim_a_unique_session(): void
    {
        [$viewer, , $warehouse] = $this->actor();
        [$doc, $event] = $this->document($viewer, $warehouse->id, $viewer->user_id);
        $this->batch($doc, $warehouse->id);
        $model = new P08EventEvidence;
        (new ReflectionProperty($model, 'columns'))->setValue($model, ['scan_batches' => ['scan_batch_id', 'warehouse_id']]);
        $result = $model->read([(object) ['source' => 'DOCUMENT', 'event_id' => $event, 'owner_id' => $doc, 'activity_id' => 'DOCUMENT:'.$event]],
            $this->scope($warehouse->id), now()->toISOString());
        $this->assertNull($result['DOCUMENT:'.$event]['scanSessionId']);
        $this->assertSame('BATCH_SOURCE_UNAVAILABLE', $result['DOCUMENT:'.$event]['fieldSources']['scanSessionId']['status']);
    }

    private function scope(string $warehouse): array
    {
        return ['warehouse_id' => $warehouse, 'dimensions' => [], 'rights' => ['SCAN' => true],
            'documentRights' => ['issue' => true, 'receipt' => false], 'documentsRead' => true, 'actorDirectoryRead' => true];
    }

    private function user(string $name): User
    {
        return User::create(['username' => 'evidence_'.Str::lower(Str::random(10)), 'display_name' => $name,
            'email' => Str::lower(Str::random(12)).'@example.test', 'password_hash' => Hash::make('Isolated-test-only'),
            'status' => 'ACTIVE', 'version' => 1, 'must_change_password' => false]);
    }

    private function actor(array $rights = ['history.read', 'outbound.view', 'inventory.view', 'documents.read', 'iam.user.view']): array
    {
        Http::preventStrayRequests();
        config()->set('notification_delivery.enabled', false);
        $warehouse = $this->warehouseFixture();
        $user = $this->user('Viewer, not event actor');
        $role = Role::create(['role_code' => 'EVIDENCE_'.Str::upper(Str::random(10)), 'role_name' => 'Isolated reader', 'scope_type' => 'WAREHOUSE', 'status' => 'ACTIVE']);
        $user->roles()->attach($role->role_id, ['user_role_id' => (string) Str::uuid(), 'scope_ref' => $warehouse->id]);
        foreach ($rights as $key) {
            $permission = Permission::firstOrCreate(['permission_key' => $key], ['permission_name' => $key, 'scope_type' => 'FUNCTION', 'status' => 'ACTIVE']);
            DB::table('role_permission')->insert(['role_permission_id' => (string) Str::uuid(), 'role_id' => $role->role_id,
                'permission_id' => $permission->permission_id, 'created_at' => now(), 'updated_at' => now()]);
        }
        $login = $this->browserLogin($user->email, 'Isolated-test-only')->assertOk()->json('data.access_token');
        $token = $this->postJson('/api/v1/auth/switch-context', ['context_type' => 'WAREHOUSE', 'context_id' => $warehouse->id], $this->headers($login))
            ->assertOk()->json('data.access_token');

        return [$user, $token, $warehouse];
    }

    private function document(User $creator, string $warehouse, ?string $actor, ?string $note = null): array
    {
        $doc = (string) Str::uuid();
        $event = (string) Str::uuid();
        $at = now()->subDay()->setTime(9, 5, 32);
        DB::table('stock_documents')->insert(['id' => $doc, 'doc_type' => 'issue', 'doc_no' => 'PX-EVIDENCE-'.Str::upper(Str::random(10)),
            'doc_date' => $at->toDateString(), 'status' => 'SCANNING', 'src_warehouse_id' => $warehouse,
            'recipient_name' => 'Isolated test recipient', 'recipient_address' => 'Isolated test address',
            'created_by' => $creator->user_id, 'note' => 'Current owner note', 'version' => 1, 'created_at' => $at, 'updated_at' => $at]);
        DB::table('document_status_history')->insert(['id' => $event, 'stock_document_id' => $doc, 'from_status' => 'DRAFT',
            'to_status' => 'SCANNING', 'action' => 'scan_start', 'changed_by' => $actor, 'note' => $note, 'created_at' => $at]);

        return [$doc, $event];
    }

    private function batch(string $doc, string $warehouse, string $type = 'ISSUE_DOCUMENT'): string
    {
        $id = (string) Str::uuid();
        DB::table('scan_batch')->insert(['scan_batch_id' => $id, 'source_type' => $type, 'source_id' => $doc,
            'warehouse_id' => $warehouse, 'created_at' => now()->subDay()]);

        return $id;
    }

    private function url(string $path, string $warehouse, array $filters = []): string
    {
        return '/api/v1/mini-app/history/'.$path.'?'.http_build_query(['warehouse_id' => $warehouse, 'source' => 'DOCUMENT', ...$filters]);
    }

    private function headers(string $token, bool $optIn = true): array
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();

        return ['Authorization' => 'Bearer '.$token] + ($optIn ? ['X-History-Evidence-Contract' => P08EventEvidence::CONTRACT] : []);
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (['stock_documents', 'document_status_history', 'scan_batch', 'stock_movements', 'inventory_balances'] as $table) {
            $result[$table] = DB::table($table)->get()->map(fn (object $r): array => (array) $r)->all();
        }

        return $result;
    }
}
