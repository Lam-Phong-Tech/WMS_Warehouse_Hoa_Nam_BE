<?php

namespace Modules\Warehouse\Support;

use App\Support\ApiError;
use App\Support\DocumentTimestamp;
use App\Support\ExplicitReadFields;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;
use Modules\Warehouse\Services\ProductQrPayloadParser;

/** Explicit read representation. No writes, current-person/code lookups, or receipts. */
final class P23SessionV4
{
    public const HEADER = 'X-Scan-Session-Contract';

    public const CONTRACT = 'mini-app-p23-read-v4';

    public const REVISION = 'p23-session-evidence-r2';

    public const REVISION_HEADER = 'X-Scan-Session-Revision';

    private const MAX_EVENTS = 20000;

    private array $projectedEvents = [];

    private array $columns = [];

    public static function requested(Request $request): bool
    {
        $value = $request->header(self::HEADER);
        if ($value !== null && ! in_array($value, [self::CONTRACT, P23ScanSessionPolicy::CONTRACT], true)) {
            ApiError::abort(422, 'P23_CONTRACT_UNSUPPORTED', 'Contract phiên quét chưa được hỗ trợ.');
        }
        if ($value === self::CONTRACT && $request->hasHeader(ExplicitReadFields::HEADER)) {
            ApiError::abort(422, 'P23_REPRESENTATION_CONFLICT', 'V4 giữ null và fieldSources; không ghép biểu diễn bỏ trường null.');
        }
        $revision = $request->header(self::REVISION_HEADER);
        if ($revision !== null && ($value !== self::CONTRACT || ! in_array($revision, [self::REVISION, P23LookupEvidence::REVISION], true))) {
            ApiError::abort(422, 'P23_REVISION_UNSUPPORTED', 'Revision phiên quét chưa được hỗ trợ trong contract này.');
        }

        return $value === self::CONTRACT;
    }

    public static function scope(array $scope, Request $request): array
    {
        $actor = User::whereKey($scope['actor_id'])->first();
        $scope['p23_contract'] = self::CONTRACT;
        $scope['p23_revision'] = $request->header(self::REVISION_HEADER, self::REVISION);
        $scope['p23_rights'] = [
            'codes' => $actor !== null && $actor->hasPermission('inventory.trace'),
            'names' => $actor !== null && $actor->hasPermission('iam.user.view'),
            'catalogSku' => $actor !== null && $actor->hasPermission('sku.view'),
            'catalogItem' => $actor !== null && $actor->hasPermission('item_instance.view'),
            'components' => $actor !== null && $actor->hasPermission('warranty.component_issue') && $scope['rights']['WARRANTY'] && $scope['documentsRead'],
        ];

        return $scope;
    }

    public static function field(mixed $value, ?string $source, ?string $status = null): array
    {
        return ['status' => $status ?? ($value === null ? 'NOT_RECORDED' : 'RECORDED'), 'source' => $source];
    }

