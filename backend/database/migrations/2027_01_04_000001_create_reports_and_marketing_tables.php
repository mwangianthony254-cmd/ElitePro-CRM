<?php

use App\Support\Access;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSIONS = ['reports.view', 'marketing.view', 'marketing.deliver', 'marketing.manage'];

    public function up(): void
    {
        // Reports the system announces. Only the period is kept: the figures are always worked out from the records.
        Schema::create('report_runs', function (Blueprint $t) {
            $t->id();
            $t->string('key');
            $t->date('from_on');
            $t->date('to_on');
            $t->timestamps();
            $t->unique(['key', 'from_on', 'to_on']);
        });

        // A person hired by a client through the company.
        Schema::create('placements', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->foreignId('client_id')->constrained()->restrictOnDelete();
            $t->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('consultant_id')->nullable()->constrained()->nullOnDelete(); // who recruited them
            $t->string('name');
            $t->string('phone')->nullable();
            $t->string('email')->nullable();
            $t->string('job_title');
            $t->date('started_on')->index();
            $t->date('left_on')->nullable();
            $t->string('note', 1000)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('erased_at')->nullable();
            $t->timestamps();
        });

        // One client's digital marketing, or the company's own when there is no client.
        Schema::create('marketing_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->foreignId('client_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('consultant_id')->nullable()->constrained()->restrictOnDelete(); // who does the work: a consultant, or
            $t->foreignId('user_id')->nullable()->constrained()->restrictOnDelete(); // a member of staff
            $t->string('name');
            $t->date('starts_on');
            $t->date('ends_on')->nullable();
            $t->jsonb('channels');
            $t->boolean('client_approves')->default(false);
            $t->decimal('monthly_ad_budget', 12, 2)->nullable();
            $t->text('brand')->nullable();
            $t->text('audience')->nullable();
            $t->text('strategy')->nullable();
            $t->string('mood_board_url', 1000)->nullable();
            $t->string('status')->default('active')->index(); // active, ended
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        DB::statement('alter table marketing_accounts add constraint marketing_accounts_one_person check (num_nonnulls(consultant_id, user_id) <= 1)');

        // What was promised, for example three posts each day.
        Schema::create('content_quotas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('marketing_account_id')->constrained()->cascadeOnDelete();
            $t->string('channel');
            $t->string('kind');
            $t->unsignedSmallInteger('quantity');
            $t->string('per'); // day, week, month
            $t->timestamps();
            $t->unique(['marketing_account_id', 'channel', 'kind']);
        });
        Schema::create('campaigns', function (Blueprint $t) {
            $t->id();
            $t->foreignId('marketing_account_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->string('objective', 1000)->nullable();
            $t->string('audience', 1000)->nullable();
            $t->date('starts_on');
            $t->date('ends_on');
            $t->decimal('budget', 12, 2)->nullable();
            $t->timestamps();
        });
        Schema::create('content_items', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->foreignId('marketing_account_id')->constrained()->cascadeOnDelete();
            $t->foreignId('campaign_id')->nullable()->constrained()->nullOnDelete();
            $t->string('channel');
            $t->string('kind');
            $t->string('topic')->nullable(); // educational, promotional, testimonial, behind_scenes, other
            $t->string('title');
            $t->text('caption')->nullable();
            $t->string('draft_url', 1000)->nullable(); // the design or video, kept where it was made
            $t->timestamp('planned_at')->index();
            $t->unsignedSmallInteger('quantity')->default(1); // stories are planned as one entry
            $t->boolean('shows_people')->default(false);
            $t->string('permission_note', 500)->nullable(); // how the people shown agreed
            $t->string('status')->default('draft')->index(); // draft, waiting, changes, approved, published, skipped
            $t->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('client_contact_id')->nullable()->constrained()->nullOnDelete(); // the contact who decided
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 1000)->nullable();
            $t->timestamp('published_at')->nullable();
            $t->unsignedSmallInteger('published_quantity')->nullable();
            $t->string('url', 1000)->nullable();
            $t->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('skip_reason', 500)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        // Typed in from each platform until direct connections exist.
        Schema::create('marketing_results', function (Blueprint $t) {
            $t->id();
            $t->foreignId('marketing_account_id')->constrained()->cascadeOnDelete();
            $t->foreignId('campaign_id')->nullable()->constrained()->nullOnDelete();
            $t->string('channel');
            $t->date('starts_on');
            $t->date('ends_on')->index();
            foreach (['reach', 'engagement', 'followers', 'website_visits', 'leads', 'bookings', 'sales', 'reviews'] as $n) {
                $t->unsignedInteger($n)->nullable();
            }
            $t->decimal('review_score', 2, 1)->nullable();
            $t->decimal('ad_spend', 12, 2)->nullable();
            $t->decimal('ad_income', 14, 2)->nullable();
            $t->string('note', 1000)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        DB::statement('create unique index marketing_results_once on marketing_results (marketing_account_id, channel, coalesce(campaign_id, 0), starts_on, ends_on)');
        Schema::create('marketing_links', function (Blueprint $t) {
            $t->id();
            $t->foreignId('marketing_account_id')->constrained()->cascadeOnDelete();
            $t->foreignId('client_contact_id')->constrained()->cascadeOnDelete();
            $t->text('token');
            $t->string('token_hash', 64)->unique();
            $t->string('email_status')->nullable();
            $t->timestamp('opened_at')->nullable();
            $t->timestamps();
            $t->unique(['marketing_account_id', 'client_contact_id']);
        });

        if (DB::table('retention_rules')->exists()) {
            DB::table('retention_rules')->insertOrIgnore(['key' => 'placements', 'purpose' => 'To support the client and the person after the placement, and to answer questions about it.', 'months' => 24, 'created_at' => now(), 'updated_at' => now()]);
        }
        if (DB::table('roles')->exists() && DB::table('roles')->where('key', 'digital_marketing')->doesntExist()) {
            [$name, $two] = Access::ROLES['digital_marketing'];
            DB::table('roles')->insert(['key' => 'digital_marketing', 'name' => $name, 'requires_two_factor' => $two, 'created_at' => now(), 'updated_at' => now()]);
            $granted = DB::table('permissions')->whereIn('key', Access::ROLES['digital_marketing'][2])->pluck('id');
            $role = DB::table('roles')->where('key', 'digital_marketing')->value('id');
            DB::table('permission_role')->insertOrIgnore($granted->map(fn ($id) => ['permission_id' => $id, 'role_id' => $role])->all());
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
        DB::table('retention_rules')->where('key', 'placements')->delete();
        // A role that people hold is left in place.
        DB::table('roles')->where('key', 'digital_marketing')->whereNotIn('id', DB::table('users')->whereNotNull('role_id')->select('role_id'))->delete();
        foreach (['marketing_links', 'marketing_results', 'content_items', 'campaigns', 'content_quotas', 'marketing_accounts', 'placements', 'report_runs'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
