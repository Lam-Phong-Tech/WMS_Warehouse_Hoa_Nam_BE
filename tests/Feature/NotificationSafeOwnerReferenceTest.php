<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Auth\Models\Permission;
use Modules\Auth\Models\Role;
use Modules\Notification\Delivery\FcmAccessTokenSource;
use Modules\Notification\Delivery\FcmHttpSender;
use Modules\Notification\Delivery\NotificationPushContent as Content;
use Modules\Notification\Delivery\SafePushReference as Reference;
use Modules\Notification\Models\Notification;
use Modules\Notification\Models\NotificationRecipient;
use Modules\Notification\Services\NotificationService;
use Modules\Notification\Support\EventSourceSnapshot;
use Modules\Notification\Support\P13NotificationPresentation;
use Modules\Warehouse\Models\Warehouse;
use Modules\Warehouse\Support\WarrantyCasePii;
use Modules\Warehouse\Support\WarrantyWarehouseScope;
use Tests\Feature\Concerns\PreparesOutboundFixtures;
use Tests\Feature\Concerns\PushDeliveryTestCase;

class NotificationSafeOwnerReferenceTest extends PushDeliveryTestCase
{
    use PreparesOutboundFixtures, RefreshDatabase;

    public function test_new_producer_stamps_real_typed_owner_not_message_or_payload_number_and_wire_is_safe(): void
    {
        [$user,$warehouse,$doc] = $this->fixture();
        $n = $this->notice($user, $warehouse, $doc);
        $r = NotificationRecipient::where('notification_id', $n->id)->firstOrFail();
        $ref = Reference::read($n);
        $this->assertSame('PX-20261127183348', $ref['code']);
        $this->assertSame($doc, $ref['subject_id']);
        $pair = Content::forNotification($n, $r->id);
        $this->assertSame('PX-20261127183348', $pair['title']);
        $this->assertStringStartsWith('PX-', $pair['title']);
        $this->assertSame('Phiếu xuất mới đã được tạo. Chạm để xem chi tiết.', $pair['body']);
        $this->assertStringNotContainsString('Mở ứng dụng để xem mã', $pair['body']);
        $this->assertStringNotContainsString('Tham chiếu thông báo', $pair['body']);
        $this->assertStringNotContainsString('SECRET-PHONE-OTP', $pair['body']);
        $this->assertStringNotContainsString('WRONG-NUMBER-FROM-PAYLOAD', $pair['body']);
        $data = $this->routing($r->id) + $pair;
        $this->assertTrue(Content::validPair($data));
        Http::preventStrayRequests();
        Http::fake(['https://fcm.googleapis.com/v1/projects/hoa-nam-scanner-devtest/messages:send' => Http::response(['name' => 'projects/hoa-nam-scanner-devtest/messages/REF-ONLY-MOCK'])]);
        $result = $this->sender()->send('ISOLATED-OPAQUE-FCM-TOKEN', $data);
        $this->assertSame('PROVIDER_ACCEPTED', $result['state']);
        Http::assertSent(fn ($request) => count($request['message']['data']) === 8
            && $request['message']['data']['body'] === $pair['body'] && ! isset($request['message']['notification']));
        $this->assertSame('SECRET-PHONE-OTP customer text', $n->body);
        $this->assertDatabaseCount('stock_movements', 0);
        $row = DB::table(Reference::TABLE)->where('notification_id', $n->id)->first();
        $presented = EventSourceSnapshot::presentation($n->id, $row);
        $this->assertArrayNotHasKey(Reference::COLUMN, $presented);
        $this->assertStringNotContainsString('signature', json_encode($presented));
        $this->example('new-owner-reference.json', ['wire_data' => $data, 'reference_source' => Reference::CONTRACT, 'provider' => 'MOCK_ONLY']);
    }

