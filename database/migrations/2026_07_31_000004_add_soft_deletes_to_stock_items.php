<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('produtos_vhsys', function (Blueprint $table) {
            $table->softDeletes()->index();
        });

        Schema::table('supplies', function (Blueprint $table) {
            $table->softDeletes()->index();
        });
    }

    public function down(): void
    {
        Schema::table('produtos_vhsys', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });

        Schema::table('supplies', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
