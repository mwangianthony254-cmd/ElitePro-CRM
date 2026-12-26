<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\PrivacyNotice;
use App\Models\ServiceCategory;
use App\Models\Specialisation;
use App\Services\Intake;
use App\Support\Kenya;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The only pages people can use without signing in. They can send information in, never read any back. */
class PublicController extends Controller
{
    private const FILE = ['file', 'mimes:pdf,doc,docx,jpg,jpeg,png', 'max:5120'];

    public function options()
    {
        $notice = fn ($audience) => ($n = Intake::notice($audience)) ? ['body' => $n->body, 'draft' => $n->version === null] : null;

        return [
            'services' => ServiceCategory::where('active', true)->orderBy('id')->get(['id', 'name', 'description']),
            'specialisations' => Specialisation::where('active', true)->orderBy('name')->get(['id', 'name']),
            'notices' => ['clients' => $notice('clients'), 'consultants' => $notice('consultants')],
        ];
    }

    public function business(Request $request, Intake $intake)
    {
        $notice = $this->open('clients');
        $data = $request->validate([
            'business_name' => 'required|string|max:255', 'category' => ['required', Rule::in(ClientController::CATEGORIES)],
            'county' => ['required', Rule::in(Kenya::COUNTIES)], 'subcounty' => 'nullable|string|max:100', 'town' => 'required|string|max:100',
            'latitude' => 'nullable|required_with:longitude|numeric|between:-5,5.6', 'longitude' => 'nullable|required_with:latitude|numeric|between:33.8,42',
            'contact_name' => 'required|string|max:255', 'email' => 'nullable|email|max:255', 'instagram' => 'nullable|string|max:255',
            'employees' => 'nullable|integer|between:0,100000', 'branches' => 'nullable|integer|between:0,10000',
            'service_ids' => 'nullable|array|max:20', 'service_ids.*' => Rule::exists('service_categories', 'id')->where('active', true),
            'challenges' => 'nullable|string|max:3000', 'wants_contact' => 'required|boolean', 'ref' => 'nullable|string|max:20',
        ] + $this->common());
        if (! $request->filled('company_fax')) {
            $intake->business($data, $notice);
        }

        return response()->json(['message' => 'Received'], 201);
    }

    public function consultant(Request $request, Intake $intake)
    {
        $notice = $this->open('consultants');
        $data = $request->validate([
            'name' => 'required|string|max:255', 'email' => 'required|email|max:255', 'title' => 'required|string|max:255',
            'county' => ['required', Rule::in(Kenya::COUNTIES)], 'counties_served' => 'required|array|min:1', 'counties_served.*' => ['distinct', Rule::in(Kenya::COUNTIES)],
            'specialisation_ids' => 'required|array|min:1', 'specialisation_ids.*' => Rule::exists('specialisations', 'id')->where('active', true),
            'years_experience' => 'required|integer|between:0,60', 'qualifications' => 'nullable|string|max:5000', 'certifications' => 'nullable|string|max:5000',
            'experience' => 'required|string|max:10000', 'portfolio_url' => 'nullable|url:http,https|max:255',
            'expected_fee' => 'nullable|numeric|min:0|max:9999999', 'fee_unit' => ['nullable', 'required_with:expected_fee', Rule::in(ConsultantController::FEE_UNITS)],
            'cv' => ['required', ...self::FILE], 'certificates' => 'nullable|array|max:3', 'certificates.*' => self::FILE, 'future_roles' => 'boolean',
        ] + $this->common());
        if (! $request->filled('company_fax')) {
            $files = [['Curriculum vitae', 'cv', $data['cv']]];
            foreach ($data['certificates'] ?? [] as $i => $file) {
                $files[] = ['Certificate '.($i + 1), 'certificate', $file];
            }
            $intake->consultant($data, $files, $notice);
        }

        return response()->json(['message' => 'Received'], 201);
    }

    private function open(string $audience): PrivacyNotice
    {
        return Intake::notice($audience) ?? abort(503, 'This form is not open yet. Please contact us directly.');
    }

    /** "company_fax" is hidden from people. Only automated form-fillers complete it, and those are quietly ignored. */
    private function common(): array
    {
        return ['phone' => ['required', 'string', 'max:30', 'regex:/^\+?[\d\s()-]{9,}$/'], 'source' => ['required', Rule::in(Lead::SOURCES)],
            'notice_read' => 'accepted', 'marketing_email' => 'boolean', 'marketing_phone' => 'boolean', 'company_fax' => 'nullable'];
    }
}