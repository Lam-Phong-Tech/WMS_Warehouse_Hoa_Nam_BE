<?php

namespace Modules\Warehouse\Support;

use App\Support\ApiError;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Warehouse\Http\Controllers\LookupScanSessionController;

/** Exact new writer receipts only. Never enrich old sessions from current master data. */
final class P23LookupEvidence
{
    public const REVISION = 'p23-session-evidence-r3';

    public static function safeName(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' && mb_strlen($value) <= 200
            && ! preg_match('/token|password|secret|bearer|authorization|cookie|^eyJ/i', $value)
            && preg_match("/\\A[\\p{L}\\p{M}\\p{N} .'_-]+\\z/uD", $value) ? $value : null;
    }

    public function load(array $scope, array $batches, array $events): array
    {
        if (($scope['p23_revision'] ?? null) !== self::REVISION) {
            return [];
        }
        $lookup = array_filter($batches, fn ($b) => $b->source_type === 'LOOKUP');
        if ($lookup === []) {
            return [];
        }
        if (! Schema::hasTable(LookupScanSessionController::TABLE)) {
            ApiError::abort(503, 'P23_LOOKUP_SOURCE_UNAVAILABLE', 'Nguồn snapshot tra cứu chưa sẵn sàng.');
        }
        $query = DB::table(LookupScanSessionController::TABLE.' as r')
            ->whereIn('r.session_id', array_keys($lookup))->where('r.warehouse_id', $scope['warehouse_id'])->where('r.state', 'SUCCEEDED');
        P09WarrantyScope::isolate($query, LookupScanSessionController::TABLE, 'r', $scope);
        $receipts = $query->get()->keyBy('session_id');
        $result = [];
        foreach ($lookup as $id => $batch) {
            $receipt = $receipts[$id] ?? null;
            if ($receipt === null) {
                // A legacy LOOKUP label alone never establishes new writer evidence.
                continue;
            }
            $ownedEvents = array_values(array_filter($events, fn ($event) => $event->owner_id === $id));
            $event = $ownedEvents[0] ?? null;
            if ($receipt === null || count($ownedEvents) !== 1 || $event->source_table !== 'scan_record_events'
                || $receipt->event_id !== $event->event_id || $batch->created_by !== $receipt->actor_id
                || $batch->source_id !== null || $event->status !== 'RESOLVED'
                || $event->evidence->resolved_object_type !== $receipt->target_type
                || $event->evidence->resolved_object_id !== $receipt->target_id
                || $event->evidence->physical_code_id !== $receipt->physical_code_id) {
                ApiError::abort(503, 'P23_LOOKUP_EVIDENCE_MISMATCH', 'Liên kết phiên, receipt và sự kiện tra cứu chưa khớp.');
            }
            $snapshot = json_decode($receipt->target_snapshot ?? '', true);
            $targetUrl = '/api/v1/mini-app/catalog/'.($receipt->target_type === 'ITEM' ? 'items/' : 'skus/').$receipt->target_id;
            if (! in_array($receipt->target_type, ['SKU', 'ITEM'], true) || ! is_array($snapshot) || ($snapshot['id'] ?? null) !== $receipt->target_id
                || ($snapshot['kind'] ?? null) !== $receipt->target_type || ($snapshot['skuId'] ?? null) !== $receipt->sku_id
                || ($snapshot['warehouseId'] ?? null) !== $scope['warehouse_id']
                || ($snapshot['readTarget']['method'] ?? null) !== 'GET' || ($snapshot['readTarget']['url'] ?? null) !== $targetUrl
                || ($snapshot['readTarget']['requiredQuery']['warehouse_id'] ?? null) !== $scope['warehouse_id']) {
                ApiError::abort(503, 'P23_LOOKUP_EVIDENCE_MISMATCH', 'Snapshot không khớp identity đã lưu.');
            }
            $receipt->snapshot = $snapshot;
            $result[$event->event_id] = $receipt;
        }

        return $result;
    }

