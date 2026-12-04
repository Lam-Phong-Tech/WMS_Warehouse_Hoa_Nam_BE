<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Notification\Delivery\DeliveryConfig;
use Modules\Notification\Delivery\FcmAccessTokenSource;
use Modules\Notification\Delivery\FcmHttpSender;
use Modules\Notification\Delivery\NotificationPushContent;
use Tests\Feature\Concerns\PushDeliveryTestCase;

class NotificationIosDeliveryTest extends PushDeliveryTestCase
{
    use RefreshDatabase;

    public function test_ios_capability_is_opt_in_and_does_not_break_old_web_android_consumers(): void
    {
        $config = app(DeliveryConfig::class);
        $old = $config->publicPayload();
        $this->assertNotContains('IOS', $old['platforms']);
        $this->assertArrayNotHasKey('ios_bundle', $old);
        $ios = $config->publicPayload('IOS');
        $this->assertContains('IOS', $ios['platforms']);
        $this->assertSame(DeliveryConfig::IOS_BUNDLE, $ios['ios_bundle']);
        $this->assertSame($old['self_test_enabled'], $ios['self_test_enabled']);
    }

    public function test_native_ios_registration_requires_exact_bundle_platform_proof_and_version(): void
    {
        [$user, $token] = $this->actor();
        $id = (string) Str::uuid();
        $url = self::BASE.'/installations/'.$id;
        $proof = $this->proof();
        $h = $this->headersFor($token, $proof);
        $body = array_replace($this->body(), ['platform' => 'IOS']);
        $this->putJson($url, $body, $h)->assertForbidden();
        $h['X-Notification-Client-Platform'] = 'IOS';
        $h['X-Notification-App-Package'] = 'foreign.app';
        $this->putJson($url, $body, $h)->assertForbidden();
        $this->assertDatabaseCount('notification_delivery_installations', 0);
        $h['X-Notification-App-Package'] = DeliveryConfig::IOS_BUNDLE;
        $created = $this->putJson($url, $body, $h)->assertCreated()->assertJsonPath('data.active', true);
        $this->assertDatabaseHas('notification_delivery_installations', ['id' => $id, 'platform' => 'IOS']);
        $this->assertDatabaseCount('notification_delivery_bindings', 1);
        $this->putJson($url, array_replace($body, ['expected_version' => 1]), $h)->assertOk()->assertJsonPath('data.binding_version', 1);
        $this->putJson($url, $body, $h)->assertStatus(412);
        $wrong = $h; $wrong['X-Installation-Proof'] = $this->proof();
        $this->getJson($url, $wrong)->assertForbidden();
        $this->getJson($url, $h)->assertOk()->assertJsonPath('data.ownership', 'OWN');
        $this->assertDatabaseCount('notification_delivery_bindings', 1);
        $this->delete($url, [], $h + ['If-Match' => '"1"'])->assertOk()->assertJsonPath('data.active', false);
    }

    public function test_apple_alert_envelope_has_safe_finite_text_exact_topic_ttl_and_original_routing(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://fcm.googleapis.com/v1/projects/hoa-nam-scanner-devtest/messages:send' => Http::response(['name' => 'projects/hoa-nam-scanner-devtest/messages/TEST-ONLY'])]);
        $sender = new FcmHttpSender(new class implements FcmAccessTokenSource {public function accessToken(): string {return 'TEST-ONLY';}});
        $data = ['contract' => DeliveryConfig::CONTRACT, 'delivery_id' => (string) Str::uuid(), 'recipient_id' => (string) Str::uuid(), 'registration_id' => (string) Str::uuid(), 'binding_version' => '3', 'expires_at' => now()->utc()->addMinutes(10)->toIso8601String()];
        $data += NotificationPushContent::forEvent('inbound.created', 'warehouse', $data['recipient_id']);
        $this->assertSame('PROVIDER_ACCEPTED', $sender->sendApple('TEST-OPAQUE-IOS-TOKEN', $data)['state']);
        Http::assertSent(function ($request) use ($data) {
            $message = $request['message'];
            $this->assertSame($data, $message['data']);
            $this->assertArrayNotHasKey('notification', $message);
            $this->assertArrayNotHasKey('android', $message);
            $this->assertSame(DeliveryConfig::IOS_BUNDLE, $message['apns']['headers']['apns-topic']);
            $this->assertSame('alert', $message['apns']['headers']['apns-push-type']);
            $this->assertSame('10', $message['apns']['headers']['apns-priority']);
            $this->assertSame($data['delivery_id'], $message['apns']['headers']['apns-collapse-id']);
            $this->assertSame(['title' => $data['title'], 'body' => $data['body']], $message['apns']['payload']['aps']['alert']);
            $this->assertEqualsWithDelta(600, (int) $message['apns']['headers']['apns-expiration'] - now()->timestamp, 1);
            return true;
        });
        $unsafe = array_replace($data, ['body' => 'SECRET-OTP-MUST-NOT-LEAVE']);
        $this->assertSame('REJECTED', $sender->sendApple('TEST-OPAQUE-IOS-TOKEN', $unsafe)['state']);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('notification_deliveries', 0);
    }
}
