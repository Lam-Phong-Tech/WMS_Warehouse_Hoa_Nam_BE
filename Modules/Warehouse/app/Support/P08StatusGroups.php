<?php

namespace Modules\Warehouse\Support;

use App\Support\ApiError;
use App\Support\DocumentTimestamp;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDO;
use Throwable;

/** Orthogonal R1 read candidate. No status rewrite, receipt write or inventory effect. */
final class P08StatusGroups
{
    public const HEADER = 'X-History-Status-Contract';

    public const CONTRACT = 'p08-status-groups-v1';

    public const REVISION = 'p08-status-groups-r1';

    public const LABELS = ['WAITING_WEB' => 'Chờ xử lý trên Web', 'PROCESSING' => 'Đang xử lý',
        'LINKED' => 'Đã liên kết', 'RECORDED' => 'Đã ghi nhận'];

    private array $columns = [];

    public static function requested(Request $request): bool
    {
        $header = $request->header(self::HEADER);
        if ($header !== null && $header !== self::CONTRACT) {
            ApiError::abort(422, 'HISTORY_STATUS_CONTRACT_UNSUPPORTED', 'Contract nhóm trạng thái chưa được hỗ trợ.');
        }
        if ($header !== null && ($request->route('recordId') !== null || $request->route('sessionId') !== null
            || $request->hasHeader(P22NfcHistory::HEADER))) {
            ApiError::abort(422, 'HISTORY_STATUS_OPERATION_UNSUPPORTED', 'Nhóm trạng thái chỉ áp dụng danh sách và tổng hợp P08.');
        }

        return $header === self::CONTRACT;
    }

    public static function input(array $query): void
    {
        if (array_key_exists('status_group', $query) && (! is_string($query['status_group'])
            || ! in_array($query['status_group'], ['ALL', ...array_keys(self::LABELS)], true))) {
            ApiError::abort(422, 'HISTORY_STATUS_GROUP_INVALID', 'Nhóm trạng thái không thuộc R1.');
        }
        if (array_key_exists('status', $query) && array_key_exists('status_group', $query)) {
            ApiError::abort(422, 'HISTORY_STATUS_FILTER_AMBIGUOUS', 'Không gửi đồng thời status và status_group.');
        }
    }