    public function event(array $scope, object $receipt, array $data): array
    {
        $table = LookupScanSessionController::TABLE;
        $canTarget = $scope['p23_rights']['catalogSku'] && ($receipt->target_type !== 'ITEM' || $scope['p23_rights']['catalogItem']);
        $raw = $receipt->raw_code;
        $safeCode = is_string($raw) && strlen($raw) <= 512
            && ! preg_match('/token|password|secret|bearer|authorization|cookie|^eyJ/i', trim($raw))
            && preg_match('/\A(?:HN1\|SKU=[A-Z0-9._-]+\|ITEM=[A-Z0-9._-]+(?:\|SER=[A-Z0-9._-]+)?|[A-Z0-9][A-Z0-9._-]{1,149})\z/iD', trim($raw));
        $codePermission = $canTarget && $scope['p23_rights']['codes'];
        $canCode = $codePermission && $safeCode;
        $canName = $scope['p23_rights']['names'];
        $name = $canName ? self::safeName($receipt->actor_name_snapshot) : null;
        $nameStatus = ! $canName ? 'REDACTED_PERMISSION' : ($name === null ? 'NOT_RECORDED' : 'PERSISTED_EVENT_SNAPSHOT');
        $actor = ['userId' => $receipt->actor_id, 'displayName' => $name,
            'source' => $table.'.actor_id', 'role' => 'EVENT_ACTOR_NOT_BATCH_CREATOR',
            'displayNameStatus' => $nameStatus, 'identityProof' => 'AUTHENTICATED_LOOKUP_SUBMITTER_NOT_HARDWARE_ATTESTATION',
            'fieldSources' => ['userId' => P23SessionV4::field($receipt->actor_id, $table.'.actor_id'),
                'displayName' => P23SessionV4::field($name, $table.'.actor_name_snapshot', $nameStatus)]];
        $data['actor'] = $actor;
        $data['actorId'] = $receipt->actor_id;
        $data['displayName'] = $name;
        $data['createdAt'] = self::utc($receipt->recorded_at);
        $data['occurredAt'] = $data['createdAt'];
        $data['scannedAt'] = self::utc($receipt->device_decoded_at);
        $data['time'] = $data['createdAt'];
        $data['timePolicy'] = 'SERVER_RECORDED_LOOKUP_OBSERVATION_NOT_ORIGINAL_PHYSICAL_SCAN_TIME';
        $data['eventType'] = 'LOOKUP_RECORDED';
        $data['displayCode'] = $canCode ? $receipt->raw_code : null;
        $data['codeType'] = $receipt->code_type;
        $data['quantity'] = null;
        $data['inputMethod'] = $receipt->input_method;
        $data['inputMethodStatus'] = 'CLIENT_REPORTED_INPUT_METHOD';
        $data['deviceTiming'] = ['startedAt' => self::utc($receipt->device_started_at),
            'decodedAt' => self::utc($receipt->device_decoded_at), 'endedAt' => self::utc($receipt->device_ended_at),
            'status' => 'CLIENT_REPORTED_NOT_SERVER_ATTESTED'];
        $data['targetSnapshot'] = $canTarget ? $receipt->snapshot : null;
        if ($canTarget && ! $canCode) {
            $data['targetSnapshot']['serial'] = null;
            $data['targetSnapshot']['itemCode'] = null;
        }
        $data['targetSnapshotStatus'] = $canTarget ? 'SERVER_RESOLVED_FROZEN_AT_LOOKUP' : 'REDACTED_PERMISSION';
        $data['resolvedReference'] = $canTarget ? ['kind' => $receipt->target_type, 'id' => $receipt->target_id,
            'skuId' => $receipt->sku_id, 'warehouseId' => $receipt->warehouse_id,
            'readTarget' => $receipt->snapshot['readTarget'], 'source' => $table.'.target_snapshot'] : null;
        $data['serial'] = $canCode ? ($receipt->snapshot['serial'] ?? null) : null;
        $data['sku'] = $canTarget ? ['id' => $receipt->sku_id, 'code' => $receipt->snapshot['skuCode'],
            'name' => $receipt->snapshot['skuName'], 'unit' => $receipt->snapshot['unit']] : null;
        foreach (['actor' => 'actor_id', 'createdAt' => 'recorded_at', 'occurredAt' => 'recorded_at',
            'scannedAt' => 'device_decoded_at', 'displayCode' => 'raw_code', 'codeType' => 'code_type',
            'serial' => 'target_snapshot', 'sku' => 'target_snapshot', 'resolvedReference' => 'target_snapshot'] as $field => $column) {
            $data['fieldSources'][$field] = P23SessionV4::field($data[$field], $table.'.'.$column);
        }
        $data['fieldSources']['occurredAt']['semanticRole'] = 'SERVER_RECORDED_LOOKUP_OBSERVATION';
        $data['fieldSources']['scannedAt']['status'] = 'CLIENT_REPORTED_NOT_SERVER_ATTESTED';
        $data['fieldSources']['scannedAt']['semanticRole'] = 'DEVICE_DECODED_AT_NOT_SERVER_CLOCK';
        $data['fieldSources']['displayCode']['status'] = ! $codePermission ? 'REDACTED_PERMISSION'
            : ($safeCode ? 'SAFE_PERSISTED_IDENTIFIER' : 'REDACTED_UNVERIFIED_OR_SENSITIVE_FORMAT');
        $data['fieldSources']['codeType']['status'] = $receipt->code_type === null ? 'NOT_RECORDED' : 'CLIENT_REPORTED_CODE_TYPE';
        foreach (['sku', 'resolvedReference'] as $field) {
            $data['fieldSources'][$field]['status'] = $canTarget ? 'SERVER_RESOLVED_FROZEN_AT_LOOKUP' : 'REDACTED_PERMISSION';
        }
        $data['fieldSources']['serial']['status'] = ! $canCode ? 'REDACTED_PERMISSION' : ($data['serial'] === null ? 'NOT_APPLICABLE_SKU_LOOKUP' : 'SERVER_RESOLVED_FROZEN_AT_LOOKUP');
        $data['fieldSources']['quantity'] = P23SessionV4::field(null, null, 'NOT_APPLICABLE_LOOKUP_NO_STOCK');
        $data['fieldSources']['status'] = P23SessionV4::field('RESOLVED', $table.'.state', 'LOOKUP_RESOLVED_NOT_ACCEPTED');
        $data['fieldSources']['eventType'] = P23SessionV4::field('LOOKUP_RECORDED', $table.'.state', 'WRITER_LOOKUP_OPERATION');

        return $data;
    }