    public function batches(array $scope, array $rows, string $asOf, array $sources): array
    {
        $this->projectedEvents = [];
        $ids = array_map(fn ($r) => $r->session_id, $rows);
        if ($ids === []) {
            return [];
        }
        $batches = collect($rows)->keyBy('session_id')->all();
        $events = $this->events($scope, $ids, $asOf);
        $lookupEvidence = app(P23LookupEvidence::class)->load($scope, $batches, $events);
        $relations = app(P23SessionRelations::class)->resolve($scope, $batches, $events);
        $recorderNames = $this->recorderNames($scope, $relations);
        $this->physicalReferences($scope, $events);
        $complete = ! in_array('UNAVAILABLE', array_column($sources, 'eventStatus'), true);
        $warehouse = DB::table('warehouses')->where('id', $scope['warehouse_id'])->first(['id', 'code', 'name']);
        $result = [];
        foreach ($rows as $row) {
            $batchEvents = array_values(array_filter($events, fn ($e) => $e->owner_id === $row->session_id));
            $statuses = [];
            $safe = [];
            $valid = [];
            $unknownIdentity = false;
            $acceptanceUnavailable = null;
            $links = [];
            $scanners = [];
            $recorders = [];
            $issued = [];
            $issueStatus = 'NOT_APPLICABLE';
            foreach ($batchEvents as $event) {
                $event->lookupEvidence = $lookupEvidence[$event->event_id] ?? null;
                $statuses[$event->status ?? 'UNKNOWN'] = ($statuses[$event->status ?? 'UNKNOWN'] ?? 0) + 1;
                $relation = $relations[$event->event_id] ?? [];
                $verified = $event->status === 'ACCEPTED' || ($event->status === 'VALID' && isset($relation['link'], $relation['eventQuantity']));
                if ($event->status === 'VALID' && ! $verified) {
                    $acceptanceUnavailable = $relation['relationStatus'] ?? 'NOT_ESTABLISHED';
                }
                if ($verified) {
                    $raw = $event->evidence->raw_code ?? null;
                    $target = $event->evidence->resolved_object_id ?? null;
                    $targetType = $event->evidence->resolved_object_type ?? null;
                    $physicalType = match ($targetType) {
                        'ITEM', 'ITEM_INSTANCE' => 'ITEM', 'BOX', 'CONTAINER' => 'CONTAINER', default => null,
                    };
                    $identity = isset($relation['physicalTarget']) ? $relation['physicalTarget']['type'].':'.$relation['physicalTarget']['id']
                        : ($physicalType !== null && is_string($target) && Str::isUuid($target)
                        ? $physicalType.':'.$target
                        : (! empty($event->code_id) ? 'physical:'.$event->code_id
                            : (is_string($raw) && trim($raw) !== '' ? 'raw:'.hash('sha256', trim($raw)) : null)));
                    if ($identity === null) {
                        $unknownIdentity = true;
                    } else {
                        $valid[$identity] = true;
                    }
                }
                $projected = $this->event($scope, $event, $relation, $verified, $recorderNames);
                $safe[] = $projected;
                $this->projectedEvents[$event->event_id] = $projected;
                $actor = $projected['actor'];
                if ($projected['recorderReference'] !== null) {
                    $ref = $projected['recorderReference'];
                    $recorders[$ref['source'].':'.$ref['userId']] = $ref;
                }
                if ($actor['userId'] !== null) {
                    $key = $actor['userId'];
                    if (isset($scanners[$key]) && $scanners[$key]['displayName'] !== $actor['displayName']) {
                        $actor['displayName'] = null;
                        $actor['displayNameStatus'] = 'MULTIPLE_PERSISTED_NAMES';
                        $actor['fieldSources']['displayName']['status'] = 'MULTIPLE_PERSISTED_NAMES';
                    }
                    $scanners[$key] = $actor;
                }
                if (isset($relation['link'])) {
                    foreach ([$relation['link'], ...($relation['additionalLinks'] ?? [])] as $link) {
                        $links[$link['kind'].':'.$link['id']] = $link;
                    }
                }
                if ($row->source_type === 'COMPONENT_ISSUE_DOCUMENT') {
                    $issueStatus = $relation['issuedStatus'] ?? 'NOT_ESTABLISHED';
                    if ($issueStatus === 'VERIFIED_POSTED_LEDGER') {
                        $issued[$relation['evidenceId']] = $relation['issuedQuantity'];
                    }
                }
            }
            $summary = [
                'verifiedValidCodes' => $this->metric($complete && ! $unknownIdentity && $acceptanceUnavailable === null ? count($valid) : null,
                    ! $complete ? 'PARTIAL_SOURCE' : ($unknownIdentity ? 'IDENTITY_NOT_RECORDED' : ($acceptanceUnavailable ?? 'VERIFIED_PERSISTED_RESULTS')), 'UNIQUE_CODE', 'ACCEPTED_OR_VALID_WITH_VERIFIED_OWNER_RELATION'),
                'explicitRejectedAttempts' => $this->metric($complete ? ($statuses['REJECTED'] ?? 0) : null, $complete ? 'RECORDED_RESULTS' : 'PARTIAL_SOURCE', 'ATTEMPT', 'EXACT_REJECTED_RESULT_ONLY'),
                'duplicateAttempts' => $this->metric($complete ? ($statuses['DUPLICATE'] ?? 0) : null, $complete ? 'RECORDED_RESULTS' : 'PARTIAL_SOURCE', 'ATTEMPT', 'EXACT_DUPLICATE_RESULT_ONLY'),
                'issuedComponentQuantity' => $this->metric(null, $row->source_type !== 'COMPONENT_ISSUE_DOCUMENT' ? 'NOT_APPLICABLE'
                    : ($scope['p23_rights']['components'] ? $issueStatus : 'REDACTED_PERMISSION'), 'COMPONENT_UNIT', 'POSTED_ITEMS_MATCH_NEGATIVE_OWNER_LEDGER'),
                'scope' => 'WHOLE_SESSION_AT_ASOF_NOT_PAGE_OR_EVENT_FILTER', 'asOf' => $asOf,
                'resolvedIsAccepted' => false, 'otherIsRejected' => false,
            ];
            if (! $complete) {
                $summary['issuedComponentQuantity']['status'] = 'PARTIAL_SOURCE';
            }
            if ($scope['p23_rights']['components'] && $row->source_type === 'COMPONENT_ISSUE_DOCUMENT' && $complete && $batchEvents !== []) {
                $states = array_map(fn ($e) => $relations[$e->event_id]['issuedStatus'] ?? 'NOT_ESTABLISHED', $batchEvents);
                $validStates = array_filter($states, fn ($s) => $s !== 'NOT_APPLICABLE');
                if ($issued !== [] && count(array_filter($validStates, fn ($s) => $s !== 'VERIFIED_POSTED_LEDGER')) === 0) {
                    $total = $this->issuedTotal(array_values($issued));
                    $summary['issuedComponentQuantity'] = $this->metric($total, $total === null ? 'SOURCE_QUANTITY_UNSAFE' : 'VERIFIED_POSTED_LEDGER', 'COMPONENT_UNIT', 'POSTED_ITEMS_MATCH_NEGATIVE_OWNER_LEDGER');
                } else {
                    $failures = array_values(array_filter($validStates, fn ($s) => $s !== 'VERIFIED_POSTED_LEDGER'));
                    $summary['issuedComponentQuantity']['status'] = $failures[0] ?? 'NOT_ESTABLISHED';
                }
            }
            $data = app(P23ScanSessionReadModel::class)->serialize($row);
            $data['contract'] = self::CONTRACT;
            $data['revision'] = $scope['p23_revision'];
            $data['warehouse'] = ['warehouseId' => $row->warehouse_id, 'code' => $warehouse?->code, 'name' => $warehouse?->name,
                'nameStatus' => $warehouse === null ? 'SOURCE_UNAVAILABLE' : 'CURRENT_DIRECTORY_NOT_HISTORICAL_SNAPSHOT', 'source' => 'warehouses'];
            $data['counts'] = P23ScanSessionPolicy::counts($complete ? $statuses : null);
            $data['summary'] = $summary;
            $data['businessLinks'] = array_values($links);
            $data['relatedDocuments'] = array_values($links);
            $relationStatuses = array_map(fn ($e) => $relations[$e->event_id]['relationStatus'] ?? 'NOT_ESTABLISHED', $batchEvents);
            $unavailable = in_array('SOURCE_UNAVAILABLE', $relationStatuses, true);
            $redacted = in_array('REDACTED_PERMISSION', $relationStatuses, true);
            $data['relatedDocumentsStatus'] = ! $complete ? 'PARTIAL_SOURCE' : ($unavailable ? 'SOURCE_UNAVAILABLE' : ($links === [] ? ($redacted ? 'REDACTED_PERMISSION' : 'NOT_ESTABLISHED') : 'VERIFIED_OWNER_RELATION'));
            $data['businessLinksStatus'] = $data['relatedDocumentsStatus'];
            $documents = array_values(array_filter($links, fn ($link) => $link['kind'] !== 'WARRANTY'));
            $data['primaryDocument'] = count($documents) === 1 ? $documents[0] : (count($links) === 1 ? array_values($links)[0] : null);
            if (! $complete) {
                $data['primaryDocument'] = null;
            }
            $data['primaryDocumentStatus'] = $data['primaryDocument'] !== null ? 'VERIFIED_OWNER_RELATION'
                : ($links === [] ? $data['relatedDocumentsStatus'] : 'MULTIPLE_VERIFIED_RELATED_RECORDS');
            ksort($scanners);
            $data['scanners'] = $scanners === [] ? null : array_values($scanners);
            ksort($recorders);
            $data['recorders'] = $recorders === [] ? null : array_values($recorders);
            $data['recordersStatus'] = ! $complete ? 'PARTIAL_SOURCE' : ($unavailable ? 'SOURCE_UNAVAILABLE'
                : ($redacted ? 'REDACTED_PERMISSION' : ($recorders === [] ? 'NOT_RECORDED' : 'VERIFIED_SOURCE_DOCUMENT_RECORDERS_NOT_SCANNERS')));
            $data['scannersStatus'] = ! $complete ? 'PARTIAL_SOURCE' : ($scanners === [] ? 'NOT_RECORDED' : 'PERSISTED_EVENT_ACTORS');
            $data['actor']['displayName'] = null;
            $data['actor']['displayNameStatus'] = 'NOT_PERSISTED_AS_HISTORY_SNAPSHOT';
            $unknownTime = count(array_filter($safe, fn ($e) => $e['createdAt'] === null)) > 0;
            $data['latestEvent'] = $complete && ! $unknownTime ? ($safe[0] ?? null) : null;
            $data['latestEventStatus'] = ! $complete ? 'PARTIAL_SOURCE'
                : ($unknownTime ? 'CHRONOLOGY_NOT_ESTABLISHED' : ($safe === [] ? 'NO_RETAINED_EVENTS' : 'AVAILABLE_RETAINED_EVENTS'));
            $scanTimes = array_values(array_filter(array_column($safe, 'scannedAt')));
            sort($scanTimes);
            $allScanTimes = $safe !== [] && count($scanTimes) === count($safe);
            $data['scanActivity'] = ['eventCount' => $complete ? count($safe) : null,
                'firstScannedAt' => null, 'lastScannedAt' => null,
                'status' => ! $complete ? 'PARTIAL_SOURCE' : ($safe === [] ? 'NO_RECORDED_SCANS' : 'RECORDED_SCAN_EVENTS'),
                'timestampCoverage' => ! $complete ? 'PARTIAL_SOURCE' : ($allScanTimes ? 'COMPLETE_RECORDED_SCANNED_AT' : 'MISSING_OR_PARTIAL_SCANNED_AT'),
                'physicalScanRangeStatus' => 'NOT_ESTABLISHED_BY_LEGACY_PRODUCER',
                'recordedSourceTimestampRange' => ['first' => $complete && $allScanTimes ? $scanTimes[0] : null,
                    'last' => $complete && $allScanTimes ? $scanTimes[count($scanTimes) - 1] : null,
                    'source' => 'EVENT_SCANNED_AT_COLUMN_NOT_ORIGINAL_CLIENT_SCAN_TIME'],
                'policy' => 'RECORDED_SCANNED_AT_MAY_BE_TRANSACTION_DEFAULT_NOT_FORMAL_START_END_OR_PHYSICAL_SCAN_TIME'];
            $data['fieldSources'] = [];
            foreach (['batchNo' => 'batch_no', 'createdAt' => 'created_at', 'startedAt' => 'started_at', 'endedAt' => 'ended_at', 'status' => 'status'] as $field => $column) {
                $data['fieldSources'][$field] = self::field($data[$field], $row->source_table.'.'.$column);
                $data['fieldSources'][$field]['availabilityReason'] = ! ($sources[$row->source_table]['fields'][$column] ?? false)
                    ? 'COLUMN_NOT_PRESENT' : ($data[$field] === null ? 'VALUE_NULL' : 'PERSISTED_VALUE');
            }
            $data['fieldSources']['scanners'] = self::field($data['scanners'], 'PERSISTED_EVENT_ACTOR_ID_ONLY_NO_RECORDER_OR_AUDIT_FALLBACK', $data['scannersStatus']);
            $data['fieldSources']['recorders'] = self::field($data['recorders'], 'VERIFIED_OWNER_SCAN_EVIDENCE_RECORDER', $data['recordersStatus']);
            $data['fieldSources']['scanActivity'] = self::field($data['scanActivity'], 'SCOPED_RETAINED_EVENTS_AND_SCANNED_AT_ONLY', $data['scanActivity']['status']);
            $data['fieldSources']['primaryDocument'] = self::field($data['primaryDocument'], 'EVENT_OWNER_FK_LINE_DOCUMENT_WAREHOUSE', $data['primaryDocumentStatus']);
            $lookup = $batchEvents === [] ? null : ($lookupEvidence[$batchEvents[0]->event_id] ?? null);
            if ($lookup !== null) {
                $data = app(P23LookupEvidence::class)->batch($data, $lookup, $safe);
            }
            $result[$row->session_id] = $data;
        }

        return $result;
    }

