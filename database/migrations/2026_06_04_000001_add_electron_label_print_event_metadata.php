<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('label_print_events')) {
            return;
        }

        Schema::table('label_print_events', function (Blueprint $table) {
            if (! Schema::hasColumn('label_print_events', 'event_type')) {
                $table->string('event_type', 20)->default('impressao')->after('printed_by_user_id');
            }

            if (! Schema::hasColumn('label_print_events', 'origin')) {
                $table->string('origin', 50)->nullable()->after('event_type');
            }

            if (! Schema::hasColumn('label_print_events', 'printer_name')) {
                $table->string('printer_name')->nullable()->after('origin');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('label_print_events')) {
            return;
        }

        Schema::table('label_print_events', function (Blueprint $table) {
            if (Schema::hasColumn('label_print_events', 'printer_name')) {
                $table->dropColumn('printer_name');
            }

            if (Schema::hasColumn('label_print_events', 'origin')) {
                $table->dropColumn('origin');
            }

            if (Schema::hasColumn('label_print_events', 'event_type')) {
                $table->dropColumn('event_type');
            }
        });
    }
};
