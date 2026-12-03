<?php

namespace Modules\Warehouse\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ApiError;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Modules\Auth\Models\RefreshToken;
use Modules\Auth\Models\User;
use Modules\Warehouse\Support\P09WarrantyScope;
use Modules\Warehouse\Support\P23LookupEvidence;

/** One atomic observation and durable owner receipt; never stock admission. */
final class LookupScanSessionController extends Controller
{
    public const CONTRACT = 'mini-app-lookup-scan-v1';

    public const REVISION = 'lookup-scan-record-r1';

    public const OWNER_REVISION = 'lookup-shift-owner-r2';

    public const INTENT_POLICY = 'lookup-intent-isolation-v1';

    public const TABLE = 'mini_app_lookup_scan_receipts';

    public function store(Request $request): JsonResponse
    {
        $this->contract($request);
        if (! $request->isJson() || $request->query() !== [] || strlen($request->getContent()) > 8192) {
            ApiError::abort(422, 'LOOKUP_JSON_BODY_REQUIRED', 'Chỉ nhận body JSON có giới hạn, không nhận query hoặc file.');
        }
        $input = $request->json()->all();
        $minimum = Validator::make($input, ['warehouse_id' => ['required', 'uuid'], 'session_id' => ['required', 'uuid']])->validate();
        $scope = $this->scope($request, strtolower($minimum['warehouse_id']));
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || ! Str::isUuid($key) || $request->header('X-Request-ID') !== $key) {
            ApiError::abort(428, 'LOOKUP_COMMAND_IDENTITY_REQUIRED', 'Giữ cùng UUID ở Idempotency-Key và X-Request-ID.');
        }
        $key = strtolower($key);
        $session = strtolower($minimum['session_id']);
        if (RefreshToken::query()->where('auth_session_id', $session)->orWhere('id', $session)->exists()
            || DB::table('mini_app_drafts')->where('scan_session_id', $session)->exists()) {
            ApiError::abort(409, 'LOOKUP_SESSION_ID_CONFLICT', 'Cần nonce LOOKUP riêng; không dùng phiên đăng nhập hoặc phiên nháp cũ.');
        }
        $hash = self::requestHash($input);
        [$row, $replayed] = DB::transaction(function () use ($request, $scope, $key, $session, $hash, $input): array {
            $existingSession = DB::table(self::TABLE)->where('session_id', $session)->value('request_id');
            if ($existingSession !== null && $existingSession !== $key) {
                ApiError::abort(409, 'LOOKUP_SESSION_ID_CONFLICT', 'Phiên đã thuộc yêu cầu khác; không tạo lượt thay thế.');
            }
            if ($existingSession === null && (DB::table('scan_batches')->where('scan_batch_id', $session)->exists()
                || DB::table('scan_batch')->where('scan_batch_id', $session)->exists())) {
                ApiError::abort(409, 'LOOKUP_SESSION_ID_CONFLICT', 'UUID phiên đã thuộc nguồn khác; không tiếp quản phiên cũ.');
            }
            $inserted = DB::table(self::TABLE)->insertOrIgnore(['request_id' => $key, 'actor_id' => $scope['actor_id'],
                'auth_session_id' => $scope['auth_session_id'], 'warehouse_id' => $scope['warehouse_id'],
                'session_id' => $session, 'request_hash' => $hash, 'state' => 'PROCESSING',
                'recorded_at' => now()->utc()->format('Y-m-d H:i:s.uP')]);
            $row = DB::table(self::TABLE)->where('request_id', $key)->lockForUpdate()->first();
            if ($row === null) {
                ApiError::abort(409, 'LOOKUP_SESSION_ID_CONFLICT', 'Phiên đã được một yêu cầu khác giữ.');
            }
            foreach (['actor_id', 'auth_session_id', 'warehouse_id'] as $field) {
                if ($row->{$field} !== $scope[$field]) {
                    ApiError::abort(409, 'LOOKUP_REQUEST_IDENTITY_CONFLICT', 'Key không khớp owner hoặc phạm vi gốc.');
                }
            }
            if ($row->session_id !== $session || ! hash_equals($row->request_hash, $hash)) {
                ApiError::abort(409, 'LOOKUP_IDEMPOTENCY_CONFLICT', 'Giữ nguyên key, body và phiên của yêu cầu gốc.');
            }
            if (! $inserted) {
                return [$row, true];
            }
            try {
                $values = $this->validateObservation($input);
                $target = app(P06CatalogController::class)->lookupSnapshot($request, $scope['warehouse_id'], $values['raw_code'], $scope);
            } catch (HttpResponseException $exception) {
                $status = $exception->getResponse()->getStatusCode();
                if ($status < 400 || $status >= 500) {
                    throw $exception;
                }
                $body = json_decode($exception->getResponse()->getContent(), true);
                $error = $body['error']['code'] ?? 'LOOKUP_OBSERVATION_REJECTED';
                $allowed = ['LOOKUP_INPUT_INVALID', 'LOOKUP_DEVICE_TIMING_INVALID', 'LOOKUP_CODE_FORMAT_UNSAFE',
                    'LOOKUP_CODE_INVALID', 'LOOKUP_IDENTITY_AMBIGUOUS', 'LOOKUP_IDENTITY_MISMATCH',
                    'LOOKUP_TARGET_NOT_FOUND', 'P06_RESOURCE_NOT_FOUND', 'P06_PERMISSION_DENIED'];
                $error = in_array($error, $allowed, true) ? $error : 'LOOKUP_OBSERVATION_REJECTED';
                DB::table(self::TABLE)->where('request_id', $key)->update(['state' => 'REJECTED', 'error_code' => $error]);
                $row = DB::table(self::TABLE)->where('request_id', $key)->first();
                $body = $this->payload($row);
                DB::table(self::TABLE)->where('request_id', $key)->update(['response_status' => $status, 'response_body' => json_encode($body, JSON_THROW_ON_ERROR)]);

                return [DB::table(self::TABLE)->where('request_id', $key)->first(), false];
            }
            $recorded = CarbonImmutable::parse($row->recorded_at);
            $legacyTime = $recorded->setTimezone('Asia/Ho_Chi_Minh')->format('Y-m-d H:i:s');
            $event = (string) Str::uuid();
            $batchNo = 'LS-'.$recorded->setTimezone('Asia/Ho_Chi_Minh')->format('YmdHis').'-'.strtoupper(str_replace('-', '', $session));
            $actor = User::whereKey($scope['actor_id'])->firstOrFail();
            DB::table('scan_batches')->insert(['scan_batch_id' => $session, 'source_type' => 'LOOKUP',
                'source_id' => null, 'warehouse_id' => $scope['warehouse_id'], 'created_by' => $scope['actor_id'], 'created_at' => $legacyTime]);
            DB::table('scan_record_events')->insert(['scan_event_id' => $event, 'scan_batch_id' => $session,
                'raw_code' => strlen($values['raw_code']) <= 100 ? $values['raw_code'] : '',
                'physical_code_id' => $target['physical_code_id'], 'resolved_object_type' => $target['target_type'],
                'resolved_object_id' => $target['target_id'], 'result_status' => 'RESOLVED', 'created_at' => $legacyTime]);
            DB::table(self::TABLE)->where('request_id', $key)->update(['state' => 'SUCCEEDED', 'event_id' => $event,
                'batch_no' => $batchNo, 'actor_name_snapshot' => P23LookupEvidence::safeName($actor->display_name),
                'raw_code' => $values['raw_code'], 'input_method' => $values['input_method'], 'code_type' => $values['code_type'],
                'device_started_at' => $values['device_timing']['started_at'], 'device_decoded_at' => $values['device_timing']['decoded_at'],
                'device_ended_at' => $values['device_timing']['ended_at'], 'target_type' => $target['target_type'],
                'target_id' => $target['target_id'], 'sku_id' => $target['sku_id'], 'physical_code_id' => $target['physical_code_id'],
                'target_snapshot' => json_encode($target['snapshot'], JSON_THROW_ON_ERROR)]);
            $row = DB::table(self::TABLE)->where('request_id', $key)->first();
            DB::table(self::TABLE)->where('request_id', $key)->update(['response_status' => 201, 'response_body' => json_encode($this->payload($row), JSON_THROW_ON_ERROR)]);

            return [DB::table(self::TABLE)->where('request_id', $key)->first(), false];
        }, 3);