    public function detail(array $scope, string $id, array $pageEvents, string $asOf): array
    {
        [$q, $sources] = app(P23ScanSessionReadModel::class)->build($scope);
        $row = $q->where('session_id', $id)->first();
        if ($row === null) {
            ApiError::abort(404, 'RESOURCE_NOT_FOUND', 'Không tìm thấy phiên quét trong kho.');
        }
        $batch = $this->batches($scope, [$row], $asOf, $sources)[$id];
        $events = [];
        foreach ($pageEvents as $event) {
            if (! isset($this->projectedEvents[$event['eventId']])) {
                ApiError::abort(503, 'P23_EVENT_PROJECTION_MISMATCH', 'Sự kiện không khớp snapshot phân trang.');
            }
            $events[] = $this->projectedEvents[$event['eventId']];
        }

        return ['contract' => self::CONTRACT, 'revision' => $scope['p23_revision'], 'batch' => $batch,
            'counts' => $batch['counts'], 'summary' => $batch['summary'], 'events' => $events,
            'relatedDocuments' => $batch['relatedDocuments'], 'batchSources' => $sources,
            'eventProjectionStatus' => 'PERSISTED_EVIDENCE_WITH_PRIVACY_V4', 'retentionStatus' => 'NOT_PUBLISHED',
            'versionStatus' => 'NO_PERSISTED_BATCH_VERSION', 'isConfirmationReceipt' => false];
    }

