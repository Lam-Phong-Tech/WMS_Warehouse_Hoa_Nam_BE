<?php

namespace Tests\Feature;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Auth\Models\Permission;
use Modules\Auth\Models\Role;
use Modules\Auth\Support\AuthCache;
use Modules\Auth\Support\P10SessionFamily;
use Modules\Notification\Delivery\DeliverySender;
use Modules\Notification\Delivery\FcmAccessTokenSource;
use Modules\Notification\Delivery\FcmHttpSender;
use Modules\Notification\Delivery\NotificationOutbox;
use Modules\Notification\Delivery\NotificationPushContent;
use Modules\Notification\Models\NotificationRecipient;
use Modules\Notification\Services\NotificationService;
use Modules\Warehouse\Models\StockDocument;
use Modules\Warehouse\Models\Warehouse;
use Tests\Feature\Concerns\PushDeliveryTestCase;

class NotificationDeliveryOutboxTest extends PushDeliveryTestCase
{
    use DatabaseMigrations;

    public function runDatabaseMigrations(): void
    {
        // Real outer commits are necessary for this test. Discard the isolated
        // memory DB instead of invoking irreversible business migration downs.
        $this->beforeRefreshingDatabase();
        $this->artisan('migrate:fresh', $this->migrateFreshUsing());
        $this->app[Kernel::class]->setArtisan(null);
        $this->beforeApplicationDestroyed(function (): void {
            RefreshDatabaseState::$migrated = false;
        });
        $this->afterRefreshingDatabase();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->assertTrue(Schema::hasTable('notification_deliveries'), 'Durable delivery outbox must be migrated in the isolated test DB.');
    }

    public function test_ios_outbox_selects_apple_sender_without_changing_owner_or_read_state(): void
    {
        [$user, $token] = $this->actor();
        $installation = (string) Str::uuid();
        $headers = $this->headersFor($token, $this->proof()) + ['X-Notification-Client-Platform' => 'IOS', 'X-Notification-App-Package' => 'vn.info.lptech.wmshoanam'];
        $this->putJson(self::BASE.'/installations/'.$installation, array_replace($this->body(), ['platform' => 'IOS']), $headers)->assertCreated();
        $notification = app(NotificationService::class)->notify('user.account_changed', 'PRIVATE-TEST-CONTENT', 'PRIVATE-TEST-CONTENT', [(string) $user->user_id], sourceModule: 'auth', subjectType: 'user', subjectId: (string) $user->user_id, payload: ['user_id' => (string) $user->user_id], dispatchKey: 'ios-only-transport');
        $sender = new class implements \Modules\Notification\Delivery\AppleDeliverySender {
            public array $apple = [];
            public function send(string $token, array $data): array {throw new \LogicException('iOS must not use Android/Web wire');}
            public function sendApple(string $token, array $data): array {$this->apple[] = $data;return ['state' => 'PROVIDER_ACCEPTED', 'provider_id' => 'TEST-APPLE'];}
        };
        app(NotificationOutbox::class)->drain($sender);
        $this->assertCount(1, $sender->apple);
        $this->assertStringNotContainsString('PRIVATE-TEST-CONTENT', json_encode($sender->apple));
        $this->assertSame('PROVIDER_ACCEPTED', DB::table('notification_deliveries')->value('state'));
        $this->assertSame(1, (int) DB::table('notification_deliveries')->value('attempts'));
        $this->assertNull(DB::table('notification_recipients')->where('notification_id', $notification->id)->value('read_at'));
        app(NotificationOutbox::class)->drain($sender);
        $this->assertCount(1, $sender->apple, 'No replay after provider acceptance');
    }

    private function registered(): array
    {
        [$u,$t] = $this->actor();
        $id = (string) Str::uuid();
        $proof = $this->proof();
        $r = $this->putJson(self::BASE.'/installations/'.$id, $this->body(), $this->headersFor($t, $proof))->assertCreated();

        return [$u, $r->json('data.registration_id')];
    }

