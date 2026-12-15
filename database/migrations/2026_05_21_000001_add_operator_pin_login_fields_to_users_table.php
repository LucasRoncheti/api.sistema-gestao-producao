<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'pin_hash')) {
                $table->string('pin_hash')->nullable();
            }

            if (! Schema::hasColumn('users', 'pin_login_enabled')) {
                $table->boolean('pin_login_enabled')->default(false);
            }

            if (! Schema::hasColumn('users', 'operator_route')) {
                $table->string('operator_route', 120)->nullable();
            }

            if (! Schema::hasColumn('users', 'last_pin_login_at')) {
                $table->timestamp('last_pin_login_at')->nullable();
            }

            if (! Schema::hasColumn('users', 'pin_failed_attempts')) {
                $table->integer('pin_failed_attempts')->default(0);
            }

            if (! Schema::hasColumn('users', 'locked_until')) {
                $table->timestamp('locked_until')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            foreach ([
                'pin_hash',
                'pin_login_enabled',
                'operator_route',
                'last_pin_login_at',
                'pin_failed_attempts',
                'locked_until',
            ] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
