<?php

namespace Modules\Warehouse\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ApiError;
use App\Traits\ApiResponse;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\AuditLog\Services\DenyAuditRecorder;
use Modules\Auth\Models\User;
use Modules\Warehouse\Http\Middleware\EnsureCanonicalInboundWarehouse;
use Modules\Warehouse\Services\ProductQrPayloadParser;
use Modules\Warehouse\Support\Concerns\ResolvesActor;

class InboundQrLabelController extends Controller
{
    use ApiResponse;
    use ResolvesActor;

    private const TYPES = ['PRODUCT', 'COMPONENT', 'BOX'];

    private const LAYOUTS = [
        'large' => [2, 3],
        'standard' => [3, 5],
        'compact' => [4, 6],
    ];

    public function index(Request $request)
    {
        $warehouseId = $this->warehouseId($request);
        $filters = $request->validate([
            'type' => ['nullable', Rule::in(self::TYPES)],
            'keyword' => ['nullable', 'string', 'max:120'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);
        $query = DB::table('inbound_qr_labels')->where('warehouse_id', $warehouseId);
        if (! empty($filters['type'])) {
            $query->where('label_type', $filters['type']);
        }
        if (($keyword = trim($filters['keyword'] ?? '')) !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($keyword)).'%';
            $query->where(function ($query) use ($pattern): void {
                $query->whereRaw("lower(sku_code) like ? escape '!'", [$pattern])
                    ->orWhereRaw("lower(item_code) like ? escape '!'", [$pattern])
                    ->orWhereRaw("lower(serial) like ? escape '!'", [$pattern]);
            });
        }

        return $this->respondPaginated($query->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 20, ['id', 'sku_id', 'sku_code', 'label_type', 'item_code', 'serial', 'payload', 'printed_at', 'created_at']));
    }

    public function skus(Request $request)
    {
        $this->warehouseId($request);
        $input = $request->validate([
            'type' => ['required', Rule::in(self::TYPES)],
            'keyword' => ['nullable', 'string', 'max:120'],
        ]);
        $terms = preg_split('/\s+/', trim(Str::lower(Str::ascii($input['keyword'] ?? '', 'vi'))), -1, PREG_SPLIT_NO_EMPTY);
        $rows = DB::table('sku')->where('status', 'ACTIVE')
            ->where('sku_type', $input['type'] === 'PRODUCT' ? 'PRODUCT' : 'COMPONENT')
            ->orderBy('sku_code')->select(['sku_id', 'sku_code', 'sku_name'])->cursor();
        $matches = $rows->filter(function ($sku) use ($terms): bool {
            $key = Str::lower(Str::ascii($sku->sku_code.' '.$sku->sku_name, 'vi'));
            foreach ($terms as $term) {
                if (! str_contains($key, $term)) {
                    return false;
                }
            }

            return true;
        })->take(40)->values()->all();

        return $this->respondSuccess($matches);
    }

    public function store(Request $request, ProductQrPayloadParser $parser)
    {
        $warehouseId = $this->warehouseId($request);
        $input = $request->validate([
            'type' => ['required', Rule::in(self::TYPES)],
            'sku_id' => ['required', 'uuid'],
            'item_code' => ['required_unless:type,BOX', 'exclude_if:type,BOX', 'string', 'max:100', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9._:\/\-]*\z/'],
            'serial' => ['required_unless:type,BOX', 'exclude_if:type,BOX', 'string', 'max:100', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9._:\/\-]*\z/'],
            'box_sequence' => ['required_if:type,BOX', 'exclude_unless:type,BOX', 'string', 'regex:/\A[0-9]{1,8}\z/'],
        ]);
        $sku = DB::table('sku')->where('sku_id', $input['sku_id'])
            ->where('status', 'ACTIVE')
            ->where('sku_type', $input['type'] === 'PRODUCT' ? 'PRODUCT' : 'COMPONENT')->first();
        if (! $sku) {
            ApiError::abort(422, 'QR_SKU_UNAVAILABLE', 'SKU đã ngừng sử dụng hoặc không phù hợp với loại mã.');
        }
        $code = strtoupper(trim($sku->sku_code));
        $serial = null;
        if ($input['type'] === 'BOX') {
            $sequence = (int) $input['box_sequence'];
            $item = 'BOX-'.$code.'-'.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
            if ($sequence < 1 || strlen($item) > 100 || ! preg_match('/\ABOX-[A-Z0-9._-]+-[0-9]+\z/', $item)) {
                ApiError::abort(422, 'QR_PAYLOAD_INVALID', 'Mã hộp không hợp lệ.');
            }
            $payload = $item;
        } else {
            $item = strtoupper($input['item_code']);
            $serial = strtoupper($input['serial']);
            $payload = 'HN1|SKU='.$code.'|ITEM='.$item.'|SER='.$serial;
            if (! $parser->parse($payload)->isComposite()) {
                ApiError::abort(422, 'QR_PAYLOAD_INVALID', 'Nội dung mã QR không hợp lệ.');
            }
        }
        $identity = ['warehouse_id' => $warehouseId, 'label_type' => $input['type'], 'sku_id' => $sku->sku_id, 'item_code' => $item];
        $label = $identity + [
            'id' => (string) Str::uuid(),
            'sku_code' => $code,
            'serial' => $serial,
            'payload' => $payload,
            'created_at' => now()->toISOString(),
            'created_by' => $this->actorId(),
            'printed_at' => null,
        ];
        try {
            DB::table('inbound_qr_labels')->insert($label);
        } catch (UniqueConstraintViolationException) {
            $existing = DB::table('inbound_qr_labels')->where($identity)->first();
            if ($existing && $existing->payload === $payload) {
                return $this->respondSuccess($existing);
            }
            ApiError::abort(409, 'QR_ITEM_CONFLICT', 'Mã ITEM đã được dùng cho một serial khác.');
        }

        return $this->respondCreated($label);
    }

