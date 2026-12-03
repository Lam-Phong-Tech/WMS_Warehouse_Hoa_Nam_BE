<?php

namespace Modules\Warehouse\Support;

use App\Support\ApiError;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Optional, page-batched enrichment. Never infer an actor or batch from a clock/session. */
final class P08EventEvidence
{
    public const CONTRACT = 'p08-event-evidence-v1';

    public const REVISION = 'p08-event-evidence-r1';

    private array $columns = [];

    private function supports(string $table, array $columns): bool
    {
        return array_diff($columns, $this->columns[$table] ??= Schema::getColumnListing($table)) === [];
    }

    private function isolate(Builder $query, string $table, string $alias, array $scope): void
    {
        $this->supports($table, []);
        foreach (['tenant_id', 'org_id', 'organization_id'] as $field) {
            if (in_array($field, $this->columns[$table], true)) {
                if (empty($scope['dimensions'][$field])) {
                    ApiError::abort(503, 'HISTORY_TENANCY_UNRESOLVED', 'Chưa xác minh được tổ chức của nguồn bổ sung lịch sử.');
                }
                $query->where($alias.'.'.$field, $scope['dimensions'][$field]);
            }
        }
    }

    public function read(array $rows, array $scope, string $observedAt): array
    {
        $result = [];
        $documents = [];
        $docIds = array_values(array_unique(array_map(fn (object $row): string => (string) $row->event_id,
            array_filter($rows, fn (object $row): bool => $row->source === 'DOCUMENT'))));
        if ($docIds !== [] && $this->supports('document_status_history', ['id', 'stock_document_id'])
            && $this->supports('stock_documents', ['id', 'doc_type', 'src_warehouse_id', 'dst_warehouse_id', 'deleted_at'])) {
            $q = DB::table('document_status_history as e')->join('stock_documents as d', 'd.id', '=', 'e.stock_document_id')
                ->whereIn('e.id', $docIds)->whereNull('d.deleted_at')
                ->where(function (Builder $owned) use ($scope): void {
                    $owned->whereRaw('1 = 0');
                    foreach (['receipt' => 'dst_warehouse_id', 'issue' => 'src_warehouse_id'] as $type => $field) {
                        if ($scope['documentRights'][$type] ?? false) {
                            $owned->orWhere(fn (Builder $part): Builder => $part->where('d.doc_type', $type)->where('d.'.$field, $scope['warehouse_id']));
                        }
                    }
                });
            $this->isolate($q, 'document_status_history', 'e', $scope);
            $this->isolate($q, 'stock_documents', 'd', $scope);
            $documents = $q->get(['e.id', 'e.stock_document_id',
                $this->supports('document_status_history', ['changed_by']) ? 'e.changed_by' : DB::raw('NULL as changed_by'),
                $this->supports('document_status_history', ['note']) ? 'e.note as event_note' : DB::raw('NULL as event_note'),
                'd.doc_type', $this->supports('stock_documents', ['note']) ? 'd.note as owner_note' : DB::raw('NULL as owner_note'),
                $this->supports('stock_documents', ['version']) ? 'd.version as owner_version' : DB::raw('NULL as owner_version')])->keyBy('id')->all();
        }
        $batches = $this->batches($documents, $scope);
        $scanActors = $this->scanActors($rows, $scope);
        foreach ($rows as $row) {
            $fields = ['actorId' => null, 'actorName' => null, 'note' => null, 'ownerNote' => null,
                'scanSessionId' => null, 'scanSessionReadTarget' => null, 'fieldSources' => []];
            foreach (['actorId', 'actorName', 'note', 'ownerNote', 'scanSessionId'] as $key) {
                $fields['fieldSources'][$key] = ['status' => 'NOT_SUPPORTED_FOR_SOURCE', 'source' => null];
            }
            if ($row->source === 'DOCUMENT') {
                $doc = $documents[$row->event_id] ?? null;
                if ($doc === null || (string) $doc->stock_document_id !== (string) $row->owner_id) {
                    foreach (array_keys($fields['fieldSources']) as $key) {
                        $fields['fieldSources'][$key] = ['status' => 'SOURCE_UNAVAILABLE_OR_PARENT_NOT_READABLE', 'source' => null];
                    }
                } else {
                    $fields['actorId'] = $doc->changed_by;
                    $fields['fieldSources']['actorId'] = ['status' => ! $this->supports('document_status_history', ['changed_by']) ? 'NOT_RECORDED_IN_SOURCE_SCHEMA'
                        : ($doc->changed_by === null ? 'NOT_RECORDED_IN_EVENT' : 'PERSISTED_EVENT_ACTOR'),
                        'source' => $this->supports('document_status_history', ['changed_by']) ? 'document_status_history.changed_by' : null];
                    $fields['note'] = $scope['documentsRead'] ? $this->text($doc->event_note) : null;
                    $fields['fieldSources']['note'] = ['status' => ! $scope['documentsRead'] ? 'REDACTED_OWNER_PERMISSION'
                        : (! $this->supports('document_status_history', ['note']) ? 'NOT_RECORDED_IN_SOURCE_SCHEMA'
                            : ($fields['note'] === null ? 'NOT_RECORDED_IN_EVENT' : 'PERSISTED_EVENT_NOTE')),
                        'source' => $this->supports('document_status_history', ['note']) ? 'document_status_history.note' : null];
                    $fields['ownerNote'] = $scope['documentsRead'] ? $this->text($doc->owner_note) : null;
                    $fields['fieldSources']['ownerNote'] = ['status' => ! $scope['documentsRead'] ? 'REDACTED_OWNER_PERMISSION'
                        : (! $this->supports('stock_documents', ['note']) ? 'NOT_RECORDED_IN_SOURCE_SCHEMA'
                            : ($fields['ownerNote'] === null ? 'NOT_RECORDED' : 'CURRENT_OWNER_VALUE_NOT_EVENT_SNAPSHOT')),
                        'source' => $this->supports('stock_documents', ['note']) ? 'stock_documents.note' : null, 'documentId' => (string) $doc->stock_document_id,
                        'version' => $doc->owner_version === null ? null : (int) $doc->owner_version, 'observedAt' => $observedAt];
                    $links = array_keys($batches['links'][(string) $doc->stock_document_id] ?? []);
                    $state = ! $scope['rights']['SCAN'] ? 'REDACTED_SOURCE_PERMISSION'
                        : (! $batches['complete'] ? 'BATCH_SOURCE_UNAVAILABLE'
                            : (count($links) > 1 ? 'MULTIPLE_CANONICAL_BATCHES' : (count($links) === 1 ? 'VERIFIED_OWNER_DOCUMENT_BATCH' : 'NO_VERIFIED_BATCH_RELATION')));
                    if ($state === 'VERIFIED_OWNER_DOCUMENT_BATCH') {
                        $fields['scanSessionId'] = $links[0];
                        $fields['scanSessionReadTarget'] = ['method' => 'GET', 'path' => '/api/v1/mini-app/history/scan-sessions/'.$links[0],
                            'query' => ['warehouse_id' => $scope['warehouse_id']]];
                    }
                    $fields['fieldSources']['scanSessionId'] = ['status' => $state,
                        'source' => $state === 'VERIFIED_OWNER_DOCUMENT_BATCH' ? array_values($batches['links'][(string) $doc->stock_document_id][$links[0]]) : null,
                        'relation' => 'BATCH_SOURCE_TYPE_AND_SOURCE_ID_TO_EVENT_OWNER_NOT_EVENT_FK_OR_P03_SESSION'];
                }
            } elseif ($row->source === 'SCAN') {
                $actor = $scanActors[$row->activity_id] ?? null;
                $fields['actorId'] = $actor?->actor_id;
                $fields['fieldSources']['actorId'] = ['status' => $fields['actorId'] === null ? 'NOT_RECORDED_IN_EVENT_OR_SOURCE' : 'PERSISTED_EVENT_ACTOR',
                    'source' => $actor === null ? null : $row->source_table.'.actor_id'];
                // The base P08 projection already joins the event to its warehouse-scoped batch.
                $fields['scanSessionId'] = (string) $row->owner_id;
                $fields['scanSessionReadTarget'] = ['method' => 'GET', 'path' => '/api/v1/mini-app/history/scan-sessions/'.$row->owner_id,
                    'query' => ['warehouse_id' => $scope['warehouse_id']]];
                $fields['fieldSources']['scanSessionId'] = ['status' => 'PERSISTED_EVENT_BATCH', 'source' => $row->source_table.'.scan_batch_id'];
            }
            $result[$row->activity_id] = $fields;
        }
        $this->names($result, $scope);

        return $result;
    }

