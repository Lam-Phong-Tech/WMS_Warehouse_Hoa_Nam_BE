<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Warehouse\Models\Sku;
use Tests\Feature\Concerns\PreparesOutboundFixtures;
use Tests\TestCase;

class InboundQrLabelsTest extends TestCase
{
    use PreparesOutboundFixtures;
    use RefreshDatabase;

    private const PATH = '/api/v1/inbound-qr-labels';

    public function test_generates_canonical_codes_and_lists_by_type_without_stock_writes(): void
    {
        $headers = $this->superAdminHeaders();
        $this->warehouseFixture();
        $product = $this->productSkuFixture('DSM17-100B');
        $product->update(['sku_name' => 'Máy mài góc']);
        $component = Sku::create([
            'sku_code' => 'COMP-QRA4', 'sku_name' => 'Chổi than',
            'sku_type' => 'COMPONENT', 'unit' => 'cai', 'status' => 'ACTIVE',
        ]);
        $this->getJson(self::PATH.'/skus?type=PRODUCT&keyword=may%20mai', $headers)
            ->assertOk()->assertJsonPath('data.0.sku_code', 'DSM17-100B');
        $data = ['type' => 'PRODUCT', 'sku_id' => $product->sku_id, 'item_code' => '012403178740', 'serial' => '012403178740'];
        $label = $this->postJson(self::PATH, $data, $headers)->assertCreated()
            ->assertJsonPath('data.payload', 'HN1|SKU=DSM17-100B|ITEM=012403178740|SER=012403178740')
            ->assertJsonPath('data.printed_at', null)->json('data.id');
        $this->postJson(self::PATH, $data, $headers)->assertOk()->assertJsonPath('data.id', $label);
        $this->postJson(self::PATH, array_replace($data, ['serial' => 'different']), $headers)->assertConflict();
        $this->postJson(self::PATH, array_replace($data, ['item_code' => 'X|SER=Y']), $headers)->assertUnprocessable();
        $this->postJson(self::PATH, ['type' => 'BOX', 'sku_id' => $component->sku_id, 'box_sequence' => '1'], $headers)
            ->assertCreated()->assertJsonPath('data.payload', 'BOX-COMP-QRA4-0001');
        $this->postJson(self::PATH, array_replace($data, ['type' => 'COMPONENT', 'sku_id' => $component->sku_id]), $headers)
            ->assertCreated()->assertJsonPath('data.payload', 'HN1|SKU=COMP-QRA4|ITEM=012403178740|SER=012403178740');
        $this->getJson(self::PATH.'?type=BOX&keyword=COMP', $headers)
            ->assertOk()->assertJsonPath('meta.total', 1);
        $this->assertDatabaseCount('stock_documents', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_dispatches_multiple_pages_once_and_confirms_only_selected_labels(): void
    {
        $headers = $this->superAdminHeaders();
        $this->warehouseFixture();
        $sku = $this->productSkuFixture('TEST-QRA4');
        $printer = $this->postJson('/api/v1/printer-configs', [
            'printer_code' => 'TEST-A4', 'printer_name' => 'A4 warehouse',
            'agent_endpoint' => 'https://printer.test/print', 'supports_inbound_qr_a4' => true,
        ], $headers)->assertCreated()->json('data.id');
        $this->getJson(self::PATH.'/printers', $headers)->assertOk()
            ->assertJsonPath('data.0.supports_inbound_qr_a4', true)
            ->assertJsonMissingPath('data.0.agent_endpoint');
        $ids = [];
        for ($number = 1; $number <= 8; $number++) {
            $ids[] = $this->postJson(self::PATH, [
                'type' => 'PRODUCT', 'sku_id' => $sku->sku_id, 'item_code' => 'TEST-'.$number, 'serial' => 'TEST-'.$number,
            ], $headers)->assertCreated()->json('data.id');
        }
        $job = (string) Str::uuid();
        $input = ['job_id' => $job, 'printer_id' => $printer, 'layout' => 'large', 'label_ids' => array_slice($ids, 0, 7)];
        Http::preventStrayRequests();
        Http::fake(['https://printer.test/print' => Http::response(['success' => true, 'job_id' => $job])]);
        $this->postJson(self::PATH.'/print-jobs', $input, $headers)->assertOk()->assertJsonPath('data.status', 'ACCEPTED');
        $this->postJson(self::PATH.'/print-jobs', $input, $headers)->assertOk();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Idempotency-Key', $job)
            && $request['label_size'] === 'A4'
            && $request['label']['template'] === 'INBOUND_QR_A4'
            && $request['label']['pages'][1][0]['id'] === $ids[6]
            && count($request['label']['pages']) === 2);
        $this->assertSame(0, DB::table('inbound_qr_labels')->whereNotNull('printed_at')->count());
        $this->postJson(self::PATH."/print-jobs/{$job}/confirm", [], $headers)->assertOk();
        $this->postJson(self::PATH."/print-jobs/{$job}/confirm", [], $headers)->assertOk();
        $this->assertSame(7, DB::table('inbound_qr_labels')->whereNotNull('printed_at')->count());
        $this->assertDatabaseHas('inbound_qr_labels', ['id' => $ids[7], 'printed_at' => null]);
    }

    public function test_unconfirmed_agent_response_is_not_replayed_as_a_second_dispatch(): void
    {
        $headers = $this->superAdminHeaders();
        $this->warehouseFixture();
        $sku = $this->productSkuFixture('TEST-UNKNOWN-A4');
        $printer = $this->postJson('/api/v1/printer-configs', [
            'printer_code' => 'UNKNOWN-A4', 'printer_name' => 'A4 printer',
            'agent_endpoint' => 'https://printer.test/print', 'supports_inbound_qr_a4' => true,
        ], $headers)->assertCreated()->json('data.id');
        $label = $this->postJson(self::PATH, [
            'type' => 'PRODUCT', 'sku_id' => $sku->sku_id, 'item_code' => 'ITEM-7', 'serial' => 'ITEM-7',
        ], $headers)->assertCreated()->json('data.id');
        $input = ['job_id' => (string) Str::uuid(), 'printer_id' => $printer, 'layout' => 'standard', 'label_ids' => [$label]];
        Http::preventStrayRequests();
        Http::fake(['https://printer.test/print' => Http::response(['success' => true])]);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->postJson(self::PATH.'/print-jobs', $input, $headers)
                ->assertStatus(502)->assertJsonPath('error_code', 'QR_PRINT_OUTCOME_UNKNOWN');
        }
        Http::assertSentCount(1);
        $this->assertDatabaseHas('inbound_qr_labels', ['id' => $label, 'printed_at' => null]);
    }
}
