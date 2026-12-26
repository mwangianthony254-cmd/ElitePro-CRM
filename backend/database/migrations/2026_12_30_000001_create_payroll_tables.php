<?php

use App\Support\Access;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSIONS = ['payroll.view', 'payroll.manage'];

    public function up(): void
    {
        // A new set of figures starts on the first of a month. Payroll never runs on a set that nobody has confirmed.
        Schema::create('payroll_rates', function (Blueprint $t) {
            $t->id();
            $t->char('starts_month', 7)->unique();
            $t->jsonb('bands'); // [{"size": 24000, "rate": 10}, ...]; the last size is null
            $t->decimal('personal_relief', 10, 2);
            $t->decimal('insurance_relief_rate', 5, 2);
            $t->decimal('insurance_relief_cap', 10, 2);
            $t->decimal('pension_cap', 10, 2); // NSSF and pension together
            $t->decimal('mortgage_cap', 10, 2);
            $t->decimal('nssf_rate', 5, 2);
            $t->decimal('nssf_lower', 12, 2);
            $t->decimal('nssf_upper', 12, 2);
            $t->decimal('shif_rate', 5, 2);
            $t->decimal('shif_minimum', 10, 2);
            $t->decimal('housing_rate', 5, 2);
            $t->boolean('housing_on_extras')->default(true); // commission, bonus and overtime as well as regular pay
            $t->decimal('nita_levy', 10, 2);
            $t->unsignedSmallInteger('remit_day')->default(9);
            $t->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamps();
        });

        // Not every employee can sign in, so the account is optional.
        Schema::create('employees', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->foreignId('user_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $t->string('name');
            $t->string('email')->nullable();
            $t->string('phone')->nullable();
            $t->string('job_title')->nullable();
            $t->date('starts_on')->nullable();
            $t->date('ends_on')->nullable();
            $t->decimal('basic_salary', 12, 2);
            $t->boolean('resident')->default(true);
            $t->decimal('insurance_premium', 12, 2)->default(0); // each month, for tax relief only
            $t->decimal('mortgage_interest', 12, 2)->default(0);
            foreach (['national_id', 'kra_pin', 'nssf_no', 'shif_no', 'pay_account'] as $secret) {
                $t->text($secret)->nullable(); // encrypted
            }
            $t->string('pay_method')->nullable();
            $t->timestamp('erased_at')->nullable();
            $t->timestamps();
        });

        Schema::create('payroll_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->string('kind');
            $t->string('name');
            $t->decimal('amount', 12, 2);
            $t->char('from_month', 7);
            $t->char('to_month', 7)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('payroll_runs', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->char('month', 7)->index();
            $t->string('status')->default('prepared')->index(); // prepared, approved, paid, cancelled
            $t->date('pay_on');
            $t->date('cost_on')->index(); // the day it counts as a cost: always inside the month
            $t->date('due_on'); // when the deductions must reach each authority
            $t->jsonb('rates'); // the figures used, kept as they were
            foreach (['gross', 'commission', 'expenses_repaid', 'employer_cost', 'net'] as $sum) {
                $t->decimal($sum, 14, 2)->default(0);
            }
            $t->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->string('cancel_reason', 500)->nullable();
            $t->date('paid_on')->nullable()->index();
            $t->string('reference')->nullable();
            $t->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        DB::statement("create unique index payroll_runs_one_a_month on payroll_runs (month) where status <> 'cancelled'");

        Schema::create('payslips', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->foreignId('payroll_run_id')->constrained()->restrictOnDelete();
            $t->foreignId('employee_id')->constrained()->restrictOnDelete();
            $t->text('payee'); // encrypted: name, job title and numbers, because tax records must outlive the profile
            $t->jsonb('lines'); // pay and deductions, as printed
            foreach (['gross', 'commission', 'expenses_repaid', 'nssf', 'nssf_employer', 'shif', 'housing', 'housing_employer', 'nita', 'pension', 'mortgage', 'taxable', 'tax', 'relief', 'insurance_relief', 'paye', 'advance', 'third_party', 'net'] as $amount) {
                $t->decimal($amount, 14, 2)->default(0);
            }
            $t->timestamps();
            $t->unique(['payroll_run_id', 'employee_id']);
        });

        Schema::create('payroll_remittances', function (Blueprint $t) {
            $t->id();
            $t->foreignId('payroll_run_id')->constrained()->restrictOnDelete();
            $t->string('kind'); // paye, nssf, shif, housing, nita, pension, third_party
            $t->decimal('amount', 14, 2);
            $t->date('paid_on')->index();
            $t->string('reference');
            $t->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['payroll_run_id', 'kind']);
        });

        Schema::table('earnings', fn (Blueprint $t) => $t->foreignId('payroll_run_id')->nullable()->constrained()->restrictOnDelete());

        foreach ([...self::PERMISSIONS, 'pay.own'] as $key) {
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
        Schema::table('earnings', fn (Blueprint $t) => $t->dropConstrainedForeignId('payroll_run_id'));
        foreach (['payroll_remittances', 'payslips', 'payroll_runs', 'payroll_items', 'employees', 'payroll_rates'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
