<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->boolean('status')->default(true);
            $table->string('login', 120)->unique();
            $table->bigInteger('barcode')->unique();
            $table->string('password');
            $table->integer('updates')->default(0);
            $table->enum('role', ['admin', 'operator', 'painel'])->default('operator');
            $table->rememberToken();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};