    /** Build evidence on the complete authorized source before filters/count/paging. */
    public function decorate(Builder $base, array $scope, array $input, array $sources, string $observed): array
    {
        $this->columns = [];
        if (DB::getDriverName() === 'sqlite') {
            DB::connection()->getPdo()->sqliteCreateFunction('hn_status_utc', static function ($value): ?string {
                try {
                    return DocumentTimestamp::key($value, 'UTC');
                } catch (Throwable) {
                    return null;
                }
            }, 1, PDO::SQLITE_DETERMINISTIC);
            DB::connection()->getPdo()->sqliteCreateFunction('hn_status_uuid', static fn ($value): int => (int) Str::isUuid($value), 1, PDO::SQLITE_DETERMINISTIC);
            DB::connection()->getPdo()->sqliteCreateFunction('hn_status_hash', static fn ($value): int => (int) (is_string($value)
                && preg_match('/\A[a-f0-9]{64}\z/D', $value)), 1, PDO::SQLITE_DETERMINISTIC);
            DB::connection()->getPdo()->sqliteCreateFunction('hn_status_lookup_snapshot', static function ($json, $type, $target, $sku, $warehouse): int {
                $snapshot = is_string($json) ? json_decode($json, true) : null;
                $path = '/api/v1/mini-app/catalog/'.($type === 'ITEM' ? 'items/' : 'skus/').$target;

                return (int) (is_array($snapshot) && ($snapshot['id'] ?? null) === $target && ($snapshot['kind'] ?? null) === $type
                    && ($snapshot['skuId'] ?? null) === $sku && ($snapshot['warehouseId'] ?? null) === $warehouse
                    && ($snapshot['readTarget']['method'] ?? null) === 'GET' && ($snapshot['readTarget']['url'] ?? null) === $path
                    && ($snapshot['readTarget']['requiredQuery']['warehouse_id'] ?? null) === $warehouse);
            }, 5, PDO::SQLITE_DETERMINISTIC);
        }
        $ready = [
            'WAITING_WEB:DOCUMENT' => $this->supports('stock_documents', ['id', 'doc_type', 'status', 'version', 'deleted_at', 'src_warehouse_id', 'dst_warehouse_id'])
                && $this->supports(P13WebPostHandoff::TABLE, ['stock_document_id', 'source', 'warehouse_id', 'document_version_at_record', 'submitted_at'])
                && $this->supports('document_status_history', ['id', 'stock_document_id', 'created_at']),
            'RECORDED:DOCUMENT' => $this->supports('stock_documents', ['id', 'doc_type', 'status', 'version', 'deleted_at', 'src_warehouse_id', 'dst_warehouse_id'])
                && $this->supports('stock_movements', ['stock_document_id', 'stock_document_line_id', 'product_id', 'warehouse_id', 'qty_delta', 'movement_type', 'occurred_at'])
                && $this->supports('stock_document_lines', ['id', 'stock_document_id', 'product_id']),
            'PROCESSING:WARRANTY' => true,
            'LINKED:NFC' => true,
            'RECORDED:SCAN' => $this->supports('mini_app_lookup_scan_receipts', ['request_id', 'auth_session_id', 'actor_id', 'warehouse_id', 'state', 'session_id', 'event_id', 'request_hash', 'recorded_at', 'target_type', 'target_id', 'physical_code_id', 'sku_id', 'target_snapshot'])
                && $this->supports('scan_batches', ['scan_batch_id', 'warehouse_id', 'source_type', 'source_id', 'created_by'])
                && $this->supports('scan_record_events', ['scan_event_id', 'scan_batch_id', 'result_status', 'resolved_object_type', 'resolved_object_id', 'physical_code_id']),
        ];
        $options = $this->options($scope, $input, $sources, $ready);
        $selected = $input['status_group'] ?? 'ALL';
        if ($selected !== 'ALL') {
            $option = collect($options)->firstWhere('key', $selected);
            if ($option['applicability'] === 'FORBIDDEN') {
                ApiError::abort(403, 'HISTORY_STATUS_GROUP_FORBIDDEN', 'Không có quyền nguồn cần cho nhóm này.');
            }
            if ($option['applicability'] === 'NOT_APPLICABLE') {
                ApiError::abort(422, 'HISTORY_STATUS_GROUP_NOT_APPLICABLE', 'Nhóm không áp dụng cho nghiệp vụ/nguồn đang chọn.');
            }
            if ($option['applicability'] === 'SOURCE_UNAVAILABLE') {
                ApiError::abort(503, 'HISTORY_STATUS_GROUP_SOURCE_UNAVAILABLE', 'Nguồn chứng cứ nhóm chưa sẵn sàng; không trả rỗng giả.');
            }
        }
        $docInScope = in_array($input['source'], ['ALL', 'DOCUMENT'], true) && in_array($input['business'], ['ALL', 'INBOUND', 'OUTBOUND'], true);
        $scanInScope = in_array($input['source'], ['ALL', 'SCAN'], true) && in_array($input['business'], ['ALL', 'SCAN'], true);
        $lookupNeeded = $scanInScope && in_array($selected, ['ALL', 'RECORDED'], true);
        $lookupProof = $ready['RECORDED:SCAN'] && $scope['rights']['SCAN'] && $lookupNeeded;
        $scopeInput = DB::query()->fromSub($base, 'si')->select('si.*')
            ->selectRaw(DB::getDriverName() === 'pgsql' ? 'CAST(? AS UUID) AS _sg_wh, CAST(? AS TIMESTAMP) AS _sg_observed' : '? AS _sg_wh, ? AS _sg_observed',
                [$scope['warehouse_id'], HistoryTimestamp::key($observed)]);
        $query = DB::query()->fromSub($scopeInput, 'sg')->select('sg.*');
        $docScope = $scope;
        $docScope['documentsRead'] = $scope['documentsRead'] && $docInScope;
        $doc = $this->documentExpressions($query, $docScope, $ready, $observed);
        $post = $ready['RECORDED:DOCUMENT'] && $docScope['documentsRead'] ? $this->posted($query, $scope) : '0 = 1';
        [$validLookup, $invalidLookup] = $lookupProof
            ? $this->lookupExpressions($scope) : ['0 = 1', '0 = 1'];
        $docAllowed = $scope['documentsRead'] ? '1 = 1' : '0 = 1';
        $scanReady = $ready['RECORDED:SCAN'] ? '1 = 1' : '0 = 1';
        $waitReady = $ready['WAITING_WEB:DOCUMENT'] ? '1 = 1' : '0 = 1';
        $postReady = $ready['RECORDED:DOCUMENT'] ? '1 = 1' : '0 = 1';
        $wait = "sg.source = 'DOCUMENT' AND ($docAllowed) AND ({$doc['waiting']})";
        $posted = "sg.source = 'DOCUMENT' AND ($docAllowed) AND ($post)";
        $processing = "sg.source = 'WARRANTY' AND sg.status IN ('CHECKING','REPAIRING')";
        $linked = "sg.source = 'NFC' AND sg.action = 'ASSIGN_ITEM_NFC' AND sg.status = 'SUCCESS'";
        $lookupBatch = $lookupNeeded ? $this->lookupBatch($scope) : '0 = 1';
        $accepted = "sg.source = 'SCAN' AND ($scanReady) AND sg.status = 'ACCEPTED' AND NOT ($lookupBatch)";
        $lookup = "sg.source = 'SCAN' AND ($scanReady) AND sg.status = 'RESOLVED' AND sg.source_table = 'scan_record_events' AND ($validLookup)";
        $key = "CASE WHEN $wait THEN 'WAITING_WEB' WHEN $posted THEN 'RECORDED' WHEN $processing THEN 'PROCESSING' WHEN $linked THEN 'LINKED' WHEN $accepted THEN 'RECORDED' WHEN $lookup THEN 'RECORDED' ELSE NULL END";
        $uncertain = "CASE WHEN sg.source = 'DOCUMENT' AND ($docAllowed) AND ({$doc['uncertain']}) THEN 'WAITING_WEB' WHEN sg.source = 'SCAN' AND ($invalidLookup) THEN 'RECORDED' ELSE NULL END";
        $state = "CASE WHEN ($key) IS NOT NULL THEN 'VERIFIED' WHEN sg.source = 'DOCUMENT' AND NOT ($docAllowed) THEN 'UNSUPPORTED_FOR_SOURCE' WHEN sg.source = 'DOCUMENT' AND NOT (($waitReady) AND ($postReady)) THEN 'SOURCE_UNAVAILABLE' WHEN sg.source = 'SCAN' AND NOT ($scanReady) THEN 'SOURCE_UNAVAILABLE' WHEN sg.source = 'DOCUMENT' AND ({$doc['invalid_handoff']}) THEN 'IDENTITY_OR_VERSION_MISMATCH' WHEN sg.source = 'DOCUMENT' AND ({$doc['uncertain']}) THEN 'LATEST_ACTIVITY_UNVERIFIED' WHEN sg.source = 'SCAN' AND ($invalidLookup) THEN 'IDENTITY_OR_VERSION_MISMATCH' ELSE 'NOT_ESTABLISHED' END";
        $kind = "CASE WHEN $wait THEN 'CURRENT_WEB_SUBMISSION' WHEN $posted THEN 'STOCK_POST_EVENT' WHEN $processing THEN 'WARRANTY_PROCESSING_EVENT' WHEN $linked THEN 'NFC_ASSIGNMENT_EVENT' WHEN $accepted THEN 'SCAN_ACCEPTANCE' WHEN $lookup THEN 'LOOKUP_OBSERVATION' ELSE NULL END";
        $query->selectRaw("$key AS _sg_key, $state AS _sg_state, $kind AS _sg_kind, $uncertain AS _sg_unknown_for");
        foreach ($doc as $name => $sql) {
            if (in_array($name, ['waiting', 'uncertain', 'invalid_handoff'], true)) {
                continue;
            }
            $query->selectRaw("$sql AS _sg_$name");
        }

        return [DB::query()->fromSub($query, 'classified'), ['options' => $options, 'selected' => $selected, 'sources' => $sources,
            'scope' => ['warehouse_id' => $scope['warehouse_id'], 'source' => $input['source'], 'business' => $input['business'],
                'raw_status' => $input['status'] ?? null, 'count_unit' => 'ACTIVITY']]];
    }