    public function printers(Request $request)
    {
        $this->warehouseId($request);

        return $this->respondSuccess(DB::table('printer_configs')->where('status', 'ACTIVE')
            ->where(function ($query): void {
                $query->where('agent_endpoint', '<>', '')->orWhere('inbound_qr_agent_endpoint', '<>', '');
            })
            ->orderBy('printer_name')->get(['id', 'printer_code', 'printer_name', 'supports_inbound_qr_a4'])
            ->map(function ($printer): object {
                $printer->supports_inbound_qr_a4 = (bool) $printer->supports_inbound_qr_a4;

                return $printer;
            }));
    }

    public function print(Request $request)
    {
        $warehouseId = $this->warehouseId($request);
        $actor = $this->actorId();
        $input = $request->validate([
            'job_id' => ['required', 'uuid'],
            'printer_id' => ['required', 'uuid'],
            'layout' => ['required', Rule::in(array_keys(self::LAYOUTS))],
            'label_ids' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'label_ids.*' => ['required', 'uuid', 'distinct'],
        ]);
        $previous = DB::table('inbound_qr_print_jobs')->where('id', $input['job_id'])->first();
        if ($previous) {
            return $this->replay($previous, $input, $warehouseId, $actor);
        }
        $printer = DB::table('printer_configs')->where('id', $input['printer_id'])
            ->where('status', 'ACTIVE')->where('supports_inbound_qr_a4', true)->first();
        $endpoint = $printer ? ($printer->inbound_qr_agent_endpoint ?: $printer->agent_endpoint) : null;
        if (! $endpoint) {
            ApiError::abort(422, 'QR_PRINTER_UNAVAILABLE', 'Máy in chưa hỗ trợ in tem QR A4 hoặc đang ngừng hoạt động.');
        }
        $labels = DB::table('inbound_qr_labels')->where('warehouse_id', $warehouseId)
            ->whereIn('id', $input['label_ids'])->get(['id', 'label_type', 'sku_code', 'item_code', 'serial', 'payload'])->keyBy('id');
        if ($labels->count() !== count($input['label_ids'])) {
            ApiError::abort(404, 'RESOURCE_NOT_FOUND', 'Không tìm thấy mã QR.');
        }
        $job = [
            'id' => $input['job_id'],
            'warehouse_id' => $warehouseId,
            'actor_id' => $actor,
            'printer_id' => $input['printer_id'],
            'layout' => $input['layout'],
            'label_ids' => json_encode($input['label_ids'], JSON_THROW_ON_ERROR),
            'status' => 'SENDING',
            'created_at' => now(),
        ];
        try {
            DB::table('inbound_qr_print_jobs')->insert($job);
        } catch (UniqueConstraintViolationException) {
            return $this->replay(DB::table('inbound_qr_print_jobs')->where('id', $job['id'])->first(), $input, $warehouseId, $actor);
        }

        [$columns, $rows] = self::LAYOUTS[$input['layout']];
        $pages = array_chunk(array_map(fn ($id) => (array) $labels[$id], $input['label_ids']), $columns * $rows);
        try {
            $client = Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(12)
                ->withHeaders(['Idempotency-Key' => $job['id']]);
            $token = config('services.inbound_qr_agent.token');
            if ($token && hash_equals((string) config('services.inbound_qr_agent.endpoint'), $endpoint)) {
                $client->withToken($token);
            }
            $response = $client->post($endpoint, [
                'printer_code' => $printer->printer_code,
                'label_size' => 'A4',
                'request_id' => $this->currentRequestId(),
                'job_id' => $job['id'],
                'label' => ['template' => 'INBOUND_QR_A4', 'columns' => $columns, 'rows' => $rows, 'pages' => $pages],
            ]);
            if ($response->successful()
                && $response->json('success') === true
                && $response->json('job_id') === $job['id']) {
                $this->setJobStatus($job['id'], 'ACCEPTED');

                return $this->respondAccepted($job['id']);
            }
            if ($response->json('success') === false && $response->json('job_id') === $job['id']) {
                $this->setJobStatus($job['id'], 'REJECTED');
                ApiError::abort(502, 'QR_PRINTER_REJECTED', 'Máy in từ chối lệnh in.');
            }
        } catch (ConnectionException) {
            // A timeout can occur after the agent accepted the job. Never resubmit it automatically.
        }
        $this->setJobStatus($job['id'], 'UNKNOWN');
        ApiError::abort(502, 'QR_PRINT_OUTCOME_UNKNOWN', 'Chưa xác định được kết quả gửi lệnh in. Kiểm tra máy in trước khi gửi lại.');
    }