    public function test_current_subject_warehouse_and_current_rights_are_revalidated_not_only_event_payload(): void
    {
        [$u] = $this->registered();
        $warehouse = $this->ensureActiveWarehouse('PUSH-WH-A', 'TEST A');
        $other = Warehouse::create(['code' => 'PUSH-WH-B', 'name' => 'TEST B', 'status' => 'INACTIVE']);
        $this->assertNotSame((string) $warehouse->id, (string) $other->id);
        $role = Role::create(['role_code' => 'PUSH_'.Str::random(8), 'role_name' => 'TEST operator', 'scope_type' => 'WAREHOUSE', 'status' => 'ACTIVE']);
        foreach ([$warehouse, $other] as $w) {
            $u->roles()->attach($role->role_id, ['user_role_id' => (string) Str::uuid(), 'scope_ref' => $w->id]);
        }
        $permission = Permission::firstOrCreate(['permission_key' => 'inbound.view'], ['permission_name' => 'TEST inbound read', 'scope_type' => 'FUNCTION', 'status' => 'ACTIVE']);
        DB::table('role_permission')->insert(['role_permission_id' => (string) Str::uuid(), 'role_id' => $role->role_id, 'permission_id' => $permission->permission_id, 'created_at' => now(), 'updated_at' => now()]);
        AuthCache::bumpVersionForUsersWithRole($role->role_id);
        $this->assertTrue($u->fresh()->canAccessWarehouse((string) $other->id));
        $this->assertTrue($u->fresh()->hasPermission('inbound.view'));
        $doc = StockDocument::create(['doc_type' => 'receipt', 'doc_no' => 'TEST-PUSH-'.Str::uuid(), 'doc_date' => now()->toDateString(), 'status' => 'DRAFT', 'dst_warehouse_id' => $warehouse->id, 'created_by' => $u->user_id, 'updated_by' => $u->user_id]);
        app(NotificationService::class)->notify('inbound.created', 'TEST', 'TEST', [(string) $u->user_id], sourceModule: 'warehouse', subjectType: 'stock_document', subjectId: (string) $doc->id, payload: ['document_id' => (string) $doc->id, 'type' => 'receipt', 'warehouse_id' => $other->id], dispatchKey: 'wrong-current-wh');
        $s = $this->sender();
        app(NotificationOutbox::class)->drain($s);
        $this->assertSame([], $s->seen);
        $this->assertSame('SUPPRESSED', DB::table('notification_deliveries')->value('state'));
        app(NotificationService::class)->notify('inbound.created', 'TEST', 'TEST', [(string) $u->user_id], sourceModule: 'warehouse', subjectType: 'stock_document', subjectId: (string) $doc->id, payload: ['document_id' => (string) $doc->id, 'type' => 'receipt', 'warehouse_id' => $warehouse->id], dispatchKey: 'right-lost');
        DB::table('role_permission')->where('role_id', $role->role_id)->delete();
        AuthCache::bumpVersionForUsersWithRole($role->role_id);
        app(NotificationOutbox::class)->drain($s);
        $this->assertSame([], $s->seen);
    }

    /** Explicitly ephemeral fixtures: persisted old text and free document codes are never push text. */
    public function test_historical_warehouse_text_and_free_receipt_number_never_enter_push(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        [$u] = $this->registered();
        $wh = $this->contentWarehouse($u);
        $free = 'PN-FREE-SECRET-OTP123456';
        $secret = 'SECRET-OLD-OTP123456 user@example.invalid 0901234567';
        $doc = StockDocument::create(['doc_type' => 'receipt', 'doc_no' => $free, 'doc_date' => now()->toDateString(), 'status' => 'DRAFT', 'dst_warehouse_id' => $wh->id, 'created_by' => $u->user_id, 'updated_by' => $u->user_id]);
        $n = app(NotificationService::class)->notify('inbound.created', $secret, $secret, [(string) $u->user_id], sourceModule: 'warehouse', subjectType: 'stock_document', subjectId: (string) $doc->id, payload: ['document_id' => (string) $doc->id, 'type' => 'receipt', 'warehouse_id' => $wh->id, 'doc_no' => $free], dispatchKey: 'summary-historical');
        // Fixture setup only, inside the guarded isolated test DB. Never rewrite a live notification.
        DB::table('notifications')->where('id', $n->id)->update(['created_at' => now()->utc()->subMinutes(30)]);
        $recipient = NotificationRecipient::where('notification_id', $n->id)->firstOrFail();
        $sender = $this->sender();
        $out = app(NotificationOutbox::class);
        $this->assertSame(1, $out->drain($sender));
        $this->assertCount(1, $sender->seen);
        $data = $sender->seen[0]['data'];
        $expected = NotificationPushContent::forEvent('inbound.created', 'warehouse', (string) $recipient->id);
        $this->assertSame($expected['title'], $data['title']);
        $this->assertSame($expected['body'], $data['body']);
        foreach ([$secret, $free, 'OTP123456', 'user@example.invalid', '0901234567'] as $text) {
            $this->assertStringNotContainsString($text, json_encode($data, JSON_UNESCAPED_UNICODE));
        }
        $this->assertSame($secret, $n->fresh()->body);
        $this->assertSame($free, $doc->fresh()->doc_no);
        $this->assertNull($recipient->fresh()->read_at);
        $this->assertSame(0, $out->drain($sender));
        Http::assertNothingSent();
    }

