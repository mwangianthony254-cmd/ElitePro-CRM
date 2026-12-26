<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->foreignId('reports_to')->nullable()->constrained('users')->nullOnDelete());

        Schema::table('projects', function (Blueprint $t) {
            $t->boolean('notify_line')->default(false);
            // The contact who is emailed about progress. Null means client updates are off.
            $t->foreignId('client_contact_id')->nullable()->constrained()->nullOnDelete();
        });

        // The wording comes from the audit entry, so erased details disappear here as well.
        Schema::create('alerts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->foreignId('activity_log_id')->constrained()->cascadeOnDelete();
            $t->timestamp('read_at')->nullable();
            $t->timestamp('created_at');
            $t->unique(['user_id', 'activity_log_id']);
            $t->index(['user_id', 'read_at']);
        });

        Schema::create('client_updates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->foreignId('client_contact_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete(); // null when automatic
            $t->text('message');
            $t->string('status')->default('pending'); // pending, sending, sent, logged, failed
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_updates');
        Schema::dropIfExists('alerts');
        Schema::table('projects', function (Blueprint $t) {
            $t->dropConstrainedForeignId('client_contact_id');
            $t->dropColumn('notify_line');
        });
        Schema::table('users', fn (Blueprint $t) => $t->dropConstrainedForeignId('reports_to'));
    }
};