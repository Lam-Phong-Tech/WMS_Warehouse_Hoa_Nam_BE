<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mini_app_lookup_scan_receipts', function (Blueprint $table): void {
            $table->uuid('request_id')->primary();
            $table->uuid('actor_id');
            $table->uuid('auth_session_id');
            $table->uuid('warehouse_id');
            $table->uuid('session_id')->unique();
            $table->uuid('event_id')->nullable()->unique();
            $table->string('request_hash', 64);
            $table->string('state', 16);
            $table->string('error_code', 80)->nullable();
            $table->string('batch_no', 80)->nullable()->unique();
            $table->string('actor_name_snapshot', 200)->nullable();
            $table->string('raw_code', 512)->nullable();
            $table->string('input_method', 16)->nullable();
            $table->string('code_type', 16)->nullable();
            $table->timestampTz('device_started_at', 6)->nullable();
            $table->timestampTz('device_decoded_at', 6)->nullable();
            $table->timestampTz('device_ended_at', 6)->nullable();
            $table->timestampTz('recorded_at', 6);
            $table->string('target_type', 16)->nullable();
            $table->uuid('target_id')->nullable();
            $table->uuid('physical_code_id')->nullable();
            $table->uuid('sku_id')->nullable();
            $table->text('target_snapshot')->nullable();
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->text('response_body')->nullable();
            $table->index(['warehouse_id', 'recorded_at'], 'lookup_scan_warehouse_time');
            $table->foreign('warehouse_id')->references('id')->on('warehouses')->restrictOnDelete();
            $table->foreign('actor_id')->references(DB::getDriverName() === 'pgsql' ? 'id' : 'user_id')
                ->on(DB::getDriverName() === 'pgsql' ? 'app_users' : 'app_user')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        // Administrative rollback only; HTTP never deletes scan evidence or receipts.
        Schema::dropIfExists('mini_app_lookup_scan_receipts');
    }
};