    private function options(array $scope, array $input, array $sources, array $ready): array
    {
        $businessSources = ['INBOUND' => 'DOCUMENT', 'OUTBOUND' => 'DOCUMENT', 'WARRANTY' => 'WARRANTY', 'NFC' => 'NFC', 'SCAN' => 'SCAN'];
        $matrix = ['WAITING_WEB' => ['DOCUMENT'], 'PROCESSING' => ['WARRANTY'], 'LINKED' => ['NFC'], 'RECORDED' => ['DOCUMENT', 'SCAN']];
        $result = [];
        foreach (self::LABELS as $key => $label) {
            $applicable = array_values(array_filter($matrix[$key], fn ($source) => ($input['source'] === 'ALL' || $input['source'] === $source)
                && ($input['business'] === 'ALL' || ($businessSources[$input['business']] ?? null) === $source)));
            $allowed = array_values(array_filter($applicable, fn ($source) => $scope['rights'][$source]
                && ($source !== 'DOCUMENT' || $scope['documentsRead'])
                && ($input['business'] !== 'INBOUND' || $scope['documentRights']['receipt'])
                && ($input['business'] !== 'OUTBOUND' || $scope['documentRights']['issue'])));
            $unavailable = array_values(array_filter($allowed, fn ($source) => ! ($ready[$key.':'.$source] ?? false)
                || in_array($sources[$source]['status'] ?? 'UNAVAILABLE', ['UNAVAILABLE', 'PARTIAL'], true)));
            $state = $applicable === [] ? 'NOT_APPLICABLE' : ($allowed === [] ? 'FORBIDDEN' : ($unavailable !== [] ? 'SOURCE_UNAVAILABLE' : 'APPLICABLE'));
            $result[] = ['key' => $key, 'label' => $label, 'applicability' => $state, 'eligible_sources' => $allowed,
                'unavailable_sources' => $unavailable];
        }

        return $result;
    }

