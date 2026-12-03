<?php

namespace Tests\Unit;

use Modules\Notification\Delivery\NotificationPushContent as Content;
use PHPUnit\Framework\TestCase;

final class NotificationPushContentPolicyTest extends TestCase
{
    public function test_event_summary_does_not_accept_historical_content_or_document_number(): void
    {
        $id = '274290cb-451e-4c9b-bd29-6f2e12808519';
        $pair = Content::forEvent('inbound.created', 'warehouse', $id);
        $this->assertSame('Nhập kho · Phiếu mới', $pair['title']);
        $this->assertStringContainsString('274290CB', $pair['body']);
        $this->assertFalse(Content::validPair(['recipient_id' => $id, 'title' => $pair['title'], 'body' => 'SECRET-HISTORICAL-PHONE-OTP']));
        $this->assertSame(4, (new \ReflectionMethod(Content::class, 'forEvent'))->getNumberOfParameters());
    }

    public function test_account_unknown_and_qa_policy(): void
    {
        $id = '274290cb-451e-4c9b-bd29-6f2e12808519';
        $this->assertSame('Thông báo bảo mật tài khoản', Content::forEvent('security.alert_raised', 'auth', $id)['title']);
        $this->assertSame([], Content::forEvent('warehouse.future', 'warehouse', $id));
        $this->assertSame([], Content::forEvent('system.notification.test', 'notification', $id));
        $this->assertNotEmpty(Content::forEvent('system.notification.test', 'notification', $id, true));
    }

    public function test_all_current_warehouse_listener_events_have_specific_bounded_safe_pairs(): void
    {
        $id = '274290cb-451e-4c9b-bd29-6f2e12808519';
        $events = ['inbound.created', 'outbound.created', 'inbound.scan_started', 'outbound.scan_started', 'inbound.completed', 'outbound.posted', 'inbound.cancelled', 'outbound.cancelled', 'warranty.case_created', 'warranty.status_changed', 'inbound.sku_info_pending', 'reversal.created', 'reversal.posted', 'reversal.cancelled', 'stock.shortage_detected'];
        foreach ($events as $event) {
            $pair = Content::forEvent($event, 'warehouse', $id);
            $this->assertNotEmpty($pair, $event);
            $this->assertNotSame(Content::neutral(), $pair, $event);
            $this->assertTrue(Content::validPair(['recipient_id' => $id] + $pair), $event);
            $this->assertLessThanOrEqual(256, strlen($pair['title']));
            $this->assertLessThanOrEqual(2048, strlen($pair['body']));
            $this->assertStringContainsString('274290CB', $pair['body']);
            $this->assertSame([], Content::forEvent($event, 'foreign', $id));
        }
        $this->assertSame('notification-safe-wire-r4-r2', Content::REVISION);
    }
}
