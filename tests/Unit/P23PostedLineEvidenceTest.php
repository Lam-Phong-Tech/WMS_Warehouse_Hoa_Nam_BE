<?php

namespace Tests\Unit;

use Illuminate\Support\Collection;
use Modules\Warehouse\Support\P23SessionRelations;
use Modules\Warehouse\Support\P23SessionV4;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/** Invalid ledger scenarios use pure fixtures, never UPDATE an immutable movement. */
class P23PostedLineEvidenceTest extends TestCase
{
    private function proof(array $row = [], array $effects = [], ?array $items = null): array
    {
        $base = ['id' => 'doc-a', 'line_id' => 'line-a', 'warehouse_id' => 'warehouse-a', 'sku_id' => 'sku-a',
            'status' => 'POSTED', 'posted_at' => '2026-11-01 01:00:00+00', 'item_status' => 'POSTED',
            'quantity' => 3, 'required_qty' => 3, 'scanned_qty' => 3, 'item_id' => null, 'container_id' => 'box-a'];
        $movement = ['source_id' => 'doc-a', 'source_line_id' => 'line-a', 'warehouse_id' => 'warehouse-a',
            'source_type' => 'COMPONENT_ISSUE_DOCUMENT', 'movement_type' => 'COMPONENT_ISSUE',
            'qty_delta' => -3, 'sku_id' => 'sku-a', 'product_id' => 'sku-a', 'stock_document_id' => null];
        $items ??= [['component_issue_line_id' => 'line-a', 'item_id' => null, 'container_id' => 'box-a', 'quantity' => 3, 'status' => 'POSTED']];
        $effects = $effects === [] ? [$movement] : array_map(fn ($e) => array_replace($movement, $e), $effects);

        return (new ReflectionMethod(P23SessionRelations::class, 'postedLineEvidence'))->invoke(new P23SessionRelations,
            (object) array_replace($base, $row), new Collection(array_map(fn ($e) => (object) $e, $effects)),
            new Collection(array_map(fn ($e) => (object) $e, $items)));
    }

    public function test_exact_posted_line_proves_quantity_but_foreign_document_effect_is_not_added(): void
    {
        $this->assertSame([3, 'VERIFIED_POSTED_LEDGER'], $this->proof());
        $this->assertSame([3, 'VERIFIED_POSTED_LEDGER'], $this->proof(effects: [[], ['source_id' => 'foreign', 'qty_delta' => -9]]));
    }

    public function test_wrong_document_line_sku_warehouse_type_and_positive_or_duplicate_effects_fail(): void
    {
        foreach ([['source_id' => 'foreign'], ['source_line_id' => 'foreign'], ['sku_id' => 'foreign'], ['product_id' => 'foreign'],
            ['warehouse_id' => 'foreign'], ['source_type' => 'OTHER'], ['movement_type' => 'OTHER'], ['stock_document_id' => 'foreign'], ['qty_delta' => 3]] as $bad) {
            $this->assertSame([null, 'LEDGER_EVIDENCE_MISMATCH'], $this->proof(effects: [$bad]));
        }
        $this->assertSame([null, 'LEDGER_EVIDENCE_MISMATCH'], $this->proof(effects: [[], []]));
    }

    public function test_unposted_or_missing_post_timestamp_never_becomes_issued_quantity(): void
    {
        foreach ([['status' => 'DRAFT'], ['posted_at' => null], ['item_status' => 'SELECTED']] as $bad) {
            $this->assertSame([null, 'NOT_POSTED'], $this->proof($bad));
        }
    }

    public function test_line_mismatch_fractional_or_unsafe_quantity_and_over_attribution_fail(): void
    {
        foreach ([['required_qty' => 4], ['scanned_qty' => 4], ['quantity' => 2], ['quantity' => 3.5], ['quantity' => '9007199254740992']] as $bad) {
            $this->assertSame([null, 'LEDGER_EVIDENCE_MISMATCH'], $this->proof($bad));
        }
    }

    public function test_duplicate_physical_item_or_unposted_line_item_is_not_verified(): void
    {
        $one = ['component_issue_line_id' => 'line-a', 'item_id' => null, 'container_id' => 'box-a', 'quantity' => 3, 'status' => 'POSTED'];
        $this->assertSame([null, 'LEDGER_EVIDENCE_MISMATCH'], $this->proof(items: [$one, $one]));
        $this->assertSame([null, 'LEDGER_EVIDENCE_MISMATCH'], $this->proof(items: [$one, array_replace($one, ['status' => 'SELECTED'])]));
    }

    public function test_issued_total_is_safe_integer_and_null_version_never_becomes_zero(): void
    {
        $total = new ReflectionMethod(P23SessionV4::class, 'issuedTotal');
        $this->assertSame(3, $total->invoke(new P23SessionV4, [1, 2]));
        $this->assertNull($total->invoke(new P23SessionV4, [9007199254740991, 1]));
        $link = (new ReflectionMethod(P23SessionRelations::class, 'link'))->invoke(new P23SessionRelations,
            'OUTBOUND', 'doc-a', 'PX-TEST', 'DRAFT', null, 'warehouse-a', '/api/v1/mini-app/outbound-documents/doc-a');
        $this->assertNull($link['version']);
        $this->assertSame('NOT_RECORDED', $link['fieldSources']['version']['status']);
    }
}