    private function documentExpressions(Builder $query, array $scope, array $ready, string $observed): array
    {
        $empty = ['waiting' => '0 = 1', 'uncertain' => '0 = 1', 'invalid_handoff' => '0 = 1', 'owner_status' => 'NULL', 'owner_version' => 'NULL',
            'latest_id' => 'NULL', 'handoff_state' => 'NULL', 'submitted' => 'NULL', 'record_version' => 'NULL'];
        if (! $ready['WAITING_WEB:DOCUMENT'] || ! $scope['documentsRead']) {
            return $empty;
        }
        $parents = $this->documentParents($scope, 'dp');
        if (DB::getDriverName() === 'pgsql') {
            // A typed lateral parent keeps each history range indexable even with cold fixture statistics.
            $parents->whereColumn('dp.id', 'sg._p08_document_id')->where('sg.source', 'DOCUMENT')
                ->whereRaw("CASE WHEN dp.doc_type = 'receipt' THEN 'INBOUND' ELSE 'OUTBOUND' END = sg.business");
        }
        // Keep deleted-parent history available for the legacy latest-id axis, while current-owner evidence remains null.
        $events = DB::table('document_status_history as le')->joinSub((clone $parents)->select('dp.id'), 'allowed', 'allowed.id', '=', 'le.stock_document_id');
        $this->isolate($events, 'document_status_history', 'le', $scope);
        $events->select('le.stock_document_id', 'le.id')->selectRaw(HistoryTimestamp::expression('document_status_history', 'le.created_at').' AS event_time');
        $ranked = DB::query()->fromSub($events, 'et')->select('et.*')->selectRaw('MAX(event_time) OVER (PARTITION BY stock_document_id) AS max_time');
        $bound = DB::getDriverName() === 'pgsql' ? 'CAST(? AS TIMESTAMP)' : '?';
        $latest = DB::query()->fromSub($ranked, 'lt')->select('stock_document_id')->groupBy('stock_document_id')
            ->selectRaw("SUM(CASE WHEN event_time IS NULL OR event_time > $bound THEN 1 ELSE 0 END) AS bad_time_count", [HistoryTimestamp::key($observed)])
            ->selectRaw('SUM(CASE WHEN event_time = max_time THEN 1 ELSE 0 END) AS top_count')
            ->selectRaw('MAX(CASE WHEN event_time = max_time THEN CAST(id AS VARCHAR(150)) ELSE NULL END) AS latest_event_id');
        $handoffs = DB::table(P13WebPostHandoff::TABLE.' as hs')->where('hs.warehouse_id', $scope['warehouse_id']);
        $this->isolate($handoffs, P13WebPostHandoff::TABLE, 'hs', $scope);
        if (DB::getDriverName() === 'pgsql') {
            $handoffs->whereColumn('hs.stock_document_id', 'sg._p08_document_id');
        }
        $handoffs->select('hs.stock_document_id', 'hs.source', 'hs.document_version_at_record')
            ->selectRaw($this->utcExpression(P13WebPostHandoff::TABLE, 'hs', 'submitted_at').' AS submitted_time');
        $evidence = (clone $parents)->select('dp.id')->selectRaw("CASE WHEN dp.doc_type = 'receipt' THEN 'INBOUND' ELSE 'OUTBOUND' END AS business")
            ->selectRaw('CASE WHEN dp.deleted_at IS NULL THEN 1 ELSE 0 END AS owner_live')
            ->selectRaw('CASE WHEN dp.deleted_at IS NULL THEN dp.status ELSE NULL END AS owner_status')
            ->selectRaw('CASE WHEN dp.deleted_at IS NULL THEN dp.version ELSE NULL END AS owner_version')
            ->leftJoinSub($latest, 'la', 'la.stock_document_id', '=', 'dp.id')
            ->leftJoinSub($handoffs, 'ha', fn ($join) => $join->on('ha.stock_document_id', '=', 'dp.id')
                ->whereRaw("ha.source = CASE WHEN dp.doc_type = 'receipt' THEN 'INBOUND' ELSE 'OUTBOUND' END"))
            ->addSelect('la.bad_time_count', 'la.top_count', 'la.latest_event_id', 'ha.stock_document_id as handoff_id', 'ha.document_version_at_record', 'ha.submitted_time');
        if (DB::getDriverName() === 'pgsql') {
            $query->leftJoinLateral($evidence, 'de');
        } else {
            $query->leftJoinSub($evidence, 'de', fn ($join) => $join->on('de.id', '=', 'sg.owner_id')
                ->on('de.business', '=', 'sg.business')->where('sg.source', 'DOCUMENT'));
        }
        $ownerStatus = 'de.owner_status';
        $ownerVersion = 'de.owner_version';
        $handoffAny = 'COALESCE((de.owner_live = 1 AND de.handoff_id IS NOT NULL), false)';
        $handoffValid = "COALESCE((($handoffAny) AND de.document_version_at_record >= 1 AND de.document_version_at_record <= de.owner_version AND de.owner_version >= 1 AND de.submitted_time IS NOT NULL AND de.submitted_time <= sg._sg_observed), false)";
        $latestKnown = 'COALESCE((de.top_count = 1 AND de.bad_time_count = 0), false)';
        $latestId = "('DOCUMENT:' || de.latest_event_id)";
        $isLatest = "($latestKnown) AND sg.activity_id = $latestId";
        $currentOpen = "$ownerStatus IN ('DRAFT','SCANNING') AND sg.status IN ('DRAFT','SCANNING')";

        return ['waiting' => "($handoffValid) AND ($currentOpen) AND ($isLatest)",
            'uncertain' => "sg.source = 'DOCUMENT' AND ($currentOpen) AND ($handoffAny) AND (NOT ($handoffValid) OR NOT ($latestKnown))",
            'invalid_handoff' => "($currentOpen) AND ($handoffAny) AND NOT ($handoffValid)",
            'owner_status' => "CASE WHEN sg.source = 'DOCUMENT' THEN $ownerStatus ELSE NULL END",
            'owner_version' => "CASE WHEN sg.source = 'DOCUMENT' THEN $ownerVersion ELSE NULL END",
            'latest_id' => "CASE WHEN sg.source = 'DOCUMENT' AND ($latestKnown) THEN $latestId ELSE NULL END",
            'handoff_state' => "CASE WHEN sg.source <> 'DOCUMENT' THEN NULL WHEN $handoffValid THEN 'RECORDED' WHEN $handoffAny THEN 'SOURCE_UNAVAILABLE' ELSE 'NOT_ESTABLISHED' END",
            'submitted' => "CASE WHEN sg.source = 'DOCUMENT' AND ($handoffValid) THEN de.submitted_time ELSE NULL END",
            'record_version' => "CASE WHEN sg.source = 'DOCUMENT' AND ($handoffValid) THEN de.document_version_at_record ELSE NULL END"];
    }

