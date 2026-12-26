<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_categories', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->string('description')->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
        });

        // ---- CRM -----------------------------------------------------------
        Schema::create('clients', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->string('name')->index();
            $t->string('category')->index();
            $t->string('status')->default('prospect')->index();
            $t->string('registration_number')->nullable();
            $t->string('location')->nullable();
            $t->string('county')->nullable()->index();
            $t->string('address')->nullable();
            $t->string('website')->nullable();
            $t->jsonb('social_links')->nullable();
            $t->string('business_size')->nullable();
            $t->unsignedInteger('employees')->nullable();
            $t->unsignedInteger('branches')->nullable();
            $t->text('description')->nullable();
            $t->text('operations')->nullable();
            $t->text('challenges')->nullable();
            $t->string('referral_source')->nullable();
            $t->foreignId('account_manager_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('client_service_category', function (Blueprint $t) {
            $t->foreignId('client_id')->constrained()->cascadeOnDelete();
            $t->foreignId('service_category_id')->constrained()->cascadeOnDelete();
            $t->primary(['client_id', 'service_category_id']);
        });

        Schema::create('client_contacts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('client_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->string('position')->nullable();
            $t->string('phone', 30)->nullable();
            $t->string('whatsapp', 30)->nullable();
            $t->string('email')->nullable();
            $t->boolean('is_primary')->default(false);
            $t->timestamps();
        });

        Schema::create('leads', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->string('business_name');
            $t->string('business_category')->nullable();
            $t->string('contact_name');
            $t->string('phone', 30)->nullable();
            $t->string('email')->nullable();
            $t->string('county')->nullable();
            $t->string('source')->index();
            $t->string('stage')->default('new_enquiry')->index();
            $t->foreignId('service_category_id')->nullable()->constrained()->nullOnDelete();
            $t->decimal('estimated_value', 14, 2)->nullable();
            $t->text('enquiry')->nullable();
            $t->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $t->date('next_follow_up')->nullable()->index();
            $t->string('lost_reason')->nullable();
            $t->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamp('closed_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        // Notes, calls, emails and meetings against a lead or a client.
        Schema::create('interactions', function (Blueprint $t) {
            $t->id();
            $t->morphs('subject');
            $t->string('type');
            $t->text('body');
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('consultations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('lead_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('client_id')->nullable()->constrained()->cascadeOnDelete();
            $t->timestamp('scheduled_at')->index();
            $t->string('channel');
            $t->string('location')->nullable();
            $t->string('status')->default('scheduled');
            $t->text('outcome')->nullable();
            $t->foreignId('host_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        // Ordered checklist shared by client and consultant onboarding.
        Schema::create('onboarding_steps', function (Blueprint $t) {
            $t->id();
            $t->morphs('subject');
            $t->string('key');
            $t->string('label');
            $t->unsignedSmallInteger('position');
            $t->timestamp('completed_at')->nullable();
            $t->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('note', 500)->nullable();
            $t->timestamps();
            $t->unique(['subject_type', 'subject_id', 'key']);
        });

        // ---- Assessments ---------------------------------------------------
        Schema::create('assessment_questions', function (Blueprint $t) {
            $t->id();
            $t->string('category')->index();
            $t->string('area');
            $t->string('prompt', 500);
            $t->string('recommendation', 500);
            $t->unsignedTinyInteger('weight')->default(1);
            $t->unsignedInteger('position')->default(0);
            $t->boolean('active')->default(true);
            $t->timestamps();
        });

        Schema::create('assessments', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->foreignId('client_id')->constrained()->cascadeOnDelete();
            $t->string('title');
            $t->string('status')->default('in_progress')->index();
            $t->foreignId('assessor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->text('summary')->nullable();
            $t->jsonb('scores')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        // Question wording is copied so that editing the form later never
        // rewrites the history of a finished assessment.
        Schema::create('assessment_responses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('assessment_id')->constrained()->cascadeOnDelete();
            $t->foreignId('assessment_question_id')->nullable()->constrained()->nullOnDelete();
            $t->string('category');
            $t->string('area');
            $t->string('prompt', 500);
            $t->string('recommendation', 500);
            $t->unsignedTinyInteger('weight');
            $t->unsignedInteger('position');
            $t->unsignedTinyInteger('score')->nullable();
            $t->text('note')->nullable();
            $t->timestamps();
        });

        Schema::create('improvement_plans', function (Blueprint $t) {
            $t->id();
            $t->foreignId('assessment_id')->constrained()->cascadeOnDelete();
            $t->string('category');
            $t->string('area');
            $t->string('gap', 1000);
            $t->string('action', 1000);
            $t->string('priority');
            $t->date('target_date')->nullable();
            $t->timestamps();
        });

        // ---- Engagements and projects ---------------------------------------
        Schema::create('engagements', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->foreignId('client_id')->constrained()->restrictOnDelete();
            $t->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('service_category_id')->constrained()->restrictOnDelete();
            $t->string('title');
            $t->text('scope')->nullable();
            $t->decimal('contract_value', 14, 2)->default(0);
            $t->date('proposed_start')->nullable();
            $t->date('proposed_end')->nullable();
            $t->string('status')->default('draft')->index();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 1000)->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('consultants', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->foreignId('user_id')->nullable()->unique()->constrained()->nullOnDelete();
            $t->string('name')->index();
            $t->string('email')->unique();
            $t->string('phone', 30)->nullable();
            $t->text('national_id')->nullable(); // encrypted
            $t->string('county')->nullable();
            $t->string('address')->nullable();
            $t->string('title')->nullable();
            $t->text('qualifications')->nullable();
            $t->text('certifications')->nullable();
            $t->unsignedSmallInteger('years_experience')->nullable();
            $t->text('experience')->nullable();
            $t->text('references')->nullable();
            $t->string('portfolio_url')->nullable();
            $t->string('status')->default('applicant')->index(); // applicant, approved, active, rejected
            $t->string('availability')->default('unavailable')->index();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('specialisations', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->boolean('active')->default(true);
            $t->timestamps();
        });

        Schema::create('consultant_specialisation', function (Blueprint $t) {
            $t->foreignId('consultant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('specialisation_id')->constrained()->cascadeOnDelete();
            $t->primary(['consultant_id', 'specialisation_id']);
        });

        Schema::create('consultant_interviews', function (Blueprint $t) {
            $t->id();
            $t->foreignId('consultant_id')->constrained()->cascadeOnDelete();
            $t->timestamp('scheduled_at');
            $t->string('channel');
            $t->foreignId('interviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $t->unsignedTinyInteger('score')->nullable();
            $t->text('evaluation')->nullable();
            $t->string('recommendation')->nullable();
            $t->timestamps();
        });

        Schema::create('projects', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->foreignId('engagement_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $t->foreignId('client_id')->constrained()->restrictOnDelete();
            $t->foreignId('service_category_id')->constrained()->restrictOnDelete();
            $t->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('name');
            $t->text('description')->nullable();
            $t->date('start_date')->nullable();
            $t->date('due_date')->nullable()->index();
            $t->decimal('budget', 14, 2)->default(0);
            $t->decimal('contract_value', 14, 2)->default(0);
            $t->string('priority')->default('medium');
            $t->string('status')->default('not_started')->index();
            $t->timestamp('completed_at')->nullable();
            $t->unsignedTinyInteger('client_rating')->nullable();
            $t->text('client_feedback')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('consultant_assignments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->foreignId('consultant_id')->constrained()->restrictOnDelete();
            $t->string('role')->default('Consultant');
            $t->unsignedTinyInteger('allocation')->default(50);
            $t->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('ended_at')->nullable();
            $t->timestamps();
            $t->index(['consultant_id', 'ended_at']);
        });

        Schema::create('project_milestones', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->foreignId('consultant_id')->nullable()->constrained()->nullOnDelete();
            $t->string('name');
            $t->text('description')->nullable();
            $t->date('due_date')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('project_tasks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->foreignId('milestone_id')->nullable()->constrained('project_milestones')->nullOnDelete();
            $t->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('title');
            $t->text('description')->nullable();
            $t->string('status')->default('todo')->index();
            $t->string('priority')->default('medium');
            $t->unsignedTinyInteger('progress')->default(0);
            $t->date('start_date')->nullable();
            $t->date('due_date')->nullable()->index();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('project_deliverables', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->foreignId('milestone_id')->nullable()->constrained('project_milestones')->nullOnDelete();
            $t->string('title');
            $t->text('description')->nullable();
            $t->date('due_date')->nullable();
            $t->string('status')->default('draft')->index();
            $t->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('submitted_at')->nullable();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->text('review_note')->nullable();
            $t->timestamps();
        });

        Schema::create('project_comments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('project_id')->constrained()->cascadeOnDelete();
            $t->foreignId('task_id')->nullable()->constrained('project_tasks')->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->text('body');
            $t->timestamps();
        });

        // ---- Documents -----------------------------------------------------
        Schema::create('documents', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->string('category')->index();
            $t->nullableMorphs('owner'); // client, project, consultant or deliverable
            // Denormalised so isolation can be enforced in one indexed condition.
            $t->foreignId('client_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('project_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('consultant_id')->nullable()->constrained()->restrictOnDelete();
            $t->date('expires_at')->nullable()->index();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('document_versions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('document_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('version');
            $t->string('path');
            $t->string('original_name');
            $t->string('mime');
            $t->unsignedBigInteger('size');
            $t->string('sha256', 64);
            $t->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['document_id', 'version']);
        });

        // ---- Billing records (the full finance module is Phase 3) ------------
        Schema::create('invoices', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();
            $t->foreignId('client_id')->constrained()->restrictOnDelete();
            $t->foreignId('project_id')->nullable()->constrained()->restrictOnDelete();
            $t->date('invoice_date')->index();
            $t->date('due_date');
            $t->string('description', 500)->nullable();
            $t->decimal('subtotal', 14, 2)->default(0);
            $t->decimal('tax', 14, 2)->default(0);
            $t->decimal('total', 14, 2)->default(0);
            $t->timestamp('voided_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('invoice_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $t->string('description');
            $t->decimal('quantity', 10, 2);
            $t->decimal('unit_price', 14, 2);
            $t->decimal('amount', 14, 2);
            $t->timestamps();
        });

        Schema::create('payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $t->decimal('amount', 14, 2);
            $t->string('method');
            $t->string('reference')->nullable()->unique();
            $t->date('paid_on')->index();
            $t->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['payments', 'invoice_items', 'invoices', 'document_versions', 'documents', 'project_comments',
            'project_deliverables', 'project_tasks', 'project_milestones', 'consultant_assignments', 'projects',
            'consultant_interviews', 'consultant_specialisation', 'specialisations', 'consultants', 'engagements',
            'improvement_plans', 'assessment_responses', 'assessments', 'assessment_questions', 'onboarding_steps',
            'consultations', 'interactions', 'leads', 'client_contacts', 'client_service_category', 'clients',
            'service_categories'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
