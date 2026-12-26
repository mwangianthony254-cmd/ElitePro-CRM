<?php

use App\Support\Access;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PEOPLE = ['leads', 'client_contacts', 'consultants', 'users'];

    private const PERMISSIONS = ['consents.manage', 'privacy.view', 'privacy.manage', 'privacy.erase'];

    public function up(): void
    {
        foreach (self::PEOPLE as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->timestamp('erased_at')->nullable());
        }

        // Published wording never changes; a new version is published instead.
        Schema::create('privacy_notices', function (Blueprint $t) {
            $t->id();
            $t->string('audience')->index(); // clients, consultants
            $t->unsignedInteger('version')->nullable();
            $t->text('body');
            $t->timestamp('published_at')->nullable();
            $t->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['audience', 'version']);
        });

        Schema::create('consents', function (Blueprint $t) {
            $t->id();
            $t->morphs('subject');
            $t->string('purpose')->index();
            $t->foreignId('privacy_notice_id')->nullable()->constrained()->restrictOnDelete();
            $t->date('given_on');
            $t->string('channel');
            $t->string('evidence', 500)->nullable();
            $t->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('withdrawn_at')->nullable();
            $t->foreignId('withdrawn_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('withdrawal_note', 500)->nullable();
            $t->timestamps();
        });

        Schema::create('data_requests', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->string('type')->index();
            $t->string('status')->default('open')->index(); // open, completed, refused
            $t->string('requester_name');
            $t->string('contact')->nullable();
            $t->text('details')->nullable();
            $t->date('received_on');
            $t->date('due_on')->index();
            $t->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('verified_at')->nullable();
            $t->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('verification', 500)->nullable();
            $t->text('outcome')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('erased_at')->nullable();
            $t->timestamps();
        });

        // Records in the system that belong to the person who made the request.
        Schema::create('data_request_people', function (Blueprint $t) {
            $t->id();
            $t->foreignId('data_request_id')->constrained()->cascadeOnDelete();
            $t->morphs('subject');
            $t->timestamps();
            $t->unique(['data_request_id', 'subject_type', 'subject_id']);
        });

        Schema::create('retention_rules', function (Blueprint $t) {
            $t->id();
            $t->string('key')->unique();
            $t->string('purpose', 500);
            $t->unsignedSmallInteger('months');
            $t->boolean('active')->default(false);
            $t->timestamp('reviewed_at')->nullable();
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        // Existing installations: give the default roles their new rights without touching the others.
        if (DB::table('roles')->exists()) {
            foreach (self::PERMISSIONS as $key) {
                [$group, $name] = Access::PERMISSIONS[$key];
                DB::table('permissions')->updateOrInsert(['key' => $key], ['group' => $group, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
                $permission = DB::table('permissions')->where('key', $key)->value('id');
                foreach (Access::ROLES as $role => [, , $defaults]) {
                    $id = DB::table('roles')->where('key', $role)->value('id');
                    if ($id && ($defaults === '*' || in_array($key, $defaults, true))) {
                        DB::table('permission_role')->insertOrIgnore(['permission_id' => $permission, 'role_id' => $id]);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        foreach (['retention_rules', 'data_request_people', 'data_requests', 'consents', 'privacy_notices'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (self::PEOPLE as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('erased_at'));
        }
        DB::table('permissions')->whereIn('key', self::PERMISSIONS)->delete();
    }
};
