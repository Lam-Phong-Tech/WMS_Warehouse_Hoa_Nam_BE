<?php

namespace Modules\Notification\Delivery;

use Modules\Auth\Models\User;
use Modules\Notification\Models\Notification;
use Modules\Notification\Models\NotificationRecipient;
use Modules\Notification\Support\NotificationContentAccess;
use Throwable;

/** Push display text is a finite event summary, never a stored/free-form message. */
final class NotificationPushContent
{
    public const REVISION = 'notification-safe-wire-r4-r2';

    private const ACCOUNT = ['title' => 'Thông báo bảo mật tài khoản', 'body' => 'Có cập nhật bảo mật tài khoản. Mở ứng dụng để xem chi tiết.'];

    private const NEUTRAL = ['title' => 'Hoa Nam · Thông báo', 'body' => 'Thông báo đã được ghi nhận. Mở ứng dụng để xem chi tiết.'];

    public static function neutral(): array
    {
        return self::NEUTRAL;
    }

    private const EVENTS = [
        'inbound.created' => ['Nhập kho · Phiếu mới', 'Đã ghi nhận tạo phiếu nhập. Mở ứng dụng để xem mã phiếu và hàng hóa.'],
        'outbound.created' => ['Xuất kho · Phiếu mới', 'Đã ghi nhận tạo phiếu xuất. Mở ứng dụng để xem mã phiếu và hàng hóa.'],
        'inbound.scan_started' => ['Nhập kho · Kiểm đếm', 'Đã ghi nhận bắt đầu kiểm đếm phiếu nhập. Mở ứng dụng để xem chi tiết.'],
        'outbound.scan_started' => ['Xuất kho · Soạn hàng', 'Đã ghi nhận bắt đầu soạn phiếu xuất. Mở ứng dụng để xem chi tiết.'],
        'inbound.completed' => ['Nhập kho · Đã ghi sổ', 'Đã ghi nhận sự kiện ghi sổ nhập kho. Mở ứng dụng để xem mã phiếu và chi tiết.'],
        'outbound.posted' => ['Xuất kho · Đã ghi sổ', 'Đã ghi nhận sự kiện ghi sổ xuất kho. Mở ứng dụng để xem mã phiếu và chi tiết.'],
        'inbound.cancelled' => ['Nhập kho · Hủy phiếu', 'Đã ghi nhận hủy phiếu nhập. Mở ứng dụng để xem mã phiếu và chi tiết.'],
        'outbound.cancelled' => ['Xuất kho · Hủy phiếu', 'Đã ghi nhận hủy phiếu xuất. Mở ứng dụng để xem mã phiếu và chi tiết.'],
        'warranty.case_created' => ['Bảo hành · Tiếp nhận hồ sơ', 'Đã ghi nhận tiếp nhận hồ sơ bảo hành. Mở ứng dụng để xem mã hồ sơ và chi tiết.'],
        'warranty.status_changed' => ['Bảo hành · Cập nhật trạng thái', 'Đã ghi nhận sự kiện đổi trạng thái bảo hành. Mở ứng dụng để xem các mốc xử lý.'],
        'inbound.sku_info_pending' => ['Nhập kho · Cần thông tin hàng hóa', 'Đã ghi nhận yêu cầu bổ sung thông tin hàng hóa cho phiếu nhập. Mở ứng dụng để xem mục cần xử lý.'],
        'reversal.created' => ['Đảo giao dịch · Phiếu mới', 'Đã ghi nhận tạo phiếu đảo giao dịch. Mở ứng dụng để xem mã phiếu và chi tiết.'],
        'reversal.posted' => ['Đảo giao dịch · Đã ghi sổ', 'Đã ghi nhận sự kiện ghi sổ đảo giao dịch. Mở ứng dụng để xem mã phiếu và chi tiết.'],
        'reversal.cancelled' => ['Đảo giao dịch · Hủy phiếu', 'Đã ghi nhận hủy phiếu đảo giao dịch. Mở ứng dụng để xem mã phiếu và chi tiết.'],
        'stock.shortage_detected' => ['Tồn kho · Cảnh báo thiếu hàng', 'Đã ghi nhận cảnh báo tồn kho dưới ngưỡng. Mở ứng dụng để xem phạm vi và số liệu.'],
    ];

    private static function recipient(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/Di', $id) === 1;
    }