    private function scanActors(array $rows, array $scope): array
    {
        $found = [];
        if (! $scope['rights']['SCAN']) {
            return $found;
        }
        foreach ([['scan_events', 'scan_batch', 'id'], ['scan_record_events', 'scan_batches', 'scan_event_id']] as [$events, $batches, $id]) {
            $selected = array_filter($rows, fn (object $row): bool => $row->source === 'SCAN' && $row->source_table === $events);
            if ($selected === [] || ! $this->supports($events, [$id, 'scan_batch_id', 'actor_id'])
                || ! $this->supports($batches, ['scan_batch_id', 'warehouse_id'])) {
                continue;
            }
            $q = DB::table($events.' as e')->join($batches.' as b', 'b.scan_batch_id', '=', 'e.scan_batch_id')
                ->whereIn('e.'.$id, array_map(fn (object $row): string => (string) $row->event_id, $selected))
                ->where('b.warehouse_id', $scope['warehouse_id']);
            $this->isolate($q, $events, 'e', $scope);
            $this->isolate($q, $batches, 'b', $scope);
            $actors = $q->get(['e.'.$id.' as event_id', 'e.scan_batch_id', 'e.actor_id'])->keyBy('event_id');
            foreach ($selected as $row) {
                $actor = $actors[$row->event_id] ?? null;
                if ($actor !== null && (string) $actor->scan_batch_id === (string) $row->owner_id) {
                    $found[$row->activity_id] = $actor;
                }
            }
        }

        return $found;
    }

