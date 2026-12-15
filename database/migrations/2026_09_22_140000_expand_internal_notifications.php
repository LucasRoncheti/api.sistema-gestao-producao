<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_templates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->string('name', 120);
            $table->text('message');
            $table->string('audience', 20);
            $table->string('response_type', 20);
            $table->json('weekdays');
            $table->time('send_time');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->date('last_dispatched_on')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index(['active', 'send_time'], 'notification_templates_due_index');
        });

        Schema::create('notification_template_recipients', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('notification_template_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamps();

            $table->foreign('notification_template_id', 'notification_template_recipient_template_fk')
                ->references('id')->on('notification_templates')->cascadeOnDelete();
            $table->foreign('user_id', 'notification_template_recipient_user_fk')
                ->references('id')->on('users')->cascadeOnDelete();
            $table->unique(
                ['notification_template_id', 'user_id'],
                'notification_template_recipient_unique'
            );
        });

        Schema::table('operator_admin_notifications', function (Blueprint $table): void {
            $table->string('direction', 30)->default('operator_to_admin')->after('recipient_id');
            $table->string('response_type', 20)->default('ok')->after('message');
            $table->string('response_value', 10)->nullable()->after('response_type');
            $table->foreignId('stage_id')->nullable()->after('response_value')
                ->constrained('stages')->nullOnDelete();
            $table->string('stage_name', 120)->nullable()->after('stage_id');
            $table->unsignedBigInteger('notification_template_id')->nullable()->after('stage_name');
            $table->unsignedBigInteger('responded_by_collaborator_id')->nullable()->after('acknowledged_at');
            $table->string('responded_by_collaborator_name', 160)->nullable()->after('responded_by_collaborator_id');

            $table->foreign('notification_template_id', 'operator_notification_template_fk')
                ->references('id')->on('notification_templates')->nullOnDelete();
            $table->foreign('responded_by_collaborator_id', 'operator_notification_collaborator_fk')
                ->references('id')->on('collaborators')->nullOnDelete();
            $table->index(
                ['direction', 'recipient_id', 'acknowledged_at'],
                'operator_notifications_inbox_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('operator_admin_notifications', function (Blueprint $table): void {
            $table->dropIndex('operator_notifications_inbox_index');
            $table->dropForeign('operator_notification_collaborator_fk');
            $table->dropForeign('operator_notification_template_fk');
            $table->dropConstrainedForeignId('stage_id');
            $table->dropColumn([
                'direction',
                'response_type',
                'response_value',
                'stage_name',
                'notification_template_id',
                'responded_by_collaborator_id',
                'responded_by_collaborator_name',
            ]);
        });

        Schema::dropIfExists('notification_template_recipients');
        Schema::dropIfExists('notification_templates');
    }
};
