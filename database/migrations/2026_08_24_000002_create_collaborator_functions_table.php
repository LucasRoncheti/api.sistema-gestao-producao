<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('collaborator_functions', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60)->unique();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->index(['active', 'name']);
        });

        $now = now();
        DB::table('collaborator_functions')->insert([
            ['name' => 'Gerente', 'active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'Administrador', 'active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'Costureiro', 'active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        Schema::table('collaborators', function (Blueprint $table) {
            $table->foreignId('function_id')->nullable()->after('function')->constrained('collaborator_functions')->restrictOnDelete();
            $table->index(['function_id', 'active']);
        });

        DB::table('collaborators')->orderBy('id')->each(function ($collaborator): void {
            $functionId = DB::table('collaborator_functions')
                ->whereRaw('LOWER(name) = ?', [mb_strtolower((string) $collaborator->function)])
                ->value('id');

            if ($functionId) {
                DB::table('collaborators')->where('id', $collaborator->id)->update(['function_id' => $functionId]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('collaborators', function (Blueprint $table) {
            $table->dropIndex(['function_id', 'active']);
            $table->dropConstrainedForeignId('function_id');
        });

        Schema::dropIfExists('collaborator_functions');
    }
};
