<?php

use App\Support\Access;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSIONS = ['training.view', 'training.manage', 'training.deliver'];

    public function up(): void
    {
        Schema::create('courses', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->string('title');
            $t->string('audience')->index(); // consultants, technical, contractors, managers, owners
            $t->text('summary')->nullable();
            $t->text('objectives')->nullable();
            $t->text('equipment')->nullable();
            $t->text('trainer_guide')->nullable(); // never shown to learners
            $t->decimal('hours', 5, 1)->nullable();
            $t->unsignedSmallInteger('pass_mark')->default(70);
            $t->unsignedSmallInteger('min_attendance')->default(80);
            $t->unsignedSmallInteger('certificate_months')->nullable(); // none: it does not run out
            $t->boolean('required')->default(false); // every consultant must hold it
            $t->text('assignment')->nullable();
            $t->jsonb('links')->nullable(); // videos and pages
            $t->string('status')->default('draft')->index(); // draft, published, retired
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('course_topics', function (Blueprint $t) {
            $t->id();
            $t->foreignId('course_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('position');
            $t->string('name');
            $t->text('content')->nullable();
            $t->string('standard', 1000)->nullable(); // what a person who meets the standard can do
            $t->boolean('practical')->default(false);
            $t->timestamps();
        });
        Schema::create('course_questions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('course_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('position');
            $t->string('question', 1000);
            $t->jsonb('options');
            $t->unsignedSmallInteger('answer'); // the position of the right option
            $t->timestamps();
        });

        Schema::create('trainings', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->foreignId('course_id')->constrained()->restrictOnDelete();
            $t->foreignId('client_id')->nullable()->constrained()->restrictOnDelete(); // none: open to people from several businesses
            $t->foreignId('trainer_id')->nullable()->constrained('consultants')->restrictOnDelete();
            $t->string('title');
            $t->string('mode')->default('on_site'); // on_site, online, blended
            $t->string('place')->nullable();
            $t->string('status')->default('planned')->index(); // planned, completed, cancelled
            $t->text('report')->nullable();
            $t->text('recommendations')->nullable();
            $t->date('follow_up_on')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('training_sessions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('training_id')->constrained()->cascadeOnDelete();
            $t->string('title');
            $t->timestamp('starts_at')->index();
            $t->timestamp('ends_at');
            $t->jsonb('topic_ids')->nullable(); // planned
            $t->jsonb('taught_ids')->nullable(); // what was really covered
            $t->text('notes')->nullable();
            $t->timestamp('held_at')->nullable(); // when the register was saved
            $t->foreignId('visit_id')->nullable()->unique()->constrained()->nullOnDelete();
            $t->timestamps();
        });
        DB::statement('alter table training_sessions add constraint training_sessions_in_order check (ends_at > starts_at)');

        // One person on one course, in a class or by self-study.
        Schema::create('enrolments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('course_id')->constrained()->restrictOnDelete();
            $t->foreignId('training_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('consultant_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->string('job_title')->nullable();
            $t->string('phone')->nullable();
            $t->string('email')->nullable();
            $t->text('token')->nullable(); // encrypted
            $t->string('token_hash', 64)->nullable()->unique();
            $t->string('email_status')->nullable();
            $t->timestamp('opened_at')->nullable();
            $t->text('assignment_text')->nullable();
            $t->timestamp('assignment_sent_at')->nullable();
            $t->string('assignment_status')->nullable(); // submitted, approved, redo
            $t->text('assignment_feedback')->nullable();
            $t->unsignedSmallInteger('exam_score')->nullable(); // the best one
            $t->timestamp('exam_passed_at')->nullable();
            $t->unsignedSmallInteger('tries_allowed')->default(3);
            $t->text('improve')->nullable(); // what this person should work on
            $t->string('certificate_no')->nullable()->unique();
            $t->timestamp('certified_at')->nullable();
            $t->date('certificate_expires_on')->nullable();
            $t->foreignId('certified_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('erased_at')->nullable();
            $t->timestamps();
        });
        DB::statement('create unique index enrolments_one_consultant on enrolments (training_id, consultant_id) where training_id is not null and consultant_id is not null');
        DB::statement('create unique index enrolments_one_self_study on enrolments (course_id, consultant_id) where training_id is null and certified_at is null');

        Schema::create('attendances', function (Blueprint $t) {
            $t->id();
            $t->foreignId('training_session_id')->constrained()->cascadeOnDelete();
            $t->foreignId('enrolment_id')->constrained()->cascadeOnDelete();
            $t->string('status'); // present, late, absent
            $t->timestamps();
            $t->unique(['training_session_id', 'enrolment_id']);
        });
        Schema::create('skill_marks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('enrolment_id')->constrained()->cascadeOnDelete();
            $t->foreignId('course_topic_id')->constrained()->restrictOnDelete();
            $t->unsignedSmallInteger('before')->nullable(); // 1 not yet, 2 with help, 3 meets the standard, 4 above it
            $t->unsignedSmallInteger('after')->nullable();
            $t->unsignedSmallInteger('follow_up')->nullable();
            $t->timestamps();
            $t->unique(['enrolment_id', 'course_topic_id']);
        });
        Schema::create('exam_attempts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('enrolment_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('score');
            $t->boolean('passed');
            $t->timestamps();
        });

        // The business owner's own page about a class, and how staff apply what they learned.
        Schema::create('training_links', function (Blueprint $t) {
            $t->id();
            $t->foreignId('training_id')->constrained()->cascadeOnDelete();
            $t->foreignId('client_contact_id')->constrained()->cascadeOnDelete();
            $t->text('token');
            $t->string('token_hash', 64)->unique();
            $t->string('email_status')->nullable();
            $t->timestamp('opened_at')->nullable();
            $t->timestamps();
            $t->unique(['training_id', 'client_contact_id']);
        });
        Schema::create('workplace_checks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('enrolment_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('applying'); // 1 to 5
            $t->string('note', 1000)->nullable();
            $t->foreignId('client_contact_id')->nullable()->constrained()->nullOnDelete(); // the owner, or
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // a trainer who watched them work
            $t->timestamps();
        });

        if (DB::table('retention_rules')->exists()) {
            DB::table('retention_rules')->insertOrIgnore(['key' => 'learners', 'purpose' => 'To confirm certificates and to plan follow-up training. Results are kept without the name.', 'months' => 36, 'created_at' => now(), 'updated_at' => now()]);
        }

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
        DB::table('retention_rules')->where('key', 'learners')->delete();
        foreach (['workplace_checks', 'training_links', 'exam_attempts', 'skill_marks', 'attendances', 'enrolments', 'training_sessions', 'trainings', 'course_questions', 'course_topics', 'courses'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
