<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('production_alert_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('alert_type', 20);
            $table->unsignedBigInteger('alert_id');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('acknowledged_at');

            $table->unique(['alert_type', 'alert_id', 'user_id'], 'production_alert_receipts_unique');
            $table->index(['alert_type', 'alert_id'], 'production_alert_receipts_alert_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_alert_receipts');
    }
};
