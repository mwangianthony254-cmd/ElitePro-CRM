<?php

use App\Support\Access;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSIONS = ['quotations.view', 'quotations.manage', 'quotations.approve'];

    public function up(): void
    {
        Schema::create('quotations', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            // For an enquiry or for a client. An enquiry that becomes a client keeps both.
            $t->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('client_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('client_contact_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('service_category_id')->constrained()->restrictOnDelete();
            $t->string('title');
            $t->text('scope')->nullable();
            $t->text('terms')->nullable();
            $t->decimal('subtotal', 14, 2);
            $t->decimal('discount', 14, 2)->default(0);
            $t->decimal('tax_rate', 5, 2);
            $t->decimal('tax', 14, 2);
            $t->decimal('total', 14, 2);
            $t->decimal('deposit_percent', 5, 2)->nullable();
            $t->date('valid_until')->index();
            // draft, pending_approval, approved, sent, changes_requested, accepted, declined, withdrawn, replaced
            $t->string('status')->default('draft')->index();
            $t->unsignedSmallInteger('version')->default(1);
            $t->foreignId('replaces_id')->nullable()->constrained('quotations')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete(); // who last changed what it says
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 1000)->nullable();
            $t->text('token')->nullable(); // encrypted: the client's private link
            $t->string('token_hash', 64)->nullable()->unique();
            $t->timestamp('sent_at')->nullable();
            $t->string('email_status')->nullable();
            $t->timestamp('opened_at')->nullable();
            $t->timestamp('answered_at')->nullable();
            $t->string('answered_by')->nullable(); // the name the client typed or gave
            $t->string('answer_channel')->nullable(); // link, or how staff heard it
            $t->string('answer_note', 1000)->nullable();
            $t->foreignId('answer_recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('withdrawn_reason', 500)->nullable();
            $t->foreignId('engagement_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
        });
        DB::statement('alter table quotations add constraint quotations_for_someone check (lead_id is not null or client_id is not null)');

        Schema::create('quotation_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('quotation_id')->constrained()->cascadeOnDelete();
            $t->string('description');
            $t->decimal('quantity', 10, 2);
            $t->decimal('unit_price', 14, 2);
            $t->decimal('amount', 14, 2);
            $t->timestamps();
        });

        Schema::table('invoices', fn (Blueprint $t) => $t->foreignId('quotation_id')->nullable()->constrained()->restrictOnDelete());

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
        Schema::table('invoices', fn (Blueprint $t) => $t->dropConstrainedForeignId('quotation_id'));
        Schema::dropIfExists('quotation_items');
        Schema::dropIfExists('quotations');
    }
};