    private function documentParents(array $scope, string $alias): Builder
    {
        $query = DB::table('stock_documents as '.$alias)->where(function (Builder $q) use ($scope, $alias): void {
            $q->whereRaw('1 = 0');
            foreach (['receipt' => 'dst_warehouse_id', 'issue' => 'src_warehouse_id'] as $type => $column) {
                if ($scope['documentRights'][$type]) {
                    $q->orWhere(fn (Builder $p) => $p->where($alias.'.doc_type', $type)->where($alias.'.'.$column, $scope['warehouse_id']));
                }
            }
        });
        $this->isolate($query, 'stock_documents', $alias, $scope);

        return $query;
    }

    private function posted(Builder $query, array $scope): string
    {
        $proof = $this->documentParents($scope, 'pd')->whereNull('pd.deleted_at')
            ->join('stock_movements as sm', 'sm.stock_document_id', '=', 'pd.id')
            ->join('stock_document_lines as sl', 'sl.id', '=', 'sm.stock_document_line_id')->whereColumn('sl.stock_document_id', 'pd.id')
            ->whereColumn('sl.product_id', 'sm.product_id')->where('sm.warehouse_id', $scope['warehouse_id'])->whereNotNull('sm.occurred_at')
            ->where(function (Builder $q): void {
                $q->where(fn (Builder $p) => $p->where('pd.doc_type', 'receipt')->where('sm.movement_type', 'RECEIPT')->where('sm.qty_delta', '>', 0))
                    ->orWhere(fn (Builder $p) => $p->where('pd.doc_type', 'issue')->where('sm.movement_type', 'ISSUE')->where('sm.qty_delta', '<', 0));
            });
        if (DB::getDriverName() === 'pgsql') {
            $proof->whereColumn('pd.id', 'sg._p08_document_id')->where('sg.source', 'DOCUMENT')
                ->whereColumn('sm.stock_document_id', 'sg._p08_document_id')->where('sg.status', 'POSTED')
                ->where(fn (Builder $p) => $p->where(fn (Builder $q) => $q->where('sg.business', 'INBOUND')->where('sg.action', 'post_receipt'))
                    ->orWhere(fn (Builder $q) => $q->where('sg.business', 'OUTBOUND')->where('sg.action', 'post_issue')))
                ->whereRaw("CASE WHEN pd.doc_type = 'receipt' THEN 'INBOUND' ELSE 'OUTBOUND' END = sg.business");
        }
        $this->isolate($proof, 'stock_movements', 'sm', $scope);
        $this->isolate($proof, 'stock_document_lines', 'sl', $scope);
        $proof->select('pd.id as document_id')->groupBy('pd.id', 'pd.doc_type')
            ->selectRaw("CASE WHEN pd.doc_type = 'receipt' THEN 'INBOUND' ELSE 'OUTBOUND' END AS business");
        if (DB::getDriverName() === 'pgsql') {
            $query->leftJoinLateral($proof, 'sp');
        } else {
            $query->leftJoinSub($proof, 'sp', fn ($join) => $join->on('sp.document_id', '=', 'sg.owner_id')
                ->on('sp.business', '=', 'sg.business')->where('sg.source', 'DOCUMENT'));
        }

        return "sp.document_id IS NOT NULL AND sg.status = 'POSTED' AND ((sg.business = 'INBOUND' AND sg.action = 'post_receipt') OR (sg.business = 'OUTBOUND' AND sg.action = 'post_issue'))";
    }

