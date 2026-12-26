<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The owner's own money for the new business. projects.budget is what the work costs Salons Assured.
        Schema::table('projects', fn (Blueprint $t) => $t->decimal('investment_budget', 14, 2)->nullable());

        // A milestone is a stage of the project.
        Schema::table('project_milestones', function (Blueprint $t) {
            $t->date('start_date')->nullable();
            $t->decimal('budget', 14, 2)->nullable(); // the owner's money planned for this stage
            $t->boolean('needs_approval')->default(false); // the owner must agree before it can be completed
        });

        Schema::create('milestone_dependencies', function (Blueprint $t) {
            $t->foreignId('milestone_id')->constrained('project_milestones')->cascadeOnDelete();
            $t->foreignId('needs_id')->constrained('project_milestones')->cascadeOnDelete();
            $t->primary(['milestone_id', 'needs_id']);
        });
        DB::statement('alter table milestone_dependencies add constraint milestone_needs_another check (milestone_id <> needs_id)');

        // What the owner has spent. Never part of the company's own expenses or profit.
        Schema::create('project_costs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->foreignId('milestone_id')->constrained('project_milestones')->cascadeOnDelete();
            $t->string('description');
            $t->string('supplier')->nullable();
            $t->decimal('amount', 14, 2);
            $t->date('spent_on');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('project_decisions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->foreignId('milestone_id')->nullable()->constrained('project_milestones')->cascadeOnDelete();
            $t->foreignId('deliverable_id')->nullable()->constrained('project_deliverables')->nullOnDelete(); // the file the owner should look at
            $t->unsignedInteger('file_version')->nullable(); // the version they were asked about, even if a newer one follows
            $t->string('title');
            $t->text('details')->nullable();
            $t->jsonb('options')->nullable(); // choose one of these; without them it is approve or ask for changes
            $t->date('answer_by')->nullable();
            $t->string('status')->default('waiting')->index(); // waiting, approved, changes_requested, withdrawn
            $t->string('choice')->nullable();
            $t->string('answer_note', 1000)->nullable();
            $t->foreignId('client_contact_id')->nullable()->constrained()->nullOnDelete(); // who answered
            $t->timestamp('answered_at')->nullable();
            $t->string('answer_channel')->nullable(); // link, or how staff heard it
            $t->foreignId('answer_recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('project_payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->foreignId('milestone_id')->nullable()->constrained('project_milestones')->cascadeOnDelete(); // none: due when the project starts
            $t->string('name');
            $t->decimal('amount', 14, 2); // before VAT
            $t->foreignId('invoice_id')->nullable()->unique()->constrained()->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('project_links', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->foreignId('client_contact_id')->constrained()->cascadeOnDelete();
            $t->text('token'); // encrypted
            $t->string('token_hash', 64)->unique();
            $t->string('email_status')->nullable();
            $t->timestamp('opened_at')->nullable();
            $t->timestamps();
            $t->unique(['project_id', 'client_contact_id']);
        });
    }

    public function down(): void
    {
        foreach (['project_links', 'project_payments', 'project_decisions', 'project_costs', 'milestone_dependencies'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('project_milestones', fn (Blueprint $t) => $t->dropColumn(['start_date', 'budget', 'needs_approval']));
        Schema::table('projects', fn (Blueprint $t) => $t->dropColumn('investment_budget'));
    }
};