    private function batches(array $documents, array $scope): array
    {
        if (! $scope['rights']['SCAN'] || $documents === []) {
            return ['links' => [], 'complete' => true];
        }
        $parents = [];
        foreach ($documents as $doc) {
            $parents[(string) $doc->stock_document_id] = strtoupper($doc->doc_type).'_DOCUMENT';
        }
        $found = [];
        $complete = true;
        foreach (['scan_batch', 'scan_batches'] as $table) {
            if (! $this->supports($table, ['scan_batch_id', 'source_type', 'source_id', 'warehouse_id'])) {
                $complete = false;

                continue;
            }
            $q = DB::table($table.' as b')->whereIn('b.source_id', array_keys($parents))->where('b.warehouse_id', $scope['warehouse_id']);
            $this->isolate($q, $table, 'b', $scope);
            foreach ($q->get(['b.scan_batch_id', 'b.source_type', 'b.source_id']) as $batch) {
                if (($parents[(string) $batch->source_id] ?? null) === $batch->source_type) {
                    $found[(string) $batch->source_id][(string) $batch->scan_batch_id][$table] = $table.'.source_type/source_id/warehouse_id';
                }
            }
        }

        return ['links' => $found, 'complete' => $complete];
    }

    private function names(array &$result, array $scope): void
    {
        $ids = array_values(array_unique(array_filter(array_column($result, 'actorId'))));
        $names = [];
        $ready = false;
        if ($ids !== [] && $scope['actorDirectoryRead']) {
            $ready = $this->supports('app_user', ['user_id', 'display_name', 'status', 'deleted_at']);
            if ($ready) {
                $q = DB::table('app_user as u')->whereIn('u.user_id', $ids)->where('u.status', 'ACTIVE')->whereNull('u.deleted_at');
                $this->isolate($q, 'app_user', 'u', $scope);
                $names = $q->pluck('u.display_name', 'u.user_id')->all();
            }
        }
        foreach ($result as &$fields) {
            if ($fields['actorId'] === null) {
                $fields['fieldSources']['actorName'] = ['status' => $fields['fieldSources']['actorId']['status'], 'source' => null];

                continue;
            }
            $fields['actorName'] = $this->text($names[$fields['actorId']] ?? null);
            $fields['fieldSources']['actorName'] = ['status' => ! $scope['actorDirectoryRead'] ? 'REDACTED_DIRECTORY_PERMISSION'
                : (! $ready ? 'SOURCE_UNAVAILABLE' : ($fields['actorName'] === null ? 'NOT_RECORDED_OR_DIRECTORY_INACTIVE' : 'CURRENT_DIRECTORY_LABEL_NOT_HISTORICAL_SNAPSHOT')),
                'source' => $scope['actorDirectoryRead'] && $ready ? 'app_user.display_name' : null,
                'identitySource' => $fields['fieldSources']['actorId']['source']];
        }
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
