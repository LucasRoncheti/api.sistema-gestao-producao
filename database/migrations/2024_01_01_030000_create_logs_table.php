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
        Schema::create('logs', function (Blueprint $table) {
            $table->id();
            $table->string('type', 30);
            $table->string('user', 120);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('message', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();
          
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('logs');
    }
};