    public function batch(array $data, object $receipt, array $events): array
    {
        $table = LookupScanSessionController::TABLE;
        $data['batchNo'] = $receipt->batch_no;
        $data['batchNoStatus'] = 'SOURCE_VALUE';
        $data['createdAt'] = self::utc($receipt->recorded_at);
        $data['createdAtSource'] = $table.'.recorded_at';
        $data['startedAt'] = self::utc($receipt->device_started_at);
        $data['endedAt'] = self::utc($receipt->device_ended_at);
        $data['status'] = 'COMPLETED';
        $data['statusStatus'] = 'SOURCE_VALUE';
        $data['timePolicy'] = 'DEVICE_REPORTED_LOOKUP_WINDOW_SERVER_RECORDED_AT_SEPARATE';
        $data['session'] = ['start' => ['value' => $data['startedAt'], 'status' => 'CLIENT_REPORTED_NOT_SERVER_ATTESTED'],
            'end' => ['value' => $data['endedAt'], 'status' => 'CLIENT_REPORTED_NOT_SERVER_ATTESTED'],
            'status' => ['value' => 'COMPLETED', 'status' => 'SERVER_COMMITTED_LOOKUP_OBSERVATION_NOT_DOCUMENT_STATUS'], 'source' => $table];
        foreach (['batchNo' => 'batch_no', 'createdAt' => 'recorded_at', 'startedAt' => 'device_started_at', 'endedAt' => 'device_ended_at', 'status' => 'state'] as $field => $column) {
            $data['fieldSources'][$field] = P23SessionV4::field($data[$field], $table.'.'.$column);
        }
        foreach (['startedAt', 'endedAt'] as $field) {
            $data['fieldSources'][$field]['status'] = 'CLIENT_REPORTED_NOT_SERVER_ATTESTED';
        }
        $data['fieldSources']['status']['status'] = 'SERVER_COMMITTED_LOOKUP_OBSERVATION_NOT_DOCUMENT_STATUS';
        $data['summary']['verifiedValidCodes'] = ['value' => null, 'status' => 'NOT_APPLICABLE_LOOKUP_NOT_ADMISSION',
            'unit' => 'UNIQUE_CODE', 'source' => 'LOOKUP_RESOLVED_NOT_ACCEPTED'];
        $data['summary']['resolvedLookupCodes'] = ['value' => 1, 'status' => 'VERIFIED_SERVER_LOOKUP_RESOLUTION',
            'unit' => 'LOOKUP_OBSERVATION', 'source' => $table.'.state'];
        $data['summary']['issuedComponentQuantity']['status'] = 'NOT_APPLICABLE_LOOKUP_NO_STOCK';
        $data['scanActivity']['firstScannedAt'] = self::utc($receipt->device_decoded_at);
        $data['scanActivity']['lastScannedAt'] = self::utc($receipt->device_decoded_at);
        $data['scanActivity']['physicalScanRangeStatus'] = 'CLIENT_REPORTED_NOT_SERVER_ATTESTED';
        $data['scanActivity']['recordedSourceTimestampRange'] = ['first' => self::utc($receipt->device_decoded_at),
            'last' => self::utc($receipt->device_decoded_at), 'source' => $table.'.device_decoded_at'];
        $data['scanActivity']['policy'] = 'CLIENT_REPORTED_LOOKUP_DECODE_TIME_NOT_HARDWARE_ATTESTATION';
        $data['relatedDocumentsStatus'] = 'NOT_APPLICABLE_LOOKUP_NO_BUSINESS_DOCUMENT';
        $data['businessLinksStatus'] = $data['relatedDocumentsStatus'];
        $data['primaryDocumentStatus'] = $data['relatedDocumentsStatus'];
        $data['lookupObservation'] = ['recordedAt' => self::utc($receipt->recorded_at),
            'inputMethod' => $receipt->input_method, 'source' => $table, 'version' => 1,
            'actorProof' => 'AUTHENTICATED_LOOKUP_SUBMITTER_NOT_HARDWARE_ATTESTATION', 'stockEffect' => 'NONE'];
        $data['latestEvent'] = $events[0] ?? null;

        return $data;
    }

    private static function utc(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value, 'UTC')->utc()->toISOString();
    }
}