    /** Correlated proof before count/page, without fetching receipts or expanding ID lists. */
    private function lookupExpressions(array $scope): array
    {
        $event = $this->uuidReference('sg.event_id');
        $query = DB::table('mini_app_lookup_scan_receipts as sr')->join('scan_batches as sb', 'sb.scan_batch_id', '=', 'sr.session_id')
            ->leftJoin('scan_record_events as se', 'se.scan_event_id', '=', 'sr.event_id')
            ->where('sb.warehouse_id', $scope['warehouse_id'])->where('sb.source_type', 'LOOKUP')->where('sr.state', 'SUCCEEDED')
            ->whereRaw("sr.event_id = ($event)");
        foreach (['mini_app_lookup_scan_receipts' => 'sr', 'scan_batches' => 'sb', 'scan_record_events' => 'se'] as $table => $alias) {
            $this->isolate($query, $table, $alias, $scope);
        }
        // This uncorrelated set contains only duplicate batches, not every valid receipt.
        $duplicates = DB::table('scan_record_events as sc')->join('scan_batches as cb', 'cb.scan_batch_id', '=', 'sc.scan_batch_id')
            ->where('cb.warehouse_id', $scope['warehouse_id'])->where('cb.source_type', 'LOOKUP')
            ->select('sc.scan_batch_id')->groupBy('sc.scan_batch_id')->havingRaw('COUNT(*) > 1');
        $this->isolate($duplicates, 'scan_batches', 'cb', $scope);
        $oneEvent = 'sr.session_id NOT IN '.$this->scalar($duplicates);
        $time = $this->utcExpression('mini_app_lookup_scan_receipts', 'sr', 'recorded_at');
        $valid = 'sr.warehouse_id = sg._sg_wh AND '.$this->same('sr.actor_id', 'sb.created_by')
            ." AND sb.source_id IS NULL AND se.scan_batch_id = sr.session_id AND ($oneEvent) AND se.result_status = 'RESOLVED'"
            .' AND '.$this->same('se.resolved_object_type', 'sr.target_type').' AND '.$this->same('se.resolved_object_id', 'sr.target_id')
            .' AND '.$this->same('se.physical_code_id', 'sr.physical_code_id')
            ." AND $time IS NOT NULL AND $time <= sg._sg_observed AND sr.target_type IN ('SKU','ITEM') AND ".$this->lookupSnapshot();
        if (DB::getDriverName() === 'sqlite') {
            $query->whereRaw('hn_status_uuid(sr.event_id) = 1');
            $valid .= ' AND hn_status_uuid(sr.request_id) = 1 AND hn_status_uuid(sr.auth_session_id) = 1 AND hn_status_hash(sr.request_hash) = 1';
        } else {
            // These identity columns are native UUID on PostgreSQL; the hash is text.
            $valid .= " AND sr.request_id IS NOT NULL AND sr.auth_session_id IS NOT NULL AND length(sr.request_hash) = 64 AND sr.request_hash !~ '[^a-f0-9]'";
        }

        return [$this->exists((clone $query)->whereRaw($valid)->selectRaw('1')),
            $this->exists((clone $query)->whereRaw("NOT COALESCE(($valid), false)")->selectRaw('1'))];
    }

    private function same(string $left, string $right): string
    {
        return DB::getDriverName() === 'pgsql' ? "$left IS NOT DISTINCT FROM $right" : "$left IS $right";
    }

    private function uuidReference(string $column): string
    {
        return DB::getDriverName() === 'pgsql'
            ? "CASE WHEN $column ~* '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$' THEN CAST($column AS UUID) ELSE NULL END"
            : $column;
    }

    private function lookupSnapshot(): string
    {
        if (DB::getDriverName() === 'sqlite') {
            return 'hn_status_lookup_snapshot(sr.target_snapshot, sr.target_type, sr.target_id, sr.sku_id, CAST(sg._sg_wh AS TEXT)) = 1';
        }
        // Soft validation protects malformed persisted JSON from aborting the read transaction.
        $json = "(CASE WHEN pg_input_is_valid(sr.target_snapshot, 'jsonb') THEN CAST(sr.target_snapshot AS JSONB) ELSE '{}'::jsonb END)";
        $path = "'/api/v1/mini-app/catalog/' || CASE WHEN sr.target_type = 'ITEM' THEN 'items/' ELSE 'skus/' END || COALESCE(CAST(sr.target_id AS TEXT), '')";

        return "jsonb_typeof($json) = 'object' AND ".$this->same("$json->>'id'", 'CAST(sr.target_id AS TEXT)')
            .' AND '.$this->same("$json->>'kind'", 'sr.target_type').' AND '.$this->same("$json->>'skuId'", 'CAST(sr.sku_id AS TEXT)')
            ." AND $json->>'warehouseId' = CAST(sg._sg_wh AS TEXT) AND $json#>>'{readTarget,method}' = 'GET'"
            ." AND $json#>>'{readTarget,url}' = ($path) AND $json#>>'{readTarget,requiredQuery,warehouse_id}' = CAST(sg._sg_wh AS TEXT)";
    }

    private function lookupBatch(array $scope): string
    {
        $parts = [];
        foreach (['scan_batch', 'scan_batches'] as $table) {
            if (! $this->supports($table, ['scan_batch_id', 'warehouse_id', 'source_type'])) {
                continue;
            }
            $query = DB::table($table.' as lb')->whereRaw('lb.scan_batch_id = ('.$this->uuidReference('sg.owner_id').')')
                ->whereColumn('lb.warehouse_id', 'sg._sg_wh')->where('lb.source_type', 'LOOKUP');
            $this->isolate($query, $table, 'lb', $scope);
            $parts[] = $this->exists($query->selectRaw('1'));
        }

        return $parts === [] ? '0 = 1' : implode(' OR ', $parts);
    }

