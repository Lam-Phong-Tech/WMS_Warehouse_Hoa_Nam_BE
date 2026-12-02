<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('printer_configs', function (Blueprint $table): void {
            $table->boolean('supports_inbound_qr_a4')->default(false);
            $table->string('inbound_qr_agent_endpoint', 500)->nullable();
        });

        Schema::create('inbound_qr_labels', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('warehouse_id');
            $table->uuid('sku_id');
            $table->string('sku_code', 100);
            $table->string('label_type', 16);
            $table->string('item_code', 100);
            $table->string('serial', 100)->nullable();
            $table->string('payload', 512);
            $table->uuid('created_by');
            $table->timestampTz('created_at', 6);
            $table->uuid('printed_by')->nullable();
            $table->timestampTz('printed_at')->nullable();
            $table->unique(['warehouse_id', 'label_type', 'sku_id', 'item_code'], 'inbound_qr_identity_unique');
            $table->index(['warehouse_id', 'created_at']);
        });

        Schema::create('inbound_qr_print_jobs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('warehouse_id');
            $table->uuid('printer_id');
            $table->uuid('actor_id');
            $table->json('label_ids');
            $table->string('layout', 16);
            $table->string('status', 16);
            $table->timestampTz('created_at');
            $table->timestampTz('confirmed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbound_qr_print_jobs');
        Schema::dropIfExists('inbound_qr_labels');
        Schema::table('printer_configs', function (Blueprint $table): void {
            $table->dropColumn(['supports_inbound_qr_a4', 'inbound_qr_agent_endpoint']);
        });
    }
};