    public function test_historical_account_message_is_neutral_at_outbox_boundary(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        [$u] = $this->registered();
        $secret = 'SECRET-ACCOUNT-OTP123456 user@example.invalid';
        $n = app(NotificationService::class)->notify('user.account_changed', $secret, $secret, [(string) $u->user_id], sourceModule: 'auth', subjectType: 'user', subjectId: (string) $u->user_id, payload: ['user_id' => (string) $u->user_id, 'message' => $secret], dispatchKey: 'summary-account');
        $s = $this->sender();
        $this->assertSame(1, app(NotificationOutbox::class)->drain($s));
        $this->assertCount(1, $s->seen);
        $this->assertSame('Thông báo bảo mật tài khoản', $s->seen[0]['data']['title']);
        $this->assertStringNotContainsString($secret, json_encode($s->seen[0]['data']));
        $this->assertSame($secret, $n->fresh()->body);
        Http::assertNothingSent();
    }

    public function test_unknown_event_is_still_suppressed_before_provider_not_promoted_by_display_policy(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        [$u] = $this->registered();
        $n = app(NotificationService::class)->notify('warehouse.future', 'SECRET-UNKNOWN', 'SECRET-UNKNOWN', [(string) $u->user_id], sourceModule: 'warehouse', dispatchKey: 'summary-unknown');
        $s = $this->sender();
        $this->assertSame(0, app(NotificationOutbox::class)->drain($s));
        $this->assertSame([], $s->seen);
        $this->assertSame('SUPPRESSED', DB::table('notification_deliveries')->where('recipient_id', NotificationRecipient::where('notification_id', $n->id)->value('id'))->value('state'));
        Http::assertNothingSent();
    }

    public function test_existing_dev_test_tuple_has_safe_summary_without_echoing_test_free_text(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        [$u] = $this->registered();
        config()->set('notification_delivery.tier', 'dev-test');
        $n = app(NotificationService::class)->notify('system.notification.test', 'SECRET-QA-OTP', 'SECRET-QA-OTP', [(string) $u->user_id], sourceModule: 'notification', dispatchKey: 'summary-dev-qa');
        $s = $this->sender();
        $this->assertSame(1, app(NotificationOutbox::class)->drain($s));
        $r = NotificationRecipient::where('notification_id', $n->id)->firstOrFail();
        $safe = NotificationPushContent::forEvent('system.notification.test', 'notification', (string) $r->id, true);
        $this->assertSame($safe['title'], $s->seen[0]['data']['title']);
        $this->assertSame($safe['body'], $s->seen[0]['data']['body']);
        $this->assertStringNotContainsString('SECRET-QA-OTP', json_encode($s->seen[0]['data']));
        Http::assertNothingSent();
    }

    public function test_route_only_historical_notice_is_neutral_on_real_fcm_wire_not_private_lookup_fallback(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://fcm.googleapis.com/v1/projects/hoa-nam-scanner-devtest/messages:send' => Http::response(['name' => 'projects/hoa-nam-scanner-devtest/messages/TEST-NEUTRAL'], 200)]);
        [$u] = $this->registered();
        $secret = 'SECRET-LEGACY-OTP user@example.invalid';
        $n = app(NotificationService::class)->notify('system.notification.test', $secret, $secret, [(string) $u->user_id], sourceModule: 'notification', dispatchKey: 'legacy-safe-wire');
        $r = NotificationRecipient::where('notification_id', $n->id)->firstOrFail();
        $sender = new FcmHttpSender(new class implements FcmAccessTokenSource
        {
            public function accessToken(): string
            {
                return 'TEST-ONLY-OAUTH';
            }
        });
        $this->assertSame(1, app(NotificationOutbox::class)->drain($sender));
        Http::assertSent(function ($request) use ($r, $secret) {
            $data = $request['message']['data'];
            $safe = NotificationPushContent::neutral();

            return $data['recipient_id'] === (string) $r->id && $data['title'] === $safe['title'] && $data['body'] === $safe['body'] && ! str_contains(json_encode($data), $secret) && ! isset($request['message']['notification']);
        });
        $this->assertSame($secret, $n->fresh()->body);
        $this->assertNull($r->fresh()->read_at);
        $this->assertSame('PROVIDER_ACCEPTED', DB::table('notification_deliveries')->where('recipient_id', $r->id)->value('state'));
        Http::assertSentCount(1);
    }

