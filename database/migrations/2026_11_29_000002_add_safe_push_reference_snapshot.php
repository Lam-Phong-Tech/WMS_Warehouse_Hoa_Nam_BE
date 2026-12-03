<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notification_source_snapshots', function (Blueprint $table): void {
            $table->json('push_reference_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('notification_source_snapshots', function (Blueprint $table): void {
            $table->dropColumn('push_reference_snapshot');
        });
    }
};
