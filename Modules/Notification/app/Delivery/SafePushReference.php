<?php

namespace Modules\Notification\Delivery;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;
use Modules\Notification\Models\Notification;
use Modules\Warehouse\Support\WarrantyWarehouseScope;
use Throwable;

/** Private producer snapshot. No title parsing or legacy retrofitting. */
final class SafePushReference
{
    public const TABLE = 'notification_source_snapshots';

    public const COLUMN = 'push_reference_snapshot';

    public const CONTRACT = 'notification-safe-owner-reference-v1';

    private const FIELDS = ['contract', 'notification_id', 'event_key', 'source_module', 'subject_type',
        'subject_id', 'owner_type', 'owner_id', 'warehouse_id', 'kind', 'code', 'captured_at', 'capture_policy'];

    public static function readbackContext(Notification $notification): ?array
    {
        $payload = is_array($notification->payload) ? $notification->payload : [];
        $context = $payload['test_readback_context'] ?? null;
        if (config('notification_delivery.tier') !== 'dev-test' || $notification->event_key !== 'system.notification.test'
            || $notification->source_module !== 'notification' || $notification->subject_id !== null || $notification->subject_type !== null
            || ! is_array($context) || ($context['contract'] ?? null) !== ReadbackNotificationTest::CONTRACT
            || ($context['owner_type'] ?? null) !== 'stock_document' || ! Str::isUuid((string) ($context['owner_id'] ?? ''))
            || ($context['warehouse_id'] ?? null) !== ($payload['warehouse_id'] ?? null)
            || array_diff(array_keys($context), ['contract', 'owner_type', 'owner_id', 'warehouse_id']) !== []) {
            return null;
        }

        return $context;
    }

    public static function validCode(mixed $code, string $kind): bool
    {
        if (! is_string($code) || strlen($code) > 64) {
            return false;
        }
        $prefix = match ($kind) {
            'INBOUND' => 'PN', 'OUTBOUND' => 'PX', 'WARRANTY' => 'BH',
            'COMPONENT_ISSUE' => '(?:CID|XLK)', 'REVERSAL' => 'REV', default => null,
        };
        if ($prefix === null) {
            return false;
        }
        if (preg_match('/\A'.$prefix.'-(\d{14})'.($kind === 'REVERSAL' ? '-[A-Z0-9]{4,6}' : '').'\z/D', $code, $m)) {
            $date = DateTimeImmutable::createFromFormat('!YmdHis', $m[1], new DateTimeZone('Asia/Ho_Chi_Minh'));

            return $date !== false && $date->format('YmdHis') === $m[1];
        }
        if ($kind !== 'REVERSAL' && preg_match('/\A'.$prefix.'-(\d{8})-(\d{4,8})\z/D', $code, $m)) {
            $date = DateTimeImmutable::createFromFormat('!Ymd', $m[1], new DateTimeZone('Asia/Ho_Chi_Minh'));

            return (int) $m[2] > 0 && $date !== false && $date->format('Ymd') === $m[1];
        }

        return false;
    }

    /** Called only for a NEW notification, in its creation transaction. */
    public static function capture(Notification $notification): ?array
    {
        if (! $notification->exists || ! $notification->wasRecentlyCreated || DB::transactionLevel() < 1) {
            return null;
        }
        try {
            return DB::transaction(function () use ($notification): ?array {
                $payload = is_array($notification->payload) ? $notification->payload : [];
                $warehouse = $payload['warehouse_id'] ?? null;
                if (! is_string($warehouse) || ! Str::isUuid($warehouse)
                    || ($notification->source_module !== 'warehouse' && self::readbackContext($notification) === null)) {
                    return null;
                }
                $owner = self::owner($notification, $warehouse);
                if ($owner === null || ! self::validCode($owner['code'], $owner['kind'])) {
                    return null;
                }
                $snapshot = ['contract' => self::CONTRACT, 'notification_id' => (string) $notification->id,
                    'event_key' => $notification->event_key, 'source_module' => $notification->source_module,
                    'subject_type' => (string) $notification->subject_type, 'subject_id' => (string) $notification->subject_id,
                    'owner_type' => $owner['owner_type'] ?? (string) $notification->subject_type,
                    'owner_id' => $owner['owner_id'] ?? (string) $notification->subject_id,
                    'warehouse_id' => $warehouse, 'kind' => $owner['kind'], 'code' => $owner['code'],
                    'captured_at' => now('UTC')->toISOString(), 'capture_policy' => 'TYPED_OWNER_AT_NOTIFICATION_CREATION_NOT_BUSINESS_EVENT_TIME'];
                $key = (string) config('app.key');
                if ($key === '') {
                    return null;
                }
                $snapshot['signature'] = hash_hmac('sha256', self::encode($snapshot), $key);

                return $snapshot;
            });
        } catch (Throwable) {
            // Savepoint rollback keeps optional source failures out of the notification transaction.
            return null;
        }
    }

