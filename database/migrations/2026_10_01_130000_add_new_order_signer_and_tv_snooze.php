<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_stages', function (Blueprint $table) {
            $table->foreignId('new_order_collaborator_id')->nullable()
                ->constrained('collaborators')->nullOnDelete();
        });

        Schema::table('production_order_alerts', function (Blueprint $table) {
            $table->timestamp('tv_snoozed_until')->nullable();
            $table->foreignId('tv_snoozed_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('production_order_alerts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tv_snoozed_by');
            $table->dropColumn('tv_snoozed_until');
        });

        Schema::table('user_stages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('new_order_collaborator_id');
        });
    }
};
