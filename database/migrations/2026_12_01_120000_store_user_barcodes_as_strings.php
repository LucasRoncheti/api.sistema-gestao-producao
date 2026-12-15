<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->string('barcode', 32)->change());
    }

    public function down(): void
    {
        DB::table('users')->select('id', 'barcode')->chunkById(500, function ($users): void {
            foreach ($users as $user) {
                $barcode = (string) $user->barcode;
                if ((string) (int) $barcode !== $barcode) {
                    throw new RuntimeException('Existem códigos de barras que não cabem em um inteiro sem perda.');
                }
            }
        });

        Schema::table('users', fn (Blueprint $table) => $table->bigInteger('barcode')->change());
    }
};
