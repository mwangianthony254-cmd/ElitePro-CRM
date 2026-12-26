<?php

use App\Support\Access;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSIONS = ['loyalty.view', 'loyalty.manage', 'loyalty.approve'];

    public function up(): void
    {
        // One row. Nothing earns points until management turns the programme on.
        Schema::create('loyalty_settings', function (Blueprint $t) {
            $t->id();
            $t->boolean('points_on')->default(false);
            $t->unsignedInteger('kes_per_point')->default(1000);
            $t->decimal('referral_rate', 5, 2)->default(5);
            $t->unsignedSmallInteger('quiet_days')->default(90);
            $t->timestamps();
        });
        DB::table('loyalty_settings')->insert(['created_at' => now(), 'updated_at' => now()]);

        Schema::create('referrers', function (Blueprint $t) {
            $t->id();
            $t->string('code')->unique(); // on the link they share
            $t->string('type')->index(); // client, consultant, staff, professional, partner, ambassador
            $t->foreignId('client_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $t->foreignId('consultant_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $t->string('name')->nullable(); // only for people who have no other record
            $t->string('phone')->nullable();
            $t->string('email')->nullable();
            $t->decimal('rate', 5, 2)->nullable(); // none: the standard rate
            $t->boolean('active')->default(true);
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('erased_at')->nullable();
            $t->timestamps();
        });
        DB::statement('alter table referrers add constraint referrers_one_person check (num_nonnulls(client_id, consultant_id, user_id, name) = 1)');

        Schema::table('leads', function (Blueprint $t) {
            $t->foreignId('referrer_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->decimal('referral_rate', 5, 2)->nullable(); // as agreed on the day of the referral
            $t->timestamp('referred_at')->nullable();
            $t->foreignId('referral_recorded_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('referral_rewards', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->foreignId('lead_id')->unique()->constrained()->restrictOnDelete(); // one reward for each referral
            $t->foreignId('referrer_id')->constrained()->restrictOnDelete();
            $t->decimal('value', 14, 2);
            $t->decimal('rate', 5, 2);
            $t->decimal('amount', 14, 2);
            $t->string('status')->index(); // approved, refused, paid
            $t->string('note', 500)->nullable();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->foreignId('earning_id')->nullable()->unique()->constrained()->restrictOnDelete(); // consultants and staff are paid with their other earnings
            $t->foreignId('expense_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $t->date('paid_on')->nullable();
            $t->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('loyalty_benefits', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('kind'); // training, consultation, discount, other
            $t->unsignedInteger('points');
            $t->string('description', 1000)->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::create('loyalty_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('client_id')->constrained()->restrictOnDelete();
            $t->string('kind'); // earned, redeemed, adjusted
            $t->integer('points');
            $t->string('description', 500);
            $t->foreignId('payment_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $t->foreignId('loyalty_benefit_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('client_followups', function (Blueprint $t) {
            $t->id();
            $t->foreignId('client_id')->constrained()->cascadeOnDelete();
            $t->string('reason'); // renewal, quiet, low_rating, complaint, service, referral, other
            $t->string('note', 1000)->nullable();
            $t->date('due_on')->index();
            $t->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('support_package_id')->nullable()->unique()->constrained()->nullOnDelete(); // made by the system for a renewal
            $t->timestamp('done_at')->nullable();
            $t->foreignId('done_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('outcome')->nullable();
            $t->text('result')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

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
        foreach (['client_followups', 'loyalty_entries', 'loyalty_benefits', 'referral_rewards'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('leads', function (Blueprint $t) {
            $t->dropConstrainedForeignId('referral_recorded_by');
            $t->dropConstrainedForeignId('referrer_id');
            $t->dropColumn(['referral_rate', 'referred_at']);
        });
        Schema::dropIfExists('referrers');
        Schema::dropIfExists('loyalty_settings');
    }
};