    public function membership(Builder $query): string
    {
        $hash = hash_init('sha256');
        $columns = ['activity_id', '_sg_owner_version', '_sg_owner_status', '_sg_latest_id', '_sg_handoff_state', '_sg_submitted', '_sg_record_version', '_sg_unknown_for'];
        $rows = (clone $query)->where('source', 'DOCUMENT')->select($columns)->reorder('activity_id');
        if (DB::getDriverName() === 'pgsql') {
            $cursor = 'r1_member_'.bin2hex(random_bytes(6));
            DB::statement('DECLARE "'.$cursor.'" NO SCROLL CURSOR FOR '.$rows->toRawSql());
            $failure = null;
            try {
                do {
                    $batch = DB::select('FETCH FORWARD 256 FROM "'.$cursor.'"');
                    foreach ($batch as $row) {
                        hash_update($hash, json_encode((array) $row, JSON_THROW_ON_ERROR)."\n");
                    }
                } while (count($batch) === 256);
            } catch (Throwable $error) {
                $failure = $error;
                throw $error;
            } finally {
                try {
                    DB::statement('CLOSE "'.$cursor.'"');
                } catch (Throwable $closeError) {
                    // An aborted transaction closes portals on rollback; preserve the original read error.
                    if ($failure === null) {
                        throw $closeError;
                    }
                }
            }
        } else {
            // SQLite steps the statement lazily; no PDO all-row buffer or repeated aggregate query.
            foreach ($rows->cursor() as $row) {
                hash_update($hash, json_encode((array) $row, JSON_THROW_ON_ERROR)."\n");
            }
        }

        return hash_final($hash);
    }

    public function metadata(Builder $unfilteredGroup, array $context): array
    {
        $selected = $context['selected'];
        $uncertain = clone $unfilteredGroup;
        if ($selected === 'ALL') {
            $uncertain->where(fn (Builder $q) => $q->whereNotNull('_sg_unknown_for')->orWhere('_sg_state', 'SOURCE_UNAVAILABLE'));
        } else {
            $uncertain->where('_sg_unknown_for', $selected);
        }
        $unknown = $uncertain->count();
        $adaptersComplete = ! collect($context['options'])->contains(fn ($option) => $option['applicability'] === 'SOURCE_UNAVAILABLE');
        $businessSources = ['INBOUND' => 'DOCUMENT', 'OUTBOUND' => 'DOCUMENT', 'WARRANTY' => 'WARRANTY', 'NFC' => 'NFC', 'SCAN' => 'SCAN'];
        $relevant = array_filter(array_keys($context['sources']), fn ($source) => ($context['scope']['source'] === 'ALL' || $context['scope']['source'] === $source)
            && ($context['scope']['business'] === 'ALL' || ($businessSources[$context['scope']['business']] ?? null) === $source));
        $baseComplete = ! collect($relevant)->contains(fn ($source) => in_array($context['sources'][$source]['status'], ['UNAVAILABLE', 'PARTIAL'], true));
        $complete = $selected === 'ALL' ? $baseComplete : $unknown === 0;

        return ['status_filter_contract' => self::CONTRACT, 'status_filter_revision' => self::REVISION,
            'status_group_selection' => $selected, 'status_group_scope' => $context['scope'], 'status_group_options' => $context['options'],
            'status_group_coverage' => ['total_complete' => $complete, 'classification_complete' => $unknown === 0 && ($selected !== 'ALL' || $adaptersComplete),
                'unknown_activity_count' => $unknown, 'total_semantics' => $selected === 'ALL' ? 'AUTHORIZED_RAW_ACTIVITY_COUNT' : 'VERIFIED_GROUP_ACTIVITY_COUNT',
                'source_failure_policy' => 'FAIL_CLOSED_FOR_REQUIRED_GROUP_SOURCE'],
            'status_group_membership_revision' => $this->membership($unfilteredGroup)];
    }

