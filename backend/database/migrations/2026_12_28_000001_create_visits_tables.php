<?php

use App\Support\Access;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSIONS = ['visits.view', 'visits.plan', 'visits.deliver', 'visits.verify', 'visits.validate', 'complaints.manage'];

    public function up(): void
    {
        Schema::create('support_packages', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->foreignId('client_id')->constrained()->restrictOnDelete();
            $t->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('consultant_id')->nullable()->constrained()->nullOnDelete();
            $t->string('name');
            $t->date('starts_on');
            $t->date('ends_on');
            $t->text('notes')->nullable();
            $t->boolean('active')->default(true);
            $t->date('behind_alerted_on')->nullable();
            $t->timestamps();
        });
        Schema::create('package_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('support_package_id')->constrained()->cascadeOnDelete();
            $t->string('kind'); // management_visit, virtual_meeting, coaching, training, document
            $t->unsignedInteger('quantity');
            $t->timestamps();
            $t->unique(['support_package_id', 'kind']);
        });

        Schema::create('visits', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->foreignId('client_id')->constrained()->restrictOnDelete();
            $t->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('package_item_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('consultant_id')->constrained()->restrictOnDelete();
            $t->foreignId('service_category_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('status')->default('draft')->index();

            // The plan
            $t->string('title');
            $t->text('details')->nullable();
            $t->text('expected')->nullable();
            $t->text('resources')->nullable();
            $t->string('mode')->default('on_site'); // on_site, remote
            $t->timestamp('starts_at')->index();
            $t->timestamp('ends_at');
            $t->timestamp('report_due_at');
            $t->decimal('consultant_fee', 12, 2)->nullable();
            $t->timestamp('published_at')->nullable();

            // The client's answer to the plan. recorded_by is set when staff wrote it down for them.
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamp('answered_at')->nullable();
            $t->foreignId('answer_contact_id')->nullable()->constrained('client_contacts')->nullOnDelete();
            $t->foreignId('answer_recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('answer_note', 1000)->nullable();
            $t->string('cancel_reason', 1000)->nullable();

            // Attendance. Exact coordinates are cleared after the retention period; distances stay.
            $t->timestamp('checked_in_at')->nullable();
            $t->decimal('check_in_latitude', 9, 6)->nullable();
            $t->decimal('check_in_longitude', 9, 6)->nullable();
            $t->unsignedInteger('check_in_distance')->nullable();
            $t->boolean('outside_site')->default(false);
            $t->string('attendance_note', 500)->nullable();
            $t->foreignId('attendance_recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('checked_out_at')->nullable();
            $t->decimal('check_out_latitude', 9, 6)->nullable();
            $t->decimal('check_out_longitude', 9, 6)->nullable();
            $t->unsignedInteger('check_out_distance')->nullable();

            // The report
            $t->text('activities')->nullable();
            $t->text('topics')->nullable();
            $t->unsignedInteger('attendees')->nullable();
            $t->text('recommendations')->nullable();
            $t->text('challenges')->nullable();
            $t->text('follow_up')->nullable();
            $t->timestamp('reported_at')->nullable();
            $t->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('verified_at')->nullable();
            $t->text('review_note')->nullable();

            // The client's decision on the work, then the office and finance
            $t->string('client_decision')->nullable(); // approved, partial, rejected
            $t->timestamp('decided_at')->nullable();
            $t->foreignId('decision_contact_id')->nullable()->constrained('client_contacts')->nullOnDelete();
            $t->foreignId('decision_recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->unsignedTinyInteger('client_rating')->nullable();
            $t->text('client_comment')->nullable();
            $t->decimal('approved_fee', 12, 2)->nullable();
            $t->foreignId('validated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('validated_at')->nullable();
            $t->foreignId('reconciled_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reconciled_at')->nullable();

            // So that each warning is given once
            $t->timestamp('unconfirmed_alerted_at')->nullable();
            $t->timestamp('late_alerted_at')->nullable();
            $t->timestamp('report_alerted_at')->nullable();
            $t->timestamps();
            $t->index(['consultant_id', 'starts_at']);
        });

        // One private link per contact, so that each answer has a name.
        Schema::create('visit_invites', function (Blueprint $t) {
            $t->id();
            $t->foreignId('visit_id')->constrained()->cascadeOnDelete();
            $t->foreignId('client_contact_id')->constrained()->cascadeOnDelete();
            $t->text('token'); // encrypted, so that staff can copy the link again
            $t->char('token_hash', 64)->unique();
            $t->string('email_status')->default('pending'); // pending, sent, logged, failed, no_email
            $t->timestamp('opened_at')->nullable();
            $t->timestamps();
            $t->unique(['visit_id', 'client_contact_id']);
        });

        Schema::create('complaints', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->foreignId('client_id')->constrained()->restrictOnDelete();
            $t->foreignId('visit_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('consultant_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('client_contact_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete(); // empty when it came through a link
            $t->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $t->string('kind');
            $t->string('severity')->default('medium');
            $t->string('status')->default('open')->index(); // open, in_progress, resolved
            $t->text('details');
            $t->text('corrective_action')->nullable();
            $t->text('resolution')->nullable();
            $t->date('follow_up_on')->nullable();
            $t->timestamp('due_at');
            $t->timestamp('escalated_at')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
        });

        // Existing systems: add the new rights without touching any other change made in Settings.
        foreach (self::PERMISSIONS as $key) {
            [$group, $name] = Access::PERMISSIONS[$key];
            DB::table('permissions')->updateOrInsert(compact('key'), compact('group', 'name') + ['created_at' => now(), 'updated_at' => now()]);
            $id = DB::table('permissions')->where('key', $key)->value('id');
            foreach (Access::ROLES as $role => [, , $granted]) {
                if (($granted === '*' || in_array($key, $granted, true)) && $roleId = DB::table('roles')->where('key', $role)->value('id')) {
                    DB::table('permission_role')->insertOrIgnore(['permission_id' => $id, 'role_id' => $roleId]);
                }
            }
        }
    }

    public function down(): void
    {
        DB::table('permissions')->whereIn('key', self::PERMISSIONS)->delete();
        foreach (['complaints', 'visit_invites', 'visits', 'package_items', 'support_packages'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