    private function events(array $scope, array $ids, string $asOf): array
    {
        [$q] = app(P08HistoryReadModel::class)->build($scope, 'SCAN');
        $events = $q->whereIn('owner_id', $ids)->where(fn (Builder $q) => $q->whereNull('event_time')->orWhere('event_time', '<=', HistoryTimestamp::key($asOf)))
            ->orderByDesc('sort_time')->orderByDesc('activity_id')->limit(self::MAX_EVENTS + 1)->get();
        if ($events->count() > self::MAX_EVENTS) {
            ApiError::abort(503, 'P23_VERIFICATION_LIMIT', 'Giảm số phiên mỗi trang; không trả tổng hoặc nguồn chưa xác minh.');
        }
        foreach (['scan_events' => 'id', 'scan_record_events' => 'scan_event_id'] as $table => $key) {
            $selected = $events->where('source_table', $table);
            if ($selected->isEmpty()) {
                continue;
            }
            $query = DB::table($table.' as e')->whereIn('e.'.$key, $selected->pluck('event_id'));
            P09WarrantyScope::isolate($query, $table, 'e', $scope);
            $select = ['e.'.$key, 'e.scan_batch_id'];
            foreach (['raw_code', 'physical_code_id', 'resolved_object_type', 'resolved_object_id', 'actor_id', 'actor_display_name',
                'quantity', 'code_type', 'event_type', 'serial_number', 'sku_code', 'occurred_at', 'scanned_at'] as $field) {
                $select[] = $this->supports($table, [$field]) ? 'e.'.$field : DB::raw('NULL AS '.$field);
            }
            $evidence = $query->get($select)->keyBy($key);
            foreach ($selected as $event) {
                if (! isset($evidence[$event->event_id])) {
                    ApiError::abort(503, 'P23_EVENT_SOURCE_UNAVAILABLE', 'Thiếu nguồn sự kiện trong snapshot.');
                }
                $event->evidence = $evidence[$event->event_id];
            }
        }

        return $events->all();
    }

