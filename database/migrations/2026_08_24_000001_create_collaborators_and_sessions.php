<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('collaborators', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('function', 30);
            $table->string('pattern_hash');
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->index(['active', 'name']);
        });

        Schema::create('collaborator_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collaborator_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'expires_at']);
        });

        Schema::table('logs', function (Blueprint $table) {
            $table->foreignId('collaborator_id')->nullable()->after('user_id')->constrained()->nullOnDelete();
            $table->string('collaborator_name', 120)->nullable()->after('collaborator_id');
            $table->string('order_number', 80)->nullable()->after('collaborator_name');
            $table->unsignedBigInteger('product_item_id')->nullable()->after('order_number');
            $table->index(['order_number', 'product_item_id']);
        });
    }

    public function down(): void
    {
        Schema::table('logs', function (Blueprint $table) {
            $table->dropIndex(['order_number', 'product_item_id']);
            $table->dropConstrainedForeignId('collaborator_id');
            $table->dropColumn(['collaborator_name', 'order_number', 'product_item_id']);
        });
        Schema::dropIfExists('collaborator_sessions');
        Schema::dropIfExists('collaborators');
    }
};
