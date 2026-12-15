<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('orders')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'invoice_issued')) {
                $table->boolean('invoice_issued')->default(false)->after('order_status');
            }

            if (! Schema::hasColumn('orders', 'invoice_issued_at')) {
                $table->timestamp('invoice_issued_at')->nullable()->after('invoice_issued');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('orders')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            if (Schema::hasColumn('orders', 'invoice_issued_at')) {
                $table->dropColumn('invoice_issued_at');
            }

            if (Schema::hasColumn('orders', 'invoice_issued')) {
                $table->dropColumn('invoice_issued');
            }
        });
    }
};
