<?php

use App\Support\Access;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSIONS = ['pay.approve', 'pay.own'];

    public function up(): void
    {
        // Finance keeps the rates. Nothing is paid under a rate until someone confirms it.
        Schema::create('tax_categories', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->decimal('rate', 5, 2);
            $t->decimal('monthly_exemption', 12, 2)->nullable(); // no tax while a month's fees stay at or under this
            $t->unsignedSmallInteger('remit_days')->default(5); // working days after the payment
            $t->boolean('active')->default(true);
            $t->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamps();
        });

        Schema::table('consultants', function (Blueprint $t) {
            $t->string('tax_residency')->nullable(); // resident, eac, non_resident
            $t->string('engagement_type')->nullable();
            $t->foreignId('tax_category_id')->nullable()->constrained()->restrictOnDelete();
            $t->string('pay_method')->nullable();
            $t->text('pay_account')->nullable(); // encrypted
        });

        // What was agreed with one person. A change is a new agreement, so past earnings can always be explained.
        Schema::create('pay_agreements', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->foreignId('consultant_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $t->string('kind'); // delivery, acquisition, retainer, transport, communication
            $t->decimal('rate', 5, 2)->nullable(); // percent, for commissions
            $t->decimal('amount', 12, 2)->nullable(); // each month, for the rest
            $t->string('payable_when')->default('approved'); // approved, client_paid
            $t->foreignId('service_category_id')->nullable()->constrained()->restrictOnDelete();
            $t->date('starts_on');
            $t->date('ends_on')->nullable();
            $t->text('notes')->nullable();
            $t->string('status')->default('pending')->index(); // pending, approved, rejected
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
        });
        DB::statement('alter table pay_agreements add constraint pay_agreements_one_payee check (num_nonnulls(consultant_id, user_id) = 1)');

        Schema::table('visits', function (Blueprint $t) {
            $t->decimal('work_value', 12, 2)->nullable(); // what the client pays for this work, before VAT
            $t->foreignId('pay_agreement_id')->nullable()->constrained()->nullOnDelete(); // set when the fee was worked out from it
        });

        Schema::create('tax_remittances', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->decimal('amount', 14, 2);
            $t->date('paid_on')->index();
            $t->string('reference')->unique();
            $t->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('payouts', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->foreignId('consultant_id')->constrained()->restrictOnDelete();
            $t->string('status')->default('prepared')->index(); // prepared, approved, paid, cancelled
            $t->date('pay_on')->index();
            $t->decimal('gross', 14, 2);
            $t->decimal('taxable', 14, 2);
            $t->decimal('tax_base', 14, 2); // can include earlier payments of the month that were under the exemption
            $t->decimal('tax_rate', 5, 2);
            $t->decimal('tax', 14, 2);
            $t->decimal('net', 14, 2);
            $t->foreignId('tax_category_id')->constrained()->restrictOnDelete();
            $t->text('payee_name'); // encrypted: tax records must still name the person if their profile is erased
            $t->text('payee_pin')->nullable(); // encrypted
            $t->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->string('cancel_reason', 500)->nullable();
            $t->date('paid_on')->nullable()->index();
            $t->string('method')->nullable();
            $t->string('reference')->nullable()->unique();
            $t->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $t->date('tax_due_on')->nullable();
            $t->foreignId('tax_remittance_id')->nullable()->constrained()->restrictOnDelete();
            $t->string('certificate_no')->nullable()->unique();
            $t->timestamps();
        });

        Schema::create('earnings', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->foreignId('consultant_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $t->string('kind')->index();
            $t->string('description');
            $t->decimal('amount', 14, 2);
            $t->boolean('taxable')->default(true);
            $t->decimal('base', 14, 2)->nullable(); // what a percentage was taken of
            $t->decimal('rate', 5, 2)->nullable();
            $t->date('earned_on')->index();
            $t->string('status')->default('earned')->index(); // earned, approved, paid, rejected
            $t->boolean('awaits_client')->default(false); // not payable until the invoice is paid
            $t->foreignId('invoice_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('client_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('project_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('visit_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $t->foreignId('payment_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('pay_agreement_id')->nullable()->constrained()->restrictOnDelete();
            $t->char('period', 7)->nullable(); // the month of a monthly amount
            $t->foreignId('payout_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 500)->nullable();
            $t->date('settled_on')->nullable();
            $t->string('payroll_reference')->nullable(); // staff commissions are paid with their salary
            $t->timestamps();
            // The same month or the same client payment can never earn twice.
            $t->unique(['pay_agreement_id', 'period']);
            $t->unique(['pay_agreement_id', 'payment_id']);
        });
        DB::statement('alter table earnings add constraint earnings_one_payee check (num_nonnulls(consultant_id, user_id) = 1)');

        Schema::create('expenses', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->string('category')->index();
            $t->string('description');
            $t->string('supplier')->nullable();
            $t->decimal('amount', 14, 2);
            $t->date('spent_on')->index();
            $t->string('method')->nullable();
            $t->string('reference')->nullable();
            $t->foreignId('client_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('project_id')->nullable()->constrained()->restrictOnDelete();
            $t->string('status')->default('pending')->index(); // pending, approved, rejected
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 500)->nullable();
            $t->timestamps();
        });

        // Work validated before this existed still has to be paid.
        DB::statement("insert into earnings (consultant_id, kind, description, amount, base, earned_on, status, client_id, project_id, visit_id, decided_by, decided_at, created_at, updated_at)
            select consultant_id, 'delivery', left(title, 255), approved_fee, null, starts_at::date, case status when 'reconciled' then 'approved' else 'earned' end, client_id, project_id, id, reconciled_by, reconciled_at, validated_at, validated_at
            from visits where status in ('validated', 'reconciled') and approved_fee > 0");
        DB::statement("update earnings set code = 'ER-' || lpad(id::text, 4, '0')");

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
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('earnings');
        Schema::dropIfExists('payouts');
        Schema::dropIfExists('tax_remittances');
        Schema::table('visits', function (Blueprint $t) {
            $t->dropConstrainedForeignId('pay_agreement_id');
            $t->dropColumn('work_value');
        });
        Schema::dropIfExists('pay_agreements');
        Schema::table('consultants', function (Blueprint $t) {
            $t->dropConstrainedForeignId('tax_category_id');
            $t->dropColumn(['tax_residency', 'engagement_type', 'pay_method', 'pay_account']);
        });
        Schema::dropIfExists('tax_categories');
    }
};