    private function contentWarehouse($u)
    {
        $wh = $this->ensureActiveWarehouse('SUM-'.Str::random(6), 'TEST summary warehouse');
        $role = Role::create(['role_code' => 'SUM_'.Str::random(8), 'role_name' => 'TEST summary reader', 'scope_type' => 'WAREHOUSE', 'status' => 'ACTIVE']);
        $u->roles()->attach($role->role_id, ['user_role_id' => (string) Str::uuid(), 'scope_ref' => $wh->id]);
        $permission = Permission::firstOrCreate(['permission_key' => 'inbound.view'], ['permission_name' => 'TEST inbound read', 'scope_type' => 'FUNCTION', 'status' => 'ACTIVE']);
        DB::table('role_permission')->insert(['role_permission_id' => (string) Str::uuid(), 'role_id' => $role->role_id, 'permission_id' => $permission->permission_id, 'created_at' => now(), 'updated_at' => now()]);
        AuthCache::bumpVersionForUsersWithRole($role->role_id);

        return $wh;
    }

    private function notice($u, string $key = 'same-test-dispatch')
    {
        return app(NotificationService::class)->notify('system.notification.test', 'TEST notification', 'TEST no PII', [(string) $u->user_id], sourceModule: 'notification', dispatchKey: $key);
    }

    public function test_worker_crash_lease_becomes_unknown_without_automatic_resend(): void
    {
        [$u] = $this->registered();
        $n = $this->notice($u, 'crash-lease');
        $id = DB::table('notification_deliveries')->value('id');
        DB::table('notification_deliveries')->where('id', $id)->update(['state' => 'SENDING', 'lease_token' => (string) Str::uuid(), 'lease_expires_at' => now()->utc()->subMinutes(3)->toIso8601String()]);
        $sender = $this->sender();
        $outbox = app(NotificationOutbox::class);
        $this->assertSame(0, $outbox->drain($sender));
        $this->assertSame([], $sender->seen);
        $this->assertSame('UNKNOWN', DB::table('notification_deliveries')->where('id', $id)->value('state'));
        $this->travel(3)->minutes();
        $this->assertSame(0, $outbox->drain($sender));
        $this->assertSame([], $sender->seen);
        $this->assertSame(1, DB::table('notification_deliveries')->count());
        $this->assertSame(1, DB::table('notifications')->where('id', $n->id)->count());
        $this->assertSame(1, DB::table('notification_recipients')->where('notification_id', $n->id)->count());
    }

    private function sender(string $outcome = 'PROVIDER_ACCEPTED'): DeliverySender
    {
        return new class($outcome) implements DeliverySender
        {
            public array $seen = [];

            public function __construct(private string $outcome) {}

            public function send(string $token, array $data): array
            {
                $this->seen[] = ['token' => $token, 'data' => $data];

                return ['state' => $this->outcome, 'provider_id' => $this->outcome === 'PROVIDER_ACCEPTED' ? 'TEST-PROVIDER-ID' : null, 'retry_after' => null];
            }
        };
    }

    public function test_recipient_and_delivery_survive_provider_flow_without_auto_read(): void
    {
        [$u,$binding] = $this->registered();
        $n = $this->notice($u);
        $r = NotificationRecipient::where('notification_id', $n->id)->firstOrFail();
        $this->notice($u);
        $this->assertSame(1, DB::table('notifications')->where('event_key', 'system.notification.test')->count());
        $this->assertSame(1, DB::table('notification_deliveries')->count());
        $s = $this->sender();
        $this->assertSame(1, app(NotificationOutbox::class)->drain($s));
        $this->assertSame((string) $r->id, $s->seen[0]['data']['recipient_id']);
        $this->assertNotSame((string) $n->id, $s->seen[0]['data']['recipient_id']);
        $this->assertSame($binding, $s->seen[0]['data']['registration_id']);
        $this->assertArrayNotHasKey('body', $s->seen[0]['data']);
        $this->assertArrayNotHasKey('title', $s->seen[0]['data']);
        $this->assertNull($r->fresh()->read_at);
        $this->assertSame(0, app(NotificationOutbox::class)->drain($s));
    }

