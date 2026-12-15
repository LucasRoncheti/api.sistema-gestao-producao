<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vhsys_order_sync_candidates', function (Blueprint $table) {
            $table->id();
            $table->string('external_order_id')->unique();
            $table->unsignedBigInteger('order_sequence')->nullable()->index();
            $table->string('external_status')->nullable()->index();
            $table->json('snapshot');
            $table->timestamp('last_checked_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('vhsys_order_sync_states', function (Blueprint $table) {
            $table->id();
            $table->timestamp('full_scan_completed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vhsys_order_sync_states');
        Schema::dropIfExists('vhsys_order_sync_candidates');
    }
};