    public function test_legacy_and_payload_only_references_remain_finite_without_backfill(): void
    {
        [$user,$wh,$doc] = $this->fixture();
        $n = Notification::create(['event_key' => 'outbound.created', 'source_module' => 'warehouse', 'subject_type' => 'stock_document',
            'subject_id' => $doc, 'title' => 'PX-20261127183348 SECRET', 'body' => 'SECRET-PHONE-OTP', 'severity' => 'info',
            'payload' => ['warehouse_id' => $wh->id, 'document_id' => $doc, 'doc_no' => 'PX-20261127183348'], 'created_at' => now()]);
        $r = NotificationRecipient::create(['notification_id' => $n->id, 'user_id' => $user->user_id, 'created_at' => now()]);
        $before = DB::table(Reference::TABLE)->count();
        $this->assertNull(Reference::read($n));
        $this->assertNull(Reference::capture($n->fresh()));
        $pair = Content::forNotification($n, $r->id);
        $this->assertSame(Content::forEvent('outbound.created', 'warehouse', $r->id), $pair);
        $this->assertStringNotContainsString('PX-20261127183348', $pair['body']);
        $this->assertSame($before, DB::table(Reference::TABLE)->count());
    }

    public function test_malformed_codes_wrong_type_foreign_warehouse_and_mismatched_fk_do_not_stamp(): void
    {
        [$user,$wh,$doc] = $this->fixture();
        foreach (['PX-20260230183348', 'PX-20261127183348 SECRET', 'person@example.test', 'PN-20261127183348'] as $bad) {
            DB::table('stock_documents')->where('id', $doc)->update(['doc_no' => $bad]);
            $n = $this->notice($user, $wh, $doc);
            $this->assertNull(Reference::read($n), $bad);
        }
        DB::table('stock_documents')->where('id', $doc)->update(['doc_no' => 'PX-20261127183348']);
        $other = Warehouse::create(['code' => 'FCM-REF-OTHER', 'name' => 'Other TEST warehouse', 'status' => 'INACTIVE']);
        $n = $this->notice($user, $other, $doc);
        $this->assertNull(Reference::read($n));
        $n = $this->notice($user, $wh, $doc, ['document_id' => (string) Str::uuid()]);
        $this->assertNull(Reference::read($n));
        $n = app(NotificationService::class)->notify('inbound.created', 'TEST', 'TEST', [$user->user_id], sourceModule: 'warehouse', subjectType: 'stock_document', subjectId: $doc,
            payload: ['warehouse_id' => $wh->id, 'document_id' => $doc], actorId: $user->user_id);
        $this->assertNull(Reference::read($n));
    }

    public function test_signed_snapshot_cannot_be_tampered_or_rebound_and_current_status_is_not_a_history_label(): void
    {
        [$user,$wh,$doc] = $this->fixture();
        $n = $this->notice($user, $wh, $doc);
        $r = NotificationRecipient::where('notification_id', $n->id)->firstOrFail();
        $before = Content::forNotification($n, $r->id);
        DB::table('stock_documents')->where('id', $doc)->update(['status' => 'SCANNING']);
        $this->assertSame($before, Content::forNotification($n, $r->id));
        DB::table('stock_documents')->where('id', $doc)->update(['doc_no' => 'PX-20261128183348']);
        $this->assertNull(Reference::read($n));
        DB::table('stock_documents')->where('id', $doc)->update(['doc_no' => 'PX-20261127183348']);
        $row = (array) DB::table(Reference::TABLE)->where('notification_id', $n->id)->first();
        $stored = json_decode($row[Reference::COLUMN], true);
        $stored['code'] = 'PX-20261128183348';
        // Existing evidence is append-only on PostgreSQL; inject a NEW forged fixture, never disable that guard.
        $forged = Notification::create(['event_key' => $n->event_key, 'source_module' => $n->source_module,
            'subject_type' => $n->subject_type, 'subject_id' => $n->subject_id, 'payload' => $n->payload,
            'title' => 'ISOLATED FORGED SNAPSHOT', 'body' => 'TEST ONLY', 'severity' => 'info', 'created_at' => now()]);
        $stored['notification_id'] = $forged->id;
        DB::table(Reference::TABLE)->insert(array_replace($row, ['notification_id' => $forged->id, Reference::COLUMN => json_encode($stored)]));
        $this->assertNull(Reference::read($forged));
        $this->assertNotSame('PX-20261128183348', Content::forNotification($forged, $r->id)['title']);
        $this->assertSame($row, (array) DB::table(Reference::TABLE)->where('notification_id', $n->id)->first());
        $n->payload = ['warehouse_id' => $wh->id, 'document_id' => (string) Str::uuid()];
        $this->assertNull(Reference::read($n));
    }

