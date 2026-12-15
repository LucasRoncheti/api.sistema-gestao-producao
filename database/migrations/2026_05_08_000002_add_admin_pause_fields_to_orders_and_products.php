<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                if (! Schema::hasColumn('orders', 'admin_paused')) {
                    $table->boolean('admin_paused')->default(false)->after('invoice_issued_at');
                }

                if (! Schema::hasColumn('orders', 'admin_pause_reason')) {
                    $table->string('admin_pause_reason', 255)->nullable()->after('admin_paused');
                }

                if (! Schema::hasColumn('orders', 'admin_paused_at')) {
                    $table->timestamp('admin_paused_at')->nullable()->after('admin_pause_reason');
                }
            });
        }

        if (Schema::hasTable('products')) {
            Schema::table('products', function (Blueprint $table) {
                if (! Schema::hasColumn('products', 'admin_paused')) {
                    $table->boolean('admin_paused')->default(false)->after('product_status');
                }

                if (! Schema::hasColumn('products', 'admin_pause_reason')) {
                    $table->string('admin_pause_reason', 255)->nullable()->after('admin_paused');
                }

                if (! Schema::hasColumn('products', 'admin_paused_at')) {
                    $table->timestamp('admin_paused_at')->nullable()->after('admin_pause_reason');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('products')) {
            Schema::table('products', function (Blueprint $table) {
                foreach (['admin_paused_at', 'admin_pause_reason', 'admin_paused'] as $column) {
                    if (Schema::hasColumn('products', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                foreach (['admin_paused_at', 'admin_pause_reason', 'admin_paused'] as $column) {
                    if (Schema::hasColumn('orders', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
