<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const BUSINESS = ['subcounty', 'town', 'map_url', 'latitude', 'longitude', 'operating_model', 'target_clientele', 'workstations',
        'training_needs', 'revenue_range', 'price_level', 'investment_range', 'management_structure', 'maturity', 'client_since'];

    public function up(): void
    {
        Schema::create('business_tiers', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->string('description')->nullable();
            $t->unsignedTinyInteger('min_score');
            $t->boolean('active')->default(true);
            $t->timestamps();
        });

        Schema::table('clients', function (Blueprint $t) {
            $t->string('subcounty', 100)->nullable();
            $t->string('town', 100)->nullable();
            $t->string('map_url', 1000)->nullable();
            $t->decimal('latitude', 9, 6)->nullable();
            $t->decimal('longitude', 9, 6)->nullable();
            $t->string('operating_model')->nullable();
            $t->string('target_clientele')->nullable();
            $t->unsignedInteger('workstations')->nullable();
            $t->text('training_needs')->nullable();
            $t->string('revenue_range')->nullable();
            $t->string('price_level')->nullable();
            $t->string('investment_range')->nullable();
            $t->string('management_structure')->nullable();
            $t->string('maturity')->nullable();
            $t->foreignId('tier_id')->nullable()->index()->constrained('business_tiers')->nullOnDelete();
            $t->date('client_since')->nullable(); // empty while a business is only a prospect
        });
        DB::statement("update clients set client_since = created_at::date where status not in ('prospect', 'lead')");

        // The mapped business an enquiry is about. client_id stays empty until the lead is won.
        Schema::table('leads', fn (Blueprint $t) => $t->foreignId('business_id')->nullable()->constrained('clients')->nullOnDelete());

        Schema::table('consultants', function (Blueprint $t) {
            $t->jsonb('counties_served')->nullable();
            $t->decimal('expected_fee', 12, 2)->nullable();
            $t->string('fee_unit')->nullable();
            $t->text('kra_pin')->nullable(); // encrypted
            $t->date('tax_certificate_expires_on')->nullable();
            $t->string('source')->nullable();
        });

        // Alerts can now be about a new enquiry or application, not only a project.
        DB::statement('alter table alerts alter column project_id drop not null');
    }

    public function down(): void
    {
        DB::statement('delete from alerts where project_id is null');
        DB::statement('alter table alerts alter column project_id set not null');
        Schema::table('consultants', fn (Blueprint $t) => $t->dropColumn(['counties_served', 'expected_fee', 'fee_unit', 'kra_pin', 'tax_certificate_expires_on', 'source']));
        Schema::table('leads', fn (Blueprint $t) => $t->dropConstrainedForeignId('business_id'));
        Schema::table('clients', function (Blueprint $t) {
            $t->dropConstrainedForeignId('tier_id');
            $t->dropColumn(self::BUSINESS);
        });
        Schema::dropIfExists('business_tiers');
    }
};