    public function test_outer_rollback_and_in_transaction_drain_never_send(): void
    {
        [$u] = $this->registered();
        $s = $this->sender();
        DB::beginTransaction();
        $this->notice($u);
        $this->assertSame(0, app(NotificationOutbox::class)->drain($s));
        DB::rollBack();
        $this->assertSame(0, DB::table('notification_deliveries')->count());
        $this->assertSame([], $s->seen);
    }

    public function test_revoked_family_and_stale_binding_are_suppressed_before_send(): void
    {
        [$u,$binding] = $this->registered();
        $this->notice($u);
        $b = DB::table('notification_delivery_bindings')->where('id', $binding)->first();
        P10SessionFamily::revoke((string) $u->user_id, $b->auth_session_id);
        $s = $this->sender();
        app(NotificationOutbox::class)->drain($s);
        $this->assertSame([], $s->seen);
        $this->assertSame('SUPPRESSED', DB::table('notification_deliveries')->value('state'));
    }

    public function test_unknown_keeps_original_identity_without_retry_and_invalid_token_only_revokes_matching_binding(): void
    {
        [$u,$binding] = $this->registered();
        $this->notice($u);
        $s = $this->sender('UNKNOWN');
        $out = app(NotificationOutbox::class);
        $out->drain($s);
        $first = $s->seen[0]['data']['delivery_id'];
        $this->assertSame('UNKNOWN', DB::table('notification_deliveries')->value('state'));
        $original = DB::table('notification_deliveries')->where('id', $first)->first();
        $this->travel(2)->minutes();
        $this->assertSame(0, $out->drain($s));
        $this->assertCount(1, $s->seen);
        $unchanged = DB::table('notification_deliveries')->where('id', $first)->first();
        $this->assertEquals($original, $unchanged);
        $this->notice($u, 'independent-new-event');
        $bad = $this->sender('UNREGISTERED');
        $this->assertSame(1, $out->drain($bad));
        $this->assertNotSame($first, $bad->seen[0]['data']['delivery_id']);
        $this->assertSame('UNKNOWN', DB::table('notification_deliveries')->where('id', $first)->value('state'));
        $this->assertSame('INVALID', DB::table('notification_delivery_bindings')->where('id', $binding)->value('status'));
        $this->assertNull(DB::table('notification_delivery_bindings')->where('id', $binding)->value('token_ciphertext'));
    }

    public function test_disabled_delivery_keeps_pending_transport_unchanged_and_never_sends(): void
    {
        [$user] = $this->registered();
        $notification = $this->notice($user, 'disabled-transport');
        $before = DB::table('notification_deliveries')->first();
        config()->set('notification_delivery.enabled', false);
        $sender = $this->sender();
        $outbox = app(NotificationOutbox::class);
        $this->assertSame(0, $outbox->enqueue($notification));
        $this->assertSame(0, $outbox->drain($sender));
        $this->assertSame([], $sender->seen);
        $this->assertEquals($before, DB::table('notification_deliveries')->first());
        $this->assertNull(NotificationRecipient::where('notification_id', $notification->id)->value('read_at'));
    }

    public function test_missing_business_source_is_suppressed_without_replacing_recipient_data(): void
    {
        [$u] = $this->registered();
        app(NotificationService::class)->notify('warranty.case_created', 'TEST', 'TEST', [(string) $u->user_id], sourceModule: 'warehouse', subjectType: 'warranty_case', subjectId: (string) Str::uuid(), payload: ['case_id' => (string) Str::uuid()], dispatchKey: 'missing-owner');
        $s = $this->sender();
        app(NotificationOutbox::class)->drain($s);
        $this->assertSame([], $s->seen);
        $this->assertSame(1, DB::table('notification_recipients')->count());
        $this->assertSame('SUPPRESSED', DB::table('notification_deliveries')->value('state'));
    }
}