    public function project(object $row, array $scope, string $observed): array
    {
        $kind = $row->_sg_kind;
        $sources = match ($kind) {
            'CURRENT_WEB_SUBMISSION' => ['mini_app_web_post_handoffs.stock_document_id/source/warehouse_id/submitted_at/document_version_at_record', 'stock_documents.status/version', 'document_status_history.created_at/id'],
            'STOCK_POST_EVENT' => ['document_status_history.to_status/action', 'stock_movements.stock_document_id/stock_document_line_id/warehouse_id/qty_delta', 'stock_document_lines.id/stock_document_id/product_id'],
            'WARRANTY_PROCESSING_EVENT' => ['warranty_event.to_status', 'warranty_case_warehouse_owners.warehouse_id'],
            'NFC_ASSIGNMENT_EVENT' => ['audit_log.action/result/object_id', 'physical_codes.nfc_warehouse_id'],
            'SCAN_ACCEPTANCE' => [$row->source_table.'.result_status/scan_batch_id'],
            'LOOKUP_OBSERVATION' => ['mini_app_lookup_scan_receipts.state/session_id/event_id/warehouse_id/actor_id/target_snapshot', 'scan_record_events.scan_batch_id/result_status', 'scan_batches.source_type/source_id/created_by'],
            default => [],
        };
        $basis = match ($kind) {
            'CURRENT_WEB_SUBMISSION' => 'CURRENT_OWNER_STATE_AT_RESPONSE_SNAPSHOT_ANCHORED_TO_VERIFIED_LATEST_ACTIVITY_NOT_HISTORICAL_EVENT_STATUS',
            'STOCK_POST_EVENT' => 'VERIFIED_HISTORICAL_STOCK_POST_EVENT', 'WARRANTY_PROCESSING_EVENT' => 'HISTORICAL_EVENT_TO_STATE_NOT_CURRENT_CASE_STATE',
            'NFC_ASSIGNMENT_EVENT' => 'HISTORICAL_SUCCESSFUL_ASSIGNMENT_EVENT_NOT_CURRENT_TAG_STATE', 'SCAN_ACCEPTANCE' => 'EXPLICIT_SCAN_ACCEPTANCE_EVENT',
            'LOOKUP_OBSERVATION' => 'PERSISTED_AUTHENTICATED_LOOKUP_OBSERVATION_NOT_STOCK_ACCEPTANCE', default => null,
        };
        $data = ['status_group_evidence' => ['contract' => self::CONTRACT, 'mapping_revision' => self::REVISION,
            'groups' => $row->_sg_key === null ? [] : [$row->_sg_key], 'classification_status' => $row->_sg_state,
            'kind' => $kind, 'basis' => $basis, 'source_fields' => $sources, 'observed_at' => $observed,
            'current_owner_version' => $row->_sg_owner_version === null ? null : (int) $row->_sg_owner_version,
            'latest_activity_id' => $row->_sg_latest_id]];
        if ($row->source === 'DOCUMENT' && $scope['documentsRead'] && $row->_sg_latest_id !== null
            && $row->_sg_owner_version !== null && (int) $row->_sg_owner_version >= 1 && $row->_sg_handoff_state !== null) {
            $availability = $row->_sg_handoff_state;
            $waiting = in_array($row->_sg_owner_status, ['DRAFT', 'SCANNING'], true) ? true
                : (in_array($row->_sg_owner_status, ['POSTED', 'CANCELLED'], true) ? false : null);
            $data['document_web_handoff'] = ['contract' => 'p08-document-web-handoff-v1', 'document_id' => $row->owner_id,
                'warehouse_id' => $scope['warehouse_id'], 'business' => $row->business, 'latest_activity_id' => $row->_sg_latest_id,
                'canonical_status' => $row->_sg_owner_status, 'current_document_version' => (int) $row->_sg_owner_version,
                'availability' => $availability, 'current_waiting_for_web' => match ($availability) {
                    'RECORDED' => $waiting, 'NOT_ESTABLISHED' => false, default => null
                },
                'submitted_at' => $availability === 'RECORDED' ? HistoryTimestamp::utc($row->_sg_submitted) : null,
                'document_version_at_record' => $availability === 'RECORDED' ? (int) $row->_sg_record_version : null,
                'source' => 'mini_app_web_post_handoffs+stock_documents.status', 'semantics' => 'PERSISTED_SUBMISSION_INTENT_NOT_WEB_DELIVERY_ACK',
                'stock_effect' => 'READ_ONLY_PROJECTION'];
        }

        return $data;
    }

    private function columns(string $table): array
    {
        return $this->columns[$table] ??= Schema::hasTable($table) ? Schema::getColumnListing($table) : [];
    }

    private function supports(string $table, array $columns): bool
    {
        return array_diff($columns, $this->columns($table)) === [];
    }

    private function isolate(Builder $query, string $table, string $alias, array $scope): void
    {
        foreach (['tenant_id', 'org_id', 'organization_id'] as $field) {
            if (in_array($field, $this->columns($table), true)) {
                if (empty($scope['dimensions'][$field])) {
                    ApiError::abort(503, 'HISTORY_TENANCY_UNRESOLVED', 'Chưa xác minh tenant của nguồn nhóm.');
                }
                $query->where($alias.'.'.$field, $scope['dimensions'][$field]);
            }
        }
    }

    private function utcExpression(string $table, string $alias, string $column): string
    {
        if (DB::getDriverName() === 'sqlite') {
            return "hn_status_utc($alias.$column)";
        }
        $type = strtolower(Schema::getColumnType($table, $column));

        return match ($type) {
            'timestamp', 'timestamp without time zone' => "$alias.$column",
            'timestamptz', 'timestamp with time zone' => "($alias.$column AT TIME ZONE 'UTC')", default => 'NULL'
        };
    }

    private function scalar(Builder $query): string
    {
        return '('.$query->toRawSql().')';
    }

    private function exists(Builder $query): string
    {
        return 'EXISTS '.$this->scalar($query);
    }
}
