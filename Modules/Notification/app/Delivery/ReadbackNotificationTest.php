<?php

namespace Modules\Notification\Delivery;

use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;
use Modules\Notification\Models\NotificationRecipient;
use Modules\Notification\Services\NotificationService;

/** Explicit DEV metadata diagnostic, never a fabricated warehouse domain event. */
final class ReadbackNotificationTest
{
    public const CONTRACT = 'notification-dev-readback-v1';

    public const BODY = 'DEV TEST: kiểm tra đọc lại phiếu xuất. Chạm để xem chi tiết.';

    public function preview(string $actorId, string $warehouseId, string $documentId): array
    {
        if (! app()->environment('testing') || config('notification_delivery.tier') !== 'dev-test'
            || config('app.url') !== 'https://khohoanamdev.lptech.info.vn') {
            ApiError::abort(403, 'NOTIFICATION_READBACK_DEV_ONLY', 'Readback diagnostic chỉ mở tại DEV/TEST đã duyệt.');
        }
        $actor = User::whereKey($actorId)->first();
        if ($actor === null || ! SafePushReference::permits($actor, [
            'warehouse_id' => $warehouseId, 'kind' => 'OUTBOUND', 'source_module' => 'notification',
        ])) {
            ApiError::abort(403, 'NOTIFICATION_READBACK_SCOPE_DENIED', 'Chưa xác minh được quyền đọc phiếu của chủ TEST.');
        }
        $document = DB::table('stock_documents')->where('id', $documentId)->where('doc_type', 'issue')
            ->where('src_warehouse_id', $warehouseId)->whereNull('deleted_at')->first(['id', 'doc_no', 'version', 'status']);
        if ($document === null || ! SafePushReference::validCode($document->doc_no, 'OUTBOUND')) {
            ApiError::abort(409, 'NOTIFICATION_READBACK_OWNER_UNVERIFIED', 'Owner hoặc mã PX chưa đủ bằng chứng để làm readback.');
        }

        return ['contract' => self::CONTRACT, 'event_key' => 'system.notification.test', 'source_module' => 'notification',
            'actor_id' => $actorId, 'warehouse_id' => $warehouseId, 'document_id' => $documentId,
            'title' => $document->doc_no, 'body' => self::BODY, 'current_owner_status' => $document->status,
            'current_owner_version' => $document->version, 'business_event_claimed' => false,
            'read_target' => ['method' => 'GET', 'path' => '/api/v1/mini-app/outbound-documents/'.$documentId, 'query' => ['warehouse_id' => $warehouseId]],
            'stock_effect' => 'NONE', 'will_enqueue' => false, 'provider_dispatch_performed_by_command' => false,
            'requires_fresh_scoped_canary' => true];
    }

    public function create(string $actorId, string $warehouse, string $document, string $registration, int $version, string $requestKey, string $runId): array
    {
        if (! Str::isUuid($requestKey) || ! app(DeliveryConfig::class)->transportReady()
            || ! Schema::hasColumn(SafePushReference::TABLE, SafePushReference::COLUMN)) {
            ApiError::abort(409, 'NOTIFICATION_READBACK_NOT_READY', 'Chưa đủ schema/transport/identity để chuẩn bị TEST.');
        }

        return DB::transaction(function () use ($actorId, $warehouse, $document, $registration, $version, $requestKey, $runId): array {
            $actor = User::whereKey($actorId)->lockForUpdate()->first();
            $canary = app(AndroidTestCanary::class);
            $manifest = $canary->active();
            if ($actor === null || $manifest === null || $manifest['run_id'] !== $runId || $manifest['user_id'] !== $actorId) {
                ApiError::abort(403, 'NOTIFICATION_READBACK_CANARY_REQUIRED', 'Cần canary TEST riêng còn hiệu lực của đúng chủ máy.');
            }
            $binding = DB::table('notification_delivery_bindings')->where('id', $registration)->first();
            $installation = $binding === null ? null : DB::table('notification_delivery_installations')->where('id', $binding->installation_id)->lockForUpdate()->first();
            $binding = $installation === null ? null : DB::table('notification_delivery_bindings')->where('id', $registration)->where('installation_id', $installation->id)->lockForUpdate()->first();
            if ($binding === null || $installation === null || (int) $binding->binding_version !== $version
                || ! $canary->metadataBindingAllowed($manifest, $binding, $installation)) {
                ApiError::abort(403, 'NOTIFICATION_READBACK_BINDING_DENIED', 'Binding/family/installation đã đổi hoặc không thuộc TEST.');
            }
            if (DB::table('notification_delivery_test_receipts')->where('id', $requestKey)->exists()) {
                ApiError::abort(409, 'NOTIFICATION_READBACK_CHECK_ONLY', 'Key đã có yêu cầu; chỉ GET đối chiếu, không phát lại.');
            }
            $canary->assertUnspent($manifest, $binding);
            $preview = $this->preview($actorId, $warehouse, $document);
            $rate = 'notification-self:'.hash('sha256', $actorId);
            if (RateLimiter::tooManyAttempts($rate, 1)) {
                ApiError::abort(429, 'NOTIFICATION_SELF_TEST_RATE_LIMIT', 'Vui lòng chờ trước khi chuẩn bị TEST khác.');
            }
            RateLimiter::hit($rate, 60);
            $notice = app(NotificationService::class)->notify('system.notification.test', $preview['title'], self::BODY, [$actorId],
                sourceModule: 'notification', payload: ['warehouse_id' => $warehouse, 'test_readback_context' => [
                    'contract' => self::CONTRACT, 'owner_type' => 'stock_document', 'owner_id' => $document, 'warehouse_id' => $warehouse]],
                actorId: $actorId, dispatchKey: $canary->dispatchKey($manifest), deliveryRegistrationIds: [$registration], broadcastInApp: false);
            $recipient = $notice === null ? null : NotificationRecipient::where('notification_id', $notice->id)->where('user_id', $actorId)->first();
            $delivery = $recipient === null ? null : DB::table('notification_deliveries')->where('recipient_id', $recipient->id)->where('registration_id', $registration)->where('binding_version', $version)->first();
            if ($notice === null || $recipient === null || $delivery === null || SafePushReference::read($notice) === null) {
                ApiError::abort(503, 'NOTIFICATION_READBACK_SOURCE_UNAVAILABLE', 'Không tạo được đúng một metadata TEST có owner đã xác minh.');
            }
            DB::table('notification_delivery_test_receipts')->insert(['id' => $requestKey, 'user_id' => $actorId,
                'auth_session_id' => $manifest['auth_session_id'], 'registration_id' => $registration, 'binding_version' => $version, 'recipient_id' => $recipient->id, 'created_at' => now()->utc()->toISOString()]);

            return array_replace($preview, ['request_key' => $requestKey, 'notification_id' => $notice->id, 'recipient_id' => $recipient->id,
                'delivery_id' => $delivery->id, 'registration_id' => $registration, 'binding_version' => $version, 'state' => $delivery->state,
                'provider_attempts' => (int) $delivery->attempts, 'created_metadata_only' => true, 'will_enqueue' => true]);
        });
    }
}
