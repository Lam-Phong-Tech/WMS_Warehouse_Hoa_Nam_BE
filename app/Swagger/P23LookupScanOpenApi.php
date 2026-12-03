<?php

namespace App\Swagger;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'P23LookupObservation', required: ['warehouse_id', 'session_id', 'raw_code', 'input_method', 'code_type', 'device_timing'], properties: [
    new OA\Property(property: 'warehouse_id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'session_id', type: 'string', format: 'uuid', description: 'Generated once and journaled with original request identity, never an auth-session or existing batch takeover.'),
    new OA\Property(property: 'raw_code', type: 'string', maxLength: 512, description: 'Safe exact registered item/serial/SKU or HN1 composite. No URLs, credentials or customer payloads.'),
    new OA\Property(property: 'input_method', type: 'string', enum: ['CAMERA', 'MANUAL', 'HARDWARE', 'IMAGE']),
    new OA\Property(property: 'code_type', type: 'string', nullable: true, enum: ['QR', 'BARCODE'], description: 'Client-reported observed format; null if unknown, never invent QR for manual input.'),
    new OA\Property(property: 'device_timing', type: 'object', required: ['started_at', 'decoded_at', 'ended_at'], properties: [
        new OA\Property(property: 'started_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'decoded_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'ended_at', type: 'string', format: 'date-time'),
    ], description: 'Explicit-offset RFC3339, max six fractional digits; ordered, max 30 minutes, start no older than 24h, end no more than 5 minutes future. Persisted as client-reported, NOT server/hardware attestation.'),
], additionalProperties: false)]
#[OA\Schema(schema: 'P23LookupReceipt', required: ['state', 'request_id', 'session_id', 'event_id', 'warehouse_id', 'version', 'recorded_at', 'error_code', 'retry_policy', 'stock_effect'], properties: [
    new OA\Property(property: 'state', type: 'string', enum: ['SUCCEEDED', 'REJECTED', 'PROCESSING', 'UNKNOWN']),
    new OA\Property(property: 'request_id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'session_id', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: 'event_id', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: 'warehouse_id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'version', type: 'integer', nullable: true),
    new OA\Property(property: 'recorded_at', type: 'string', format: 'date-time', nullable: true),
    new OA\Property(property: 'error_code', type: 'string', nullable: true),
    new OA\Property(property: 'retry_policy', type: 'string', enum: ['CHECK_ONLY']),
    new OA\Property(property: 'stock_effect', type: 'string', enum: ['NONE']),
])]
#[OA\Post(path: '/api/v1/mini-app/scan-sessions/lookup', operationId: 'p23RecordLookupObservation', tags: ['22. Mini App'],
    summary: 'Atomically persist one authenticated lookup observation with a durable receipt',
    description: 'Wire mini-app-lookup-scan-v1 / lookup-scan-record-r1 unchanged; owner revision lookup-shift-owner-r2. Fresh actor, stable family, selected warehouse, history.read, inventory.view, sku.view and inventory.trace; ITEM also requires item_instance.view. Tracked P14 keeps the original shift/request headers and verifies durable terminal native receipts; it never exempts this writer from fencing. No stock mutation or document creation. Missing receipt remains UNKNOWN/CHECK_ONLY. lookup-intent-isolation-v1 allows only explicitly independent new observations while preserving the unresolved intent and local END pending state. Same-request recovery is NOT active. data.target contains kind,id,sku_id,read_target.',
    security: [['bearerAuth' => []]], parameters: [
        new OA\Parameter(name: 'X-Lookup-Scan-Contract', in: 'header', required: true, schema: new OA\Schema(type: 'string', enum: ['mini-app-lookup-scan-v1'])),
        new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        new OA\Parameter(name: 'X-Request-ID', in: 'header', required: true, description: 'Same UUID as original Idempotency-Key.', schema: new OA\Schema(type: 'string', format: 'uuid')),
    ], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/P23LookupObservation')),
    responses: [new OA\Response(response: 201, description: 'SUCCEEDED receipt in data.receipt; exact same successful replay remains 201 with Idempotent-Replay:true.'),
        new OA\Response(response: 401, description: 'Expired/replaced/revoked auth family'), new OA\Response(response: 403, description: 'Permission or scope denied'),
        new OA\Response(response: 404, description: 'Unresolvable target, durable REJECTED after valid admission'),
        new OA\Response(response: 409, description: 'Key/body/session/owner conflict; original receipt is never overwritten'),
        new OA\Response(response: 422, description: 'Invalid observation; durable REJECTED after valid scope and identity admission'),
        new OA\Response(response: 428, description: 'Missing original contract or request identity'),
        new OA\Response(response: 503, description: 'Schema/source not ready; not a terminal failure or licence to replay')])]
#[OA\Get(path: '/api/v1/mini-app/scan-sessions/lookup/requests/{requestId}', operationId: 'p23ReadLookupReceipt', tags: ['22. Mini App'],
    summary: 'Read original lookup receipt by exact owner, stable family and warehouse',
    description: 'No row or foreign owner/family returns UNKNOWN/CHECK_ONLY without exposing another owner. Never infer not committed, create a new key/session, or blindly repeat POST. P23 history reads are not a replacement for this receipt.',
    security: [['bearerAuth' => []]], parameters: [
        new OA\Parameter(name: 'X-Lookup-Scan-Contract', in: 'header', required: true, schema: new OA\Schema(type: 'string', enum: ['mini-app-lookup-scan-v1'])),
        new OA\Parameter(name: 'requestId', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        new OA\Parameter(name: 'warehouse_id', in: 'query', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
    ], responses: [new OA\Response(response: 200, description: 'data.receipt has SUCCEEDED/REJECTED/PROCESSING/UNKNOWN; data.target only for successful original resolution'),
        new OA\Response(response: 401, description: 'Unauthenticated/expired/revoked'), new OA\Response(response: 403, description: 'Permission denied'),
        new OA\Response(response: 409, description: 'Warehouse context changed'), new OA\Response(response: 422, description: 'Invalid query'),
        new OA\Response(response: 428, description: 'Contract required'), new OA\Response(response: 503, description: 'Source unavailable')])]
final class P23LookupScanOpenApi {}