        return $this->reply($request, $row, $replayed);
    }

    public function reconcile(Request $request, string $requestId): JsonResponse
    {
        $this->contract($request);
        if (! in_array(trim($request->getContent()), ['', '[]', '{}'], true) || array_diff(array_keys($request->query()), ['warehouse_id']) !== []) {
            ApiError::abort(422, 'LOOKUP_QUERY_INVALID', 'Đối chiếu chỉ nhận warehouse_id.');
        }
        $input = Validator::make($request->query(), ['warehouse_id' => ['required', 'uuid']])->validate();
        $scope = $this->scope($request, strtolower($input['warehouse_id']));
        $row = DB::table(self::TABLE)->where('request_id', strtolower($requestId))
            ->where('actor_id', $scope['actor_id'])->where('auth_session_id', $scope['auth_session_id'])
            ->where('warehouse_id', $scope['warehouse_id'])->first();

        return $this->reply($request, $row, false, true, strtolower($requestId));
    }

    private function scope(Request $request, string $warehouse): array
    {
        if (! app()->environment('testing') || config('app.url') !== 'https://khohoanamdev.lptech.info.vn') {
            ApiError::abort(503, 'LOOKUP_NOT_ENABLED', 'Ghi phiên tra cứu chỉ được mở trong bản DEV/TEST đã duyệt.');
        }
        if (! Schema::hasTable(self::TABLE)) {
            ApiError::abort(503, 'LOOKUP_SCHEMA_NOT_READY', 'Schema ghi phiên tra cứu chưa sẵn sàng.');
        }
        $scope = app(P08HistoryController::class)->scope($request, ['warehouse_id' => $warehouse]);
        P09WarrantyScope::isolate(DB::table(self::TABLE.' as r'), self::TABLE, 'r', $scope);
        $actor = User::whereKey($scope['actor_id'])->first();
        foreach (['sku.view', 'inventory.view', 'inventory.trace'] as $permission) {
            if ($actor === null || ! $actor->hasPermission($permission)) {
                ApiError::abort(403, 'LOOKUP_PERMISSION_DENIED', 'Không đủ quyền ghi bằng chứng tra cứu.');
            }
        }

        return $scope;
    }

    private function contract(Request $request): void
    {
        if ($request->header('X-Lookup-Scan-Contract') !== self::CONTRACT) {
            ApiError::abort(428, 'LOOKUP_CONTRACT_REQUIRED', 'Cần contract ghi phiên tra cứu.');
        }
    }

    private function validateObservation(array $input): array
    {
        $v = Validator::make($input, ['warehouse_id' => ['required', 'uuid'], 'session_id' => ['required', 'uuid'],
            'raw_code' => ['required', 'string', 'max:512'], 'input_method' => ['required', 'in:CAMERA,MANUAL,HARDWARE,IMAGE'],
            'code_type' => ['present', 'nullable', 'in:QR,BARCODE'], 'device_timing' => ['required', 'array:started_at,decoded_at,ended_at'],
            'device_timing.started_at' => ['required', 'string'], 'device_timing.decoded_at' => ['required', 'string'],
            'device_timing.ended_at' => ['required', 'string']]);
        if ($v->fails() || array_diff(array_keys($input), ['warehouse_id', 'session_id', 'raw_code', 'input_method', 'code_type', 'device_timing']) !== []) {
            ApiError::abort(422, 'LOOKUP_INPUT_INVALID', 'Trường quan sát thiếu hoặc ngoài contract.');
        }
        $values = $v->validated();
        $times = [];
        foreach ($values['device_timing'] as $name => $value) {
            if (strlen($value) > 40 || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/D', $value)
                || date_parse($value)['warning_count'] > 0 || date_parse($value)['error_count'] > 0) {
                ApiError::abort(422, 'LOOKUP_DEVICE_TIMING_INVALID', 'Giờ thiết bị cần RFC3339 có offset rõ ràng.');
            }
            $times[$name] = CarbonImmutable::parse($value)->utc();
            $values['device_timing'][$name] = $times[$name]->format('Y-m-d H:i:s.uP');
        }
        if ($times['started_at'] > $times['decoded_at'] || $times['decoded_at'] > $times['ended_at']
            || $times['started_at']->diffInSeconds($times['ended_at']) > 1800
            || $times['ended_at'] > now()->addMinutes(5) || $times['started_at'] < now()->subDay()) {
            ApiError::abort(422, 'LOOKUP_DEVICE_TIMING_INVALID', 'Khoảng giờ thiết bị không hợp lệ hoặc ngoài cửa sổ tiếp nhận.');
        }

        return $values;
    }

    public static function requestHash(array $input): string
    {
        return hash('sha256', json_encode(self::canonical($input), JSON_THROW_ON_ERROR));
    }

    private static function canonical(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as &$entry) {
            if (is_array($entry)) {
                $entry = self::canonical($entry);
            }
        }

        return $value;
    }

    private function payload(object $row): array
    {
        return ['success' => $row->state === 'SUCCEEDED',
            ...($row->state === 'REJECTED' ? ['error_code' => $row->error_code,
                'error' => ['code' => $row->error_code, 'details' => []], 'message' => 'Lượt tra cứu đã bị từ chối; giữ biên nhận gốc.'] : []),
            'data' => ['receipt' => [
                'state' => $row->state, 'request_id' => $row->request_id, 'session_id' => $row->session_id,
                'event_id' => $row->event_id, 'warehouse_id' => $row->warehouse_id, 'version' => 1,
                'recorded_at' => CarbonImmutable::parse($row->recorded_at)->utc()->toISOString(),
                'error_code' => $row->error_code, 'retry_policy' => 'CHECK_ONLY', 'stock_effect' => 'NONE'],
                'target' => $row->state !== 'SUCCEEDED' ? null : ['kind' => $row->target_type, 'id' => $row->target_id,
                    'sku_id' => $row->sku_id, 'read_target' => ['method' => 'GET',
                        'url' => '/api/v1/mini-app/catalog/'.($row->target_type === 'ITEM' ? 'items/' : 'skus/').$row->target_id,
                        'requiredQuery' => ['warehouse_id' => $row->warehouse_id]]]]];
    }

    private function reply(Request $request, ?object $row, bool $replay, bool $get = false, ?string $key = null): JsonResponse
    {
        $body = $row?->response_body !== null ? json_decode($row->response_body, true, 32, JSON_THROW_ON_ERROR)
            : ['success' => true, 'data' => ['receipt' => ['state' => $row?->state ?? 'UNKNOWN',
                'request_id' => $row?->request_id ?? $key, 'session_id' => $row?->session_id,
                'event_id' => $row?->event_id, 'warehouse_id' => $row?->warehouse_id ?? $request->query('warehouse_id'),
                'version' => $row === null ? null : 1, 'recorded_at' => null, 'error_code' => null,
                'retry_policy' => 'CHECK_ONLY', 'stock_effect' => 'NONE'], 'target' => null]];
        $body['meta'] = ['contract' => self::CONTRACT, 'revision' => self::REVISION,
            'owner_revision' => self::OWNER_REVISION, 'intent_isolation_contract' => self::INTENT_POLICY,
            'request_id' => $request->attributes->get('request_id'), 'timestamp' => now()->utc()->toISOString()];
        if ($row?->target_type === 'ITEM') {
            $actor = User::whereKey($row->actor_id)->first();
            if ($actor === null || ! $actor->hasPermission('item_instance.view')) {
                $body['data']['target'] = null;
                $body['meta']['target_availability'] = 'REDACTED_PERMISSION';
            }
        }

        $response = response()->json($body, $get ? 200 : ($row?->response_status ?? 202))
            ->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options', 'nosniff')
            ->header('Idempotent-Replay', $replay ? 'true' : 'false')
            ->setVary(['Authorization', 'Origin', 'X-Lookup-Scan-Contract']);

        return $response->setEtag(hash('sha256', $response->getContent()));
    }
}