    public function test_current_permission_revoke_suppresses_reference_at_final_sender_boundary(): void
    {
        [$user,$wh,$doc,$role] = $this->fixture();
        $n = $this->notice($user, $wh, $doc);
        $r = NotificationRecipient::where('notification_id', $n->id)->firstOrFail();
        $data = $this->routing($r->id) + Content::forNotification($n, $r->id);
        $this->assertTrue(Content::validPair($data));
        $role->permissions()->detach();
        $user->increment('version');
        $this->assertFalse(Content::validPair($data));
        Http::preventStrayRequests();
        Http::fake();
        $this->assertSame('REJECTED', $this->sender()->send('ISOLATED-OPAQUE-FCM-TOKEN', $data)['state']);
        Http::assertNothingSent();
    }

    public function test_producer_dispatch_replay_does_not_replace_snapshot_or_create_duplicate_notice(): void
    {
        [$user,$wh,$doc] = $this->fixture();
        $one = $this->notice($user, $wh, $doc, [], 'stable-reference-dispatch');
        $before = DB::table(Reference::TABLE)->where('notification_id', $one->id)->value(Reference::COLUMN);
        DB::table('stock_documents')->where('id', $doc)->update(['doc_no' => 'PX-20261128183348']);
        $two = $this->notice($user, $wh, $doc, [], 'stable-reference-dispatch');
        $this->assertSame($one->id, $two->id);
        $this->assertSame($before, DB::table(Reference::TABLE)->where('notification_id', $one->id)->value(Reference::COLUMN));
        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_permission_revoked_during_oauth_cannot_reach_the_provider(): void
    {
        [$user, $wh, $doc, $role] = $this->fixture();
        $n = $this->notice($user, $wh, $doc);
        $r = NotificationRecipient::where('notification_id', $n->id)->firstOrFail();
        $data = $this->routing($r->id) + Content::forNotification($n, $r->id);
        $this->assertTrue(Content::validPair($data));
        Http::preventStrayRequests();
        Http::fake();
        $tokens = new class($role, $user) implements FcmAccessTokenSource
        {
            public function __construct(private $role, private $user) {}

            public function accessToken(): string
            {
                $this->role->permissions()->detach();
                $this->user->increment('version');

                return 'ISOLATED-OAUTH';
            }
        };
        $this->assertSame('REJECTED', (new FcmHttpSender($tokens))->send('ISOLATED-OPAQUE-FCM-TOKEN', $data)['state']);
        Http::assertNothingSent();
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_missing_private_reference_source_never_reads_current_owner_as_legacy_fallback(): void
    {
        [$user,$wh,$doc] = $this->fixture();
        $n = $this->notice($user, $wh, $doc);
        $r = NotificationRecipient::where('notification_id', $n->id)->firstOrFail();
        Schema::rename(Reference::TABLE, 'isolated_ref_unavailable');
        try {
            $this->assertNull(Reference::read($n));
            $this->assertSame(Content::forEvent('outbound.created', 'warehouse', $r->id), Content::forNotification($n, $r->id));
        } finally {
            Schema::rename('isolated_ref_unavailable', Reference::TABLE);
        }
    }

    public function test_strict_code_grammar_does_not_turn_code_digits_into_timestamps_or_accept_personal_text(): void
    {
        foreach ([['PN-20261129123456', 'INBOUND'], ['PX-20261129-0001', 'OUTBOUND'], ['BH-20261129123456', 'WARRANTY'],
            ['CID-20261129-0001', 'COMPONENT_ISSUE'], ['REV-20261129123456-AB12CD', 'REVERSAL']] as [$code,$kind]) {
            $this->assertTrue(Reference::validCode($code, $kind));
        }
        foreach (['PX-20261129000099', 'PX-20260230123456', 'PX-20261129-0000', 'WC-old', 'secret@example.test', '0900000000'] as $bad) {
            $this->assertFalse(Reference::validCode($bad, 'OUTBOUND'));
        }
    }

    public function test_inbound_reference_requires_receipt_type_and_destination_warehouse_not_a_matching_text(): void
    {
        [$user, $wh] = $this->fixture();
        $doc = (string) Str::uuid();
        DB::table('stock_documents')->insert(['id' => $doc, 'doc_type' => 'receipt', 'doc_no' => 'PN-20261129143000',
            'doc_date' => '2026-11-29', 'status' => 'DRAFT', 'dst_warehouse_id' => $wh->id,
            'created_by' => $user->user_id, 'updated_by' => $user->user_id, 'create_idempotency_key' => (string) Str::uuid(),
            'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $n = app(NotificationService::class)->notify('inbound.completed', 'SECRET', 'SECRET', [$user->user_id],
            sourceModule: 'warehouse', subjectType: 'stock_document', subjectId: $doc,
            payload: ['warehouse_id' => $wh->id, 'document_id' => $doc], actorId: $user->user_id);
        $r = NotificationRecipient::where('notification_id', $n->id)->firstOrFail();
        $pair = Content::forNotification($n, $r->id);
        $this->assertSame('PN-20261129143000', $pair['title']);
        $this->assertSame('Đã ghi nhận ghi sổ phiếu nhập. Chạm để xem chi tiết.', $pair['body']);
        $this->assertTrue(Content::validPair($this->routing($r->id) + $pair));
        $this->assertSame('DRAFT', DB::table('stock_documents')->where('id', $doc)->value('status'));
        DB::table('warehouses')->where('id', $wh->id)->update(['status' => 'INACTIVE']);
        $this->assertFalse(Content::validPair($this->routing($r->id) + $pair));
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_unstamped_test_context_cannot_claim_a_business_owner_or_code(): void
    {
        [$user, $wh, $doc] = $this->fixture();
        config()->set('notification_delivery.tier', 'dev-test');
        $n = Notification::create(['event_key' => 'system.notification.test', 'source_module' => 'notification',
            'title' => 'PX-20261127183348', 'body' => 'SECRET', 'severity' => 'info', 'created_at' => now(),
            'payload' => ['warehouse_id' => $wh->id, 'test_readback_context' => [
                'contract' => 'notification-dev-readback-v1', 'owner_type' => 'stock_document', 'owner_id' => $doc, 'warehouse_id' => $wh->id]]]);
        $r = NotificationRecipient::create(['notification_id' => $n->id, 'user_id' => $user->user_id, 'created_at' => now()]);
        $this->assertNull(Reference::read($n));
        $pair = Content::forNotification($n, $r->id, true);
        $this->assertSame(Content::forEvent('system.notification.test', 'notification', $r->id, true), $pair);
        $subject = P13NotificationPresentation::subject($r);
        $this->assertSame('TEST_OWNER_UNAVAILABLE', $subject['mapping_status']);
        $this->assertNull($subject['read_target']);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_warranty_and_reversal_references_come_from_exact_typed_persisted_owners(): void
    {
        [$user, $wh, $doc] = $this->fixture();
        $case = (string) Str::uuid();
        DB::table('warranty_case')->insert(WarrantyCasePii::encode([
            'warranty_case_id' => $case, 'warranty_case_code' => 'BH-20261129143000',
            'identification_status' => 'TEMP_ONLY', 'temporary_item_code' => 'TEMP-ISOLATED-'.$case,
            'missing_code_reason' => 'Isolated TEST has no physical label', 'manual_product_description' => 'Isolated reference TEST',
            'created_by' => $user->user_id, 'status' => 'RECEIVED', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]));
        DB::table(WarrantyWarehouseScope::TABLE)->insert(['warranty_case_id' => $case, 'warehouse_id' => $wh->id,
            'source' => 'EXPLICIT_REQUEST', 'actor_id' => $user->user_id, 'auth_session_id' => null, 'assigned_at' => now(), 'evidence' => null]);
        $rev = (string) Str::uuid();
        DB::table('reversal_document')->insert(['reversal_document_id' => $rev, 'document_no' => 'REV-20261129143000-AB12CD',
            'stock_document_id' => $doc, 'original_document_id' => $doc, 'original_document_type' => 'OUTBOUND',
            'warehouse_id' => $wh->id, 'status' => 'DRAFT', 'reason' => 'Isolated TEST', 'reason_text' => 'Isolated TEST',
            'created_by' => $user->user_id, 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([['warranty.case_created', 'warranty_case', $case, 'case_id', 'BH-20261129143000'],
            ['reversal.created', 'reversal_document', $rev, 'reversal_id', 'REV-20261129143000-AB12CD']] as [$event, $type, $id, $fk, $code]) {
            $n = app(NotificationService::class)->notify($event, 'SECRET', 'SECRET', [$user->user_id],
                sourceModule: 'warehouse', subjectType: $type, subjectId: $id,
                payload: ['warehouse_id' => $wh->id, $fk => $id], actorId: $user->user_id);
            $r = NotificationRecipient::where('notification_id', $n->id)->firstOrFail();
            $pair = Content::forNotification($n, $r->id);
            $this->assertSame($code, $pair['title']);
            $this->assertTrue(Content::validPair($this->routing($r->id) + $pair));
            $this->assertStringNotContainsString('SECRET', $pair['body']);
        }
        $this->assertDatabaseCount('stock_movements', 0);
    }

    private function fixture(): array
    {
        [$user] = $this->actor();
        $wh = $this->warehouseFixture();
        $role = Role::create(['role_code' => 'REF_'.Str::upper(Str::random(8)), 'role_name' => 'Isolated ref TEST', 'scope_type' => 'WAREHOUSE', 'status' => 'ACTIVE']);
        foreach (['outbound.view', 'inbound.view', 'inventory.view', 'warranty.view', 'documents.read'] as $key) {
            $p = Permission::firstOrCreate(['permission_key' => $key], ['permission_name' => $key, 'scope_type' => 'FUNCTION', 'status' => 'ACTIVE']);
            $role->permissions()->attach($p->permission_id, ['role_permission_id' => (string) Str::uuid()]);
        }
        $user->roles()->attach($role->role_id, ['user_role_id' => (string) Str::uuid(), 'scope_ref' => $wh->id]);
        $user->increment('version');
        $doc = (string) Str::uuid();
        DB::table('stock_documents')->insert(['id' => $doc, 'doc_type' => 'issue', 'doc_no' => 'PX-20261127183348', 'doc_date' => '2026-11-27',
            'status' => 'DRAFT', 'src_warehouse_id' => $wh->id, 'recipient_name' => 'Isolated TEST recipient',
            'created_by' => $user->user_id, 'updated_by' => $user->user_id,
            'create_idempotency_key' => (string) Str::uuid(), 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return [$user, $wh, $doc, $role];
    }

    private function notice($user, $warehouse, string $doc, array $extra = [], ?string $dispatch = null): Notification
    {
        return app(NotificationService::class)->notify('outbound.created', 'SECRET-PHONE-OTP title', 'SECRET-PHONE-OTP customer text', [$user->user_id],
            sourceModule: 'warehouse', subjectType: 'stock_document', subjectId: $doc,
            payload: array_replace(['warehouse_id' => $warehouse->id, 'document_id' => $doc, 'doc_no' => 'WRONG-NUMBER-FROM-PAYLOAD'], $extra),
            actorId: $user->user_id, dispatchKey: $dispatch);
    }

    private function routing(string $recipient): array
    {
        return ['contract' => 'notification-delivery-v1', 'delivery_id' => (string) Str::uuid(), 'recipient_id' => $recipient,
            'registration_id' => (string) Str::uuid(), 'binding_version' => '1', 'expires_at' => now()->utc()->addMinutes(5)->toIso8601String()];
    }

    private function sender(): FcmHttpSender
    {
        return new FcmHttpSender(new class implements FcmAccessTokenSource
        {
            public function accessToken(): string
            {
                return 'ISOLATED-OAUTH';
            }
        });
    }

    private function example(string $name, array $value): void
    {
        $dir = getenv('FCM_SAFE_REF_EVIDENCE_DIR');
        if (is_string($dir) && $dir !== '' && app()->environment('testing')) {
            file_put_contents($dir.'/'.$name, json_encode(
                ['evidence_kind' => 'ISOLATED_MOCK_PROVIDER_NOT_LIVE_DELIVERY', 'data' => $value], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
    }
}