    public function confirm(Request $request, string $jobId)
    {
        $warehouseId = $this->warehouseId($request);
        $actor = $this->actorId();
        DB::transaction(function () use ($warehouseId, $actor, $jobId): void {
            $job = DB::table('inbound_qr_print_jobs')->where('id', $jobId)
                ->where('warehouse_id', $warehouseId)->where('actor_id', $actor)->lockForUpdate()->first();
            if (! $job) {
                ApiError::abort(404, 'RESOURCE_NOT_FOUND', 'Không tìm thấy lượt in.');
            }
            if ($job->status !== 'ACCEPTED' && $job->status !== 'UNKNOWN') {
                ApiError::abort(409, 'QR_PRINT_NOT_CONFIRMABLE', 'Lượt in chưa thể xác nhận.');
            }
            $time = now();
            DB::table('inbound_qr_labels')->where('warehouse_id', $warehouseId)
                ->whereIn('id', json_decode($job->label_ids, true, flags: JSON_THROW_ON_ERROR))
                ->whereNull('printed_at')->update(['printed_at' => $time, 'printed_by' => $actor]);
            if ($job->confirmed_at === null) {
                DB::table('inbound_qr_print_jobs')->where('id', $jobId)->update(['confirmed_at' => $time]);
            }
        }, 3);

        return $this->respondSuccess(['id' => $jobId]);
    }

    private function warehouseId(Request $request): string
    {
        $id = DB::table('warehouses')->where('code', EnsureCanonicalInboundWarehouse::CANONICAL_WAREHOUSE_CODE)
            ->where('status', 'ACTIVE')->value('id');
        if (! $id) {
            ApiError::abort(409, 'WAREHOUSE_INACTIVE', 'Kho không hoạt động.');
        }
        $user = $request->user('api');
        if ($user instanceof User && ($scope = $user->warehouseScopeIds()) !== null
            && ! in_array((string) $id, $scope, true)) {
            DenyAuditRecorder::dataScopeDenied($request, 'Kho yêu cầu nằm ngoài data scope hiện hành.');
            ApiError::abort(403, 'DATA_SCOPE_DENIED', 'Kho yêu cầu nằm ngoài data scope hiện hành.');
        }

        return (string) $id;
    }

    private function setJobStatus(string $id, string $status): void
    {
        DB::table('inbound_qr_print_jobs')->where('id', $id)->update(['status' => $status]);
    }

    private function respondAccepted(string $id)
    {
        return $this->respondSuccess(['id' => $id, 'status' => 'ACCEPTED']);
    }

    private function replay(object $job, array $input, string $warehouseId, string $actor)
    {
        if ($job->warehouse_id !== $warehouseId || $job->actor_id !== $actor
            || $job->printer_id !== $input['printer_id'] || $job->layout !== $input['layout']
            || json_decode($job->label_ids, true) !== $input['label_ids']) {
            ApiError::abort(409, 'IDEMPOTENCY_CONFLICT', 'Yêu cầu không khớp với lượt in đã ghi nhận.');
        }
        if ($job->status === 'ACCEPTED') {
            return $this->respondAccepted($job->id);
        }
        if ($job->status === 'REJECTED') {
            ApiError::abort(502, 'QR_PRINTER_REJECTED', 'Máy in từ chối lệnh in.');
        }
        if ($job->status === 'UNKNOWN') {
            ApiError::abort(502, 'QR_PRINT_OUTCOME_UNKNOWN', 'Chưa xác định được kết quả gửi lệnh in. Kiểm tra máy in trước khi gửi lại.');
        }
        ApiError::abort(409, 'QR_PRINT_SENDING', 'Lượt in đang được gửi đến máy in.');
    }
}