    private function event(array $scope, object $event, array $relation, bool $verified, array $recorderNames): array
    {
        $row = $event->evidence;
        $raw = $row->raw_code ?? null;
        $codeType = in_array($row->code_type ?? null, ['QR', 'BARCODE', 'RFID', 'NFC'], true) ? $row->code_type : null;
        $safeFormat = is_string($raw) && strlen($raw) <= 512
            && ! preg_match('/token|password|secret|bearer|authorization|cookie|^eyJ/i', $raw)
            && preg_match('/\A(?:HN1\|SKU=[A-Z0-9._-]+\|ITEM=[A-Z0-9._-]+(?:\|SER=[A-Z0-9._-]+)?|[A-Z0-9][A-Z0-9._-]{1,149})\z/iD', $raw);
        $registered = $safeFormat && $this->registeredCodeMatches($event, $relation);
        $typed = $codeType !== null;
        $notUnverifiedNumber = is_string($raw) && (preg_match('/[A-Z]/i', $raw) || $registered);
        $code = $scope['p23_rights']['codes'] && $safeFormat && $notUnverifiedNumber && ($typed || $registered) ? $raw : null;
        $codeStatus = ! $scope['p23_rights']['codes'] ? 'REDACTED_PERMISSION'
            : (! is_string($raw) || $raw === '' ? 'NOT_RECORDED' : ($code !== null ? 'SAFE_PERSISTED_IDENTIFIER' : 'REDACTED_UNVERIFIED_OR_SENSITIVE_FORMAT'));
        $actorId = is_string($row->actor_id) && Str::isUuid($row->actor_id) ? $row->actor_id : null;
        $actorSource = $actorId === null ? null : $event->source_table.'.actor_id';
        $rawName = $actorId !== null && $scope['p23_rights']['names'] ? $row->actor_display_name : null;
        $name = $this->safeName($rawName);
        $nameStatus = ! $scope['p23_rights']['names'] ? 'REDACTED_PERMISSION'
            : ($name !== null ? 'PERSISTED_EVENT_SNAPSHOT' : ($rawName === null ? 'NOT_RECORDED' : 'REDACTED_UNVERIFIED_NAME_FORMAT'));
        $actor = ['userId' => $actorId, 'displayName' => $name, 'source' => $actorSource,
            'displayNameStatus' => $nameStatus,
            'fieldSources' => ['userId' => self::field($actorId, $actorSource),
                'displayName' => self::field($name, $event->source_table.'.actor_display_name', $nameStatus)],
            'role' => 'EVENT_ACTOR_NOT_BATCH_CREATOR'];
        $qty = $row->quantity ?? $relation['eventQuantity'] ?? null;
        $parsedQuantity = filter_var($qty, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 9007199254740991]]);
        $qty = $parsedQuantity === false ? null : $parsedQuantity;
        $quantityStatus = $qty !== null ? 'RECORDED' : (isset($row->quantity) ? 'INVALID_SOURCE_QUANTITY'
            : (isset($relation['link']) ? 'OWNER_QUANTITY_NOT_RECORDED_OR_INVALID' : ($relation['relationStatus'] ?? 'NOT_RECORDED')));
        $recorder = null;
        $recorderId = $relation['recorderId'] ?? null;
        if (isset($relation['link']) && is_string($recorderId) && Str::isUuid($recorderId)) {
            $currentName = $recorderNames['labels'][$recorderId] ?? null;
            $recorder = ['userId' => $recorderId, 'source' => $relation['recorderSource'],
                'role' => 'SOURCE_DOCUMENT_RECORDER_NOT_EVENT_SCANNER', 'evidenceId' => $relation['evidenceId'],
                'displayName' => null, 'displayNameStatus' => 'HISTORICAL_SNAPSHOT_NOT_RECORDED',
                'currentDirectoryName' => $currentName,
                'fieldSources' => ['currentDirectoryName' => ['source' => 'app_user.display_name', 'subjectUserId' => $recorderId,
                    'status' => $recorderNames['status'] !== 'AVAILABLE' ? $recorderNames['status']
                        : ($currentName === null ? 'NOT_RECORDED' : 'CURRENT_DIRECTORY_FOR_RECORDED_ID')]]];
        }
        $createdAt = HistoryTimestamp::utc($event->event_time);
        $occurredAt = $this->eventTime($row->occurred_at);
        $scannedAt = $this->eventTime($row->scanned_at);

        $data = ['eventId' => $event->event_id, 'activityId' => $event->activity_id, 'sessionId' => $event->owner_id,
            'sourceTable' => $event->source_table, 'status' => $event->status, 'eventType' => $row->event_type ?? null,
            'acceptanceStatus' => $event->status === 'RESOLVED' ? 'RESOLVED_NOT_ACCEPTED'
                : ($event->status === 'VALID' && $verified ? 'VERIFIED_VALID_CODE_NOT_ACCEPTED' : ($verified ? 'PERSISTED_ACCEPTED_RESULT' : 'NOT_VERIFIED_ACCEPTANCE')),
            'createdAt' => $createdAt, 'occurredAt' => $occurredAt, 'scannedAt' => $scannedAt, 'time' => $createdAt,
            'timePolicy' => 'TIME_ALIAS_IS_CREATED_AT_NOT_FORMAL_START_END_OR_PHYSICAL_SCAN_TIME',
            'displayCode' => $code, 'rawCode' => null, 'rawCodePolicy' => 'NOT_EXPOSED_USE_AUTHORIZED_DISPLAY_CODE',
            'codeType' => $codeType, 'quantity' => $qty, 'actor' => $actor, 'actorId' => $actorId, 'displayName' => $name,
            'recorderReference' => $recorder,
            'resolvedReference' => $relation['resolvedReference'] ?? null,
            'reason' => null, 'serial' => null, 'sku' => null, 'issuedQuantity' => $relation['issuedQuantity'] ?? null,
            'relatedDocument' => $relation['link'] ?? null,
            'fieldSources' => ['displayCode' => self::field($code, $event->source_table.'.raw_code', $codeStatus),
                'codeType' => self::field($codeType, $event->source_table.'.code_type'),
                'createdAt' => self::field($createdAt, $event->source_table.'.created_at'),
                'occurredAt' => self::field($occurredAt, $event->source_table.'.occurred_at'),
                'scannedAt' => self::field($scannedAt, $event->source_table.'.scanned_at')
                    + ['semanticRole' => 'SOURCE_SCANNED_AT_COLUMN_NOT_ORIGINAL_CLIENT_SCAN_TIME'],
                'quantity' => self::field($qty, isset($row->quantity) ? $event->source_table.'.quantity' : ($relation['quantitySource'] ?? null), $quantityStatus),
                'actor' => self::field($actorId, $actorSource), 'status' => self::field($event->status, $event->source_table.'.result_status'),
                'recorderReference' => self::field($recorder, $relation['recorderSource'] ?? null, $recorder !== null ? 'VERIFIED_SOURCE_DOCUMENT_RECORDER_NOT_SCANNER'
                    : (isset($relation['link']) ? 'NOT_RECORDED' : ($relation['relationStatus'] ?? 'NOT_RECORDED'))),
                'resolvedReference' => self::field($relation['resolvedReference'] ?? null, 'VERIFIED_EVENT_OWNER_LINE_FKS', $relation['relationStatus'] ?? 'NOT_ESTABLISHED'),
                'serial' => self::field(null, $this->supports($event->source_table, ['serial_number']) ? $event->source_table.'.serial_number' : null,
                    $this->supports($event->source_table, ['serial_number']) ? 'POLICY_NOT_OPENED' : 'NOT_RECORDED_IN_SOURCE_SCHEMA'),
                'sku' => self::field(null, $this->supports($event->source_table, ['sku_code']) ? $event->source_table.'.sku_code' : null,
                    $this->supports($event->source_table, ['sku_code']) ? 'POLICY_NOT_OPENED' : 'NOT_RECORDED_IN_SOURCE_SCHEMA'),
                'reason' => self::field(null, null, 'POLICY_WITHHELD_MAY_CONTAIN_PII'),
                'eventType' => self::field($row->event_type ?? null, $event->source_table.'.event_type'),
                'relatedDocument' => self::field($relation['link'] ?? null, 'VERIFIED_EVENT_OWNER_LINE_DOCUMENT_FK', $relation['relationStatus'] ?? 'NOT_ESTABLISHED'),
                'issuedQuantity' => self::field($relation['issuedQuantity'] ?? null, 'POSTED_COMPONENT_ITEMS_AND_OWNER_LEDGER', $relation['issuedStatus'] ?? 'NOT_APPLICABLE')],
            'isConfirmationReceipt' => false];

        return ($event->lookupEvidence ?? null) === null ? $data
            : app(P23LookupEvidence::class)->event($scope, $event->lookupEvidence, $data);
    }

    private function recorderNames(array $scope, array $relations): array
    {
        $ids = array_values(array_unique(array_filter(array_column($relations, 'recorderId'), fn ($id) => is_string($id) && Str::isUuid($id))));
        if (! $scope['p23_rights']['names']) {
            return ['labels' => [], 'status' => 'REDACTED_PERMISSION'];
        }
        if (! $this->supports('app_user', ['user_id', 'display_name', 'status', 'deleted_at'])) {
            return ['labels' => [], 'status' => 'SOURCE_UNAVAILABLE'];
        }
        if ($ids === []) {
            return ['labels' => [], 'status' => 'AVAILABLE'];
        }
        $q = DB::table('app_user as u')->whereIn('u.user_id', $ids)->where('u.status', 'ACTIVE')->whereNull('u.deleted_at');
        P09WarrantyScope::isolate($q, 'app_user', 'u', $scope);

        return ['labels' => $q->pluck('u.display_name', 'u.user_id')->map(fn ($name) => $this->safeName($name))->filter()->all(), 'status' => 'AVAILABLE'];
    }

    private function physicalReferences(array $scope, array $events): void
    {
        if (! $scope['p23_rights']['codes'] || ! $this->supports('physical_codes', ['physical_code_id', 'code_value', 'assigned_object_type', 'assigned_object_id'])) {
            return;
        }
        $ids = array_values(array_unique(array_filter(array_map(fn ($e) => $e->evidence->physical_code_id ?? null, $events))));
        if ($ids === []) {
            return;
        }
        $q = DB::table('physical_codes as pc')->whereIn('pc.physical_code_id', $ids);
        P09WarrantyScope::isolate($q, 'physical_codes', 'pc', $scope);
        $refs = $q->get(['pc.physical_code_id', 'pc.code_value', 'pc.assigned_object_type', 'pc.assigned_object_id'])->keyBy('physical_code_id');
        foreach ($events as $event) {
            $event->physical_reference = $refs[$event->evidence->physical_code_id ?? ''] ?? null;
        }
    }

    private function registeredCodeMatches(object $event, array $relation): bool
    {
        $ref = $event->physical_reference ?? null;
        $row = $event->evidence;
        $target = $relation['physicalTarget'] ?? null;
        if ($ref === null || ! isset($relation['link']) || $target === null || $ref->assigned_object_id !== $target['id']) {
            return false;
        }
        $type = $target['type'] === 'CONTAINER' ? 'BOX' : $target['type'];
        if (! in_array($ref->assigned_object_type, [$type, $type === 'BOX' ? 'CONTAINER' : $type], true)) {
            return false;
        }
        if ($row->raw_code === $ref->code_value) {
            return true;
        }
        $parsed = app(ProductQrPayloadParser::class)->parse((string) $row->raw_code);

        return $parsed->isValid() && $parsed->isComposite() && $parsed->itemUnique === $ref->code_value
            && ($parsed->serialNumber === null || $parsed->serialNumber === $parsed->itemUnique || $parsed->serialNumber === $row->serial_number);
    }

    private function supports(string $table, array $columns): bool
    {
        return array_diff($columns, $this->columns[$table] ??= Schema::getColumnListing($table)) === [];
    }

    private function eventTime(mixed $value): ?string
    {
        try {
            return DocumentTimestamp::utc($value, HistoryTimestamp::NAIVE_TIMEZONE);
        } catch (\InvalidArgumentException) {
            ApiError::abort(503, 'P23_EVENT_TIME_UNAVAILABLE', 'Timestamp nguồn không hợp lệ; không suy thời gian thay thế.');
        }
    }

    private function safeName(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' && mb_strlen($value) <= 200
            && ! preg_match('/token|password|secret|bearer|authorization|cookie|^eyJ/i', $value)
            && preg_match("/\\A[\\p{L}\\p{M}\\p{N} .'_-]+\\z/uD", $value) ? $value : null;
    }

    private function issuedTotal(array $values): ?int
    {
        $total = 0;
        foreach ($values as $value) {
            if (! is_int($value) || $value < 1 || $value > 9007199254740991 - $total) {
                return null;
            }
            $total += $value;
        }

        return $total;
    }

    private function metric(?int $value, string $status, string $unit, string $source): array
    {
        return compact('value', 'status', 'unit', 'source');
    }
}
