<?php

namespace Database\Seeders;

use App\Models\AssessmentQuestion;
use App\Models\BusinessTier;
use App\Models\Department;
use App\Models\Permission;
use App\Models\PrivacyNotice;
use App\Models\RetentionRule;
use App\Models\Role;
use App\Models\PayrollRate;
use App\Models\ServiceCategory;
use App\Models\Specialisation;
use App\Models\TaxCategory;
use App\Services\Retention;
use App\Support\Access;
use Illuminate\Database\Seeder;

/** Data every installation needs. Safe to run again: it never overwrites edits made in Settings. */
class ReferenceSeeder extends Seeder
{
    public function run(): void
    {
        foreach (Access::PERMISSIONS as $key => [$group, $name]) {
            Permission::updateOrCreate(['key' => $key], compact('group', 'name'));
        }
        foreach (Access::ROLES as $key => [$name, $twoFactor, $permissions]) {
            $role = Role::firstOrCreate(['key' => $key], ['name' => $name, 'requires_two_factor' => $twoFactor]);
            if ($role->wasRecentlyCreated || $permissions === '*') {
                $role->permissions()->sync(Permission::when($permissions !== '*', fn ($q) => $q->whereIn('key', $permissions))->pluck('id'));
            }
        }
        foreach (['Management', 'Business Development', 'Operations', 'Finance', 'Recruitment', 'Training'] as $name) {
            Department::firstOrCreate(compact('name'));
        }
        foreach (['Recruitment' => 'Recruitment and staffing', 'Training' => 'Training and development', 'Business Systems' => 'Procedures, documents and accountability',
            'Business Setup' => 'Planning, premises and launch', 'Digital Growth' => 'Websites and digital marketing', 'Management Consultancy' => 'Ongoing advisory support'] as $name => $description) {
            ServiceCategory::firstOrCreate(compact('name'), compact('description'));
        }
        foreach (['Business Management', 'Salon Operations', 'Recruitment', 'Human Resource Management', 'Marketing', 'Digital Marketing', 'Finance',
            'Business Systems', 'Training', 'Customer Experience', 'Business Development', 'Strategic Planning',
            'Hairdressing', 'Barbering', 'Hair Colouring', 'Hair Treatments and Scalp Care', 'Shampooing', 'Braiding', 'Wig Installation', 'Nail Technology', 'Manicure and Pedicure',
            'Advanced Facials', 'Aesthetics', 'Massage Therapy', 'Waxing', 'Eyelash Installation', 'Beauty Therapy', 'Product and Equipment Knowledge', 'Hygiene, Health and Safety'] as $name) {
            Specialisation::firstOrCreate(compact('name'));
        }
        if (BusinessTier::doesntExist()) {
            foreach ([['Tier 1', 'Luxury and large-scale establishments', 80], ['Tier 2', 'Premium and high-end establishments', 60], ['Tier 3', 'Established medium-sized businesses', 40],
                ['Tier 4', 'Small and developing businesses', 20], ['Tier 5', 'Micro-businesses and startups', 0]] as [$name, $description, $min_score]) {
                BusinessTier::create(compact('name', 'description', 'min_score'));
            }
        }
        // Rates published by KRA, checked in December 2026. Finance must confirm each one with its accountant before it is used.
        if (TaxCategory::doesntExist()) {
            foreach ([['Resident: professional, training and management fees', 5, 24000], ['Citizen of another East African Community state: consultancy fees', 15, null], ['Non-resident: professional, training and management fees', 20, null]] as [$name, $rate, $monthly_exemption]) {
                TaxCategory::create(compact('name', 'rate', 'monthly_exemption'));
            }
        }
        // From KRA's 2026/27 PAYE brochure and the NSSF notice of February 2026. NSSF limits from February 2027 were not announced yet.
        if (PayrollRate::doesntExist()) {
            PayrollRate::create(['starts_month' => '2026-02', 'bands' => [['size' => 24000, 'rate' => 10], ['size' => 8333, 'rate' => 25], ['size' => 467667, 'rate' => 30], ['size' => 300000, 'rate' => 32.5], ['size' => null, 'rate' => 35]],
                'personal_relief' => 2400, 'insurance_relief_rate' => 15, 'insurance_relief_cap' => 5000, 'pension_cap' => 30000, 'mortgage_cap' => 30000, 'nssf_rate' => 6, 'nssf_lower' => 9000, 'nssf_upper' => 108000,
                'shif_rate' => 2.75, 'shif_minimum' => 300, 'housing_rate' => 1.5, 'nita_levy' => 50]);
        }
        foreach (Retention::RULES as $key => [, , $months, $purpose]) {
            RetentionRule::firstOrCreate(compact('key'), compact('months', 'purpose'));
        }
        if (PrivacyNotice::doesntExist()) {
            foreach (['clients', 'consultants'] as $audience) {
                PrivacyNotice::create(['audience' => $audience, 'body' => trim(file_get_contents(__DIR__."/notices/$audience.txt"))]);
            }
        }
        if (AssessmentQuestion::doesntExist()) {
            foreach (self::QUESTIONS as $i => [$category, $area, $weight, $prompt, $recommendation]) {
                AssessmentQuestion::create(compact('category', 'area', 'weight', 'prompt', 'recommendation') + ['position' => $i + 1]);
            }
        }
    }