    /** No title/body, document number, payload, customer text or status string parameter exists. */
    public static function forEvent(string $event, string $module, string $recipientId, bool $devTest = false): array
    {
        if (! self::recipient($recipientId)) {
            return [];
        }
        if (in_array($module, ['auth', 'iam'], true) || preg_match('/^(?:user|role|security|auth|account)\./D', $event)) {
            return self::ACCOUNT;
        }
        $reference = strtoupper(substr($recipientId, 0, 8)); // Display only; full routing identity remains unchanged.
        if ($module === 'warehouse' && isset(self::EVENTS[$event])) {
            [$title, $body] = self::EVENTS[$event];

            return ['title' => $title, 'body' => $body.' Tham chiếu thông báo: '.$reference.'.'];
        }
        if ($devTest && $module === 'notification' && $event === 'system.notification.test') {
            return ['title' => 'Hoa Nam · Kiểm tra thông báo DEV', 'body' => 'Thông báo thử đã được tạo trên DEV. Tham chiếu thông báo: '.$reference.'.'];
        }

        return [];
    }

    /** Defense in depth at the final provider boundary, including other internal callers. */
    public static function validPair(array $data, bool $devTest = false): bool
    {
        if (! self::recipient($data['recipient_id'] ?? null) || ! is_string($data['title'] ?? null) || ! is_string($data['body'] ?? null)) {
            return false;
        }
        $pair = ['title' => $data['title'], 'body' => $data['body']];
        if ($pair === self::ACCOUNT || $pair === self::NEUTRAL) {
            return true;
        }
        foreach (array_keys(self::EVENTS) as $event) {
            if ($pair === self::forEvent($event, 'warehouse', $data['recipient_id'])) {
                return true;
            }
        }

        if ($devTest && $pair === self::forEvent('system.notification.test', 'notification', $data['recipient_id'], true)) {
            return true;
        }
        $referenceTitle = false;
        foreach (['INBOUND', 'OUTBOUND', 'WARRANTY', 'REVERSAL', 'COMPONENT_ISSUE'] as $kind) {
            $referenceTitle = $referenceTitle || SafePushReference::validCode($data['title'], $kind);
        }
        if (! $referenceTitle) {
            return false;
        }
        try {
            $recipient = NotificationRecipient::find($data['recipient_id']);
            $user = $recipient === null ? null : User::whereKey($recipient->user_id)->first();
            $notification = $recipient?->notification;
            if ($user === null || $notification === null || ! NotificationContentAccess::allows($user, $notification)) {
                return false;
            }
            $reference = SafePushReference::read($notification);

            return $reference !== null && SafePushReference::permits($user, $reference)
                && $pair === self::forNotification($notification, $data['recipient_id'], $devTest);
        } catch (Throwable) {
            return false;
        }
    }

    public static function forNotification(Notification $notification, string $recipientId, bool $devTest = false): array
    {
        $pair = self::forEvent((string) $notification->event_key, (string) $notification->source_module, $recipientId, $devTest);
        if ($devTest && SafePushReference::readbackContext($notification) !== null) {
            $reference = SafePushReference::read($notification);
            if ($reference !== null) {
                return ['title' => $reference['code'], 'body' => ReadbackNotificationTest::BODY];
            }
        }
        if ($pair === [] || $notification->source_module !== 'warehouse' || ! isset(self::EVENTS[$notification->event_key])) {
            return $pair;
        }
        $reference = SafePushReference::read($notification);
        if ($reference !== null) {
            $action = match ($notification->event_key) {
                'inbound.created' => 'Phiếu nhập mới đã được tạo.',
                'outbound.created' => 'Phiếu xuất mới đã được tạo.',
                'inbound.scan_started' => 'Đã ghi nhận bắt đầu kiểm đếm phiếu nhập.',
                'outbound.scan_started' => 'Đã ghi nhận bắt đầu soạn phiếu xuất.',
                'inbound.completed' => 'Đã ghi nhận ghi sổ phiếu nhập.',
                'outbound.posted' => 'Đã ghi nhận ghi sổ phiếu xuất.',
                'inbound.cancelled' => 'Đã ghi nhận hủy phiếu nhập.',
                'outbound.cancelled' => 'Đã ghi nhận hủy phiếu xuất.',
                'warranty.case_created' => 'Đã tiếp nhận hồ sơ bảo hành.',
                'warranty.status_changed' => 'Đã ghi nhận cập nhật trạng thái bảo hành.',
                'inbound.sku_info_pending' => 'Đã ghi nhận yêu cầu bổ sung thông tin hàng hóa.',
                'reversal.created' => 'Phiếu đảo giao dịch mới đã được tạo.',
                'reversal.posted' => 'Đã ghi nhận ghi sổ đảo giao dịch.',
                'reversal.cancelled' => 'Đã ghi nhận hủy phiếu đảo giao dịch.',
                default => null,
            };
            if ($action !== null) {
                return ['title' => $reference['code'], 'body' => $action.' Chạm để xem chi tiết.'];
            }
        }

        return $pair;
    }
}
