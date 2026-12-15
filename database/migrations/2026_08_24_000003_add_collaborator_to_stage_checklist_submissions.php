<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stage_checklist_submissions', function (Blueprint $table) {
            $table->foreignId('collaborator_id')->nullable()->after('user_id')->constrained()->nullOnDelete();
            $table->string('collaborator_name', 120)->nullable()->after('collaborator_id');
            $table->index(['collaborator_id', 'completed_at']);
        });
    }

    public function down(): void
    {
        Schema::table('stage_checklist_submissions', function (Blueprint $table) {
            $table->dropIndex(['collaborator_id', 'completed_at']);
            $table->dropConstrainedForeignId('collaborator_id');
            $table->dropColumn('collaborator_name');
        });
    }
};