    private const QUESTIONS = [
        ['people', 'Staff structure', 2, 'Every team member has a written role and knows who they report to.', 'Draw up an organisation chart and issue a one-page role description for each position.'],
        ['people', 'Staffing levels', 2, 'Staffing matches demand at both peak and quiet times.', 'Map bookings by hour for four weeks and rebuild the rota around the pattern.'],
        ['people', 'Employee performance', 3, 'Staff have clear targets that are reviewed at least once a month.', 'Set two or three measurable targets per role and hold monthly one-to-one reviews.'],
        ['people', 'Skills gaps', 2, 'The business knows which technical skills each team member still needs.', 'Run a practical skills check for each service and record the results in a skills matrix.'],
        ['people', 'Training needs', 2, 'There is a training plan and it is being followed.', 'Agree a quarterly training calendar covering technical and customer-service skills.'],
        ['systems', 'Standard operating procedures', 3, 'Core services and daily routines follow written procedures.', 'Document the ten most frequent services and the opening and closing routines.'],
        ['systems', 'Business processes', 2, 'Booking, payment and rebooking work the same way every time.', 'Standardise the client journey from booking to rebooking and train front-desk staff on it.'],
        ['systems', 'Inventory management', 2, 'Stock is counted regularly and usage is reconciled against services.', 'Introduce weekly stock counts and record product usage per service.'],
        ['systems', 'Financial controls', 3, 'Daily takings are reconciled and business money is kept separate from personal money.', 'Reconcile cash, card and M-Pesa takings daily and pay the owner a fixed amount.'],
        ['systems', 'Documentation', 1, 'Licences, contracts and staff records are complete and easy to find.', 'Create a central file of licences, contracts and staff records with renewal dates.'],
        ['growth', 'Marketing strategy', 2, 'There is a marketing plan with a monthly budget.', 'Write a 90-day marketing plan with a budget and one goal per month.'],
        ['growth', 'Customer acquisition', 2, 'The business knows where new clients come from.', 'Ask every new client how they heard about the business and review the results monthly.'],
        ['growth', 'Digital presence', 2, 'Clients can find the business and book online.', 'Complete the Google Business Profile and add online booking.'],
        ['growth', 'Revenue opportunities', 2, 'Retail, packages or memberships add to service income.', 'Launch one retail range and one prepaid package, and track their sales.'],
        ['client_experience', 'Customer service', 3, 'Clients receive the same standard of welcome and care on every visit.', 'Define service standards for welcome, consultation and farewell, then coach to them.'],
        ['client_experience', 'Customer retention', 3, 'Return visits are measured and lapsed clients are followed up.', 'Track the rebooking rate and contact clients who have not returned in eight weeks.'],
        ['client_experience', 'Service standards', 2, 'Service quality is checked and results are shared with the team.', 'Carry out spot checks each week and discuss findings in team meetings.'],
        ['client_experience', 'Complaint management', 2, 'Complaints are recorded, resolved and learned from.', 'Keep a complaints log with an owner and a resolution deadline for each entry.'],
    ];
}
