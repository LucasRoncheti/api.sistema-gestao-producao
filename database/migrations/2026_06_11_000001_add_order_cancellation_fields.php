<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                if (! Schema::hasColumn('orders', 'cancelled_at')) {
                    $table->timestamp('cancelled_at')->nullable()->after('admin_paused_at');
                }

                if (! Schema::hasColumn('orders', 'cancelled_by')) {
                    $table->unsignedBigInteger('cancelled_by')->nullable()->after('cancelled_at');
                    $table->index('cancelled_by');
                }

                if (! Schema::hasColumn('orders', 'cancellation_reason')) {
                    $table->text('cancellation_reason')->nullable()->after('cancelled_by');
                }
            });

            if ($this->supportsEnumModify()) {
                DB::statement("ALTER TABLE `orders` MODIFY `order_status` ENUM('pending','in_progress','done','cancelled') NOT NULL DEFAULT 'pending'");
            }
        }

        if (Schema::hasTable('products')) {
            if ($this->supportsEnumModify()) {
                DB::statement("ALTER TABLE `products` MODIFY `product_status` ENUM('pending','in_progress','done','cancelled') NOT NULL DEFAULT 'pending'");
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('products')) {
            DB::statement("UPDATE `products` SET `product_status` = 'pending' WHERE `product_status` = 'cancelled'");
            if ($this->supportsEnumModify()) {
                DB::statement("ALTER TABLE `products` MODIFY `product_status` ENUM('pending','in_progress','done') NOT NULL DEFAULT 'pending'");
            }
        }

        if (Schema::hasTable('orders')) {
            DB::statement("UPDATE `orders` SET `order_status` = 'pending' WHERE `order_status` = 'cancelled'");
            if ($this->supportsEnumModify()) {
                DB::statement("ALTER TABLE `orders` MODIFY `order_status` ENUM('pending','in_progress','done') NOT NULL DEFAULT 'pending'");
            }

            Schema::table('orders', function (Blueprint $table) {
                if (Schema::hasColumn('orders', 'cancelled_by')) {
                    $table->dropIndex(['cancelled_by']);
                }

                foreach (['cancellation_reason', 'cancelled_by', 'cancelled_at'] as $column) {
                    if (Schema::hasColumn('orders', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }

    private function supportsEnumModify(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