    public static function read(Notification $notification): ?array
    {
        try {
            if (! Schema::hasColumn(self::TABLE, self::COLUMN)) {
                return null;
            }
            $stored = DB::table(self::TABLE)->where('notification_id', $notification->id)->value(self::COLUMN);
            $snapshot = is_string($stored) ? json_decode($stored, true) : $stored;
            if (! is_array($snapshot) || count($snapshot) !== count(self::FIELDS) + 1
                || array_diff(array_keys($snapshot), [...self::FIELDS, 'signature']) !== []) {
                return null;
            }
            $unsigned = [];
            foreach (self::FIELDS as $field) {
                if (! is_string($snapshot[$field] ?? null)) {
                    return null;
                }
                $unsigned[$field] = $snapshot[$field];
            }
            $key = (string) config('app.key');
            if ($key === '' || ! is_string($snapshot['signature'] ?? null)
                || ! hash_equals(hash_hmac('sha256', self::encode($unsigned), $key), $snapshot['signature'])) {
                return null;
            }
            $payload = is_array($notification->payload) ? $notification->payload : [];
            foreach (['notification_id' => (string) $notification->id, 'event_key' => $notification->event_key,
                'source_module' => $notification->source_module, 'subject_type' => (string) $notification->subject_type,
                'subject_id' => (string) $notification->subject_id, 'warehouse_id' => $payload['warehouse_id'] ?? null,
                'contract' => self::CONTRACT] as $field => $value) {
                if ($snapshot[$field] !== $value) {
                    return null;
                }
            }
            $owner = self::owner($notification, $snapshot['warehouse_id']);
            if ($owner === null || $owner['kind'] !== $snapshot['kind'] || $owner['code'] !== $snapshot['code']
                || ($owner['owner_type'] ?? (string) $notification->subject_type) !== $snapshot['owner_type']
                || ($owner['owner_id'] ?? (string) $notification->subject_id) !== $snapshot['owner_id']
                || ! self::validCode($snapshot['code'], $snapshot['kind'])) {
                return null;
            }

            return $unsigned;
        } catch (Throwable) {
            return null;
        }
    }

    public static function permits(User $user, array $reference): bool
    {
        if ($user->status !== 'ACTIVE' || ! $user->canAccessWarehouse($reference['warehouse_id'])) {
            return false;
        }
        $permission = match ($reference['kind']) {
            'INBOUND' => 'inbound.view', 'OUTBOUND' => 'outbound.view', 'WARRANTY' => 'warranty.view',
            'REVERSAL' => 'inventory.view', 'COMPONENT_ISSUE' => 'warranty.component_issue', default => null,
        };
        if ($permission === null || ! $user->hasPermission($permission)
            || ($reference['source_module'] === 'notification' && ! $user->hasPermission('documents.read'))) {
            return false;
        }
        $warehouse = DB::table('warehouses')->where('id', $reference['warehouse_id'])->where('status', 'ACTIVE')->first();
        if ($warehouse === null) {
            return false;
        }
        foreach (['tenant_id', 'org_id', 'organization_id'] as $field) {
            $actor = $user->getAttribute($field);
            $owner = $warehouse->{$field} ?? null;
            if (($actor !== null || $owner !== null) && (! is_string($actor) || $actor === '' || $actor !== $owner)) {
                return false;
            }
        }

        return true;
    }

    private static function owner(Notification $notification, string $warehouse): ?array
    {
        $readback = self::readbackContext($notification);
        if ($readback !== null) {
            $row = DB::table('stock_documents')->where('id', $readback['owner_id'])->where('doc_type', 'issue')
                ->where('src_warehouse_id', $warehouse)->whereNull('deleted_at')->first(['doc_no']);

            return $row === null ? null : ['kind' => 'OUTBOUND', 'code' => $row->doc_no,
                'owner_type' => 'stock_document', 'owner_id' => $readback['owner_id']];
        }
        if ($notification->source_module !== 'warehouse' || ! Str::isUuid((string) $notification->subject_id)) {
            return null;
        }
        $event = (string) $notification->event_key;
        $payload = is_array($notification->payload) ? $notification->payload : [];
        if ($notification->subject_type === 'stock_document' && (str_starts_with($event, 'inbound.') || str_starts_with($event, 'outbound.'))) {
            if (($payload['document_id'] ?? null) !== (string) $notification->subject_id) {
                return null;
            }
            $inbound = str_starts_with($event, 'inbound.');
            $row = DB::table('stock_documents')->where('id', $notification->subject_id)->where('doc_type', $inbound ? 'receipt' : 'issue')
                ->where($inbound ? 'dst_warehouse_id' : 'src_warehouse_id', $warehouse)->whereNull('deleted_at')->first(['doc_no']);

            return $row === null ? null : ['kind' => $inbound ? 'INBOUND' : 'OUTBOUND', 'code' => $row->doc_no];
        }
        if ($notification->subject_type === 'warranty_case' && str_starts_with($event, 'warranty.')) {
            if (($payload['case_id'] ?? null) !== (string) $notification->subject_id) {
                return null;
            }
            $owners = DB::table(WarrantyWarehouseScope::TABLE)->where('warranty_case_id', $notification->subject_id)->pluck('warehouse_id')->unique();
            if ($owners->count() !== 1 || (string) $owners->first() !== $warehouse) {
                return null;
            }
            $row = DB::table('warranty_case')->where('warranty_case_id', $notification->subject_id)->first(['warranty_case_code']);

            return $row === null ? null : ['kind' => 'WARRANTY', 'code' => $row->warranty_case_code];
        }
        if ($notification->subject_type === 'reversal_document' && str_starts_with($event, 'reversal.')) {
            if (($payload['reversal_id'] ?? null) !== (string) $notification->subject_id) {
                return null;
            }
            $row = DB::table('reversal_documents')->where('id', $notification->subject_id)->where('warehouse_id', $warehouse)->first(['reversal_no']);

            return $row === null ? null : ['kind' => 'REVERSAL', 'code' => $row->reversal_no];
        }

        // No component notification producer is registered; a CID-looking string is insufficient.
        return null;
    }

    private static function encode(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
