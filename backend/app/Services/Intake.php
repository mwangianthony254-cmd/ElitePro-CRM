<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Consent;
use App\Models\Consultant;
use App\Models\Document;
use App\Models\Lead;
use App\Models\PrivacyNotice;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Saves what the public sends through the website forms. A stranger's form may add
 * records but never changes, or reveals, one that is already there.
 */
class Intake
{
    public function __construct(private Onboarding $onboarding, private DocumentStore $files, private Inbox $inbox, private Referrals $referrals) {}

    /** The notice people must see first. Outside production the draft stands in, so the forms can be tried. */
    public static function notice(string $audience): ?PrivacyNotice
    {
        return PrivacyNotice::current($audience)
            ?? (app()->isProduction() ? null : PrivacyNotice::where('audience', $audience)->latest('id')->first());
    }

    public function business(array $d, PrivacyNotice $notice): void
    {
        DB::transaction(function () use ($d, $notice) {
            $owner = $this->salesperson();
            $contact = $this->knownContact($d['phone'], $d['email'] ?? null);
            $business = $contact?->client;
            $isNew = ! $business;
            if ($isNew) {
                $business = Client::create(collect($d)->only('category', 'county', 'subcounty', 'town', 'latitude', 'longitude', 'employees', 'branches', 'challenges')->all()
                    + ['name' => $d['business_name'], 'status' => 'prospect', 'referral_source' => $d['source'], 'account_manager_id' => $owner?->id,
                        'social_links' => array_filter(['instagram' => $d['instagram'] ?? null])]);
                $contact = $business->contacts()->create(['name' => $d['contact_name'], 'phone' => $d['phone'], 'email' => $d['email'] ?? null, 'is_primary' => true]);
                $business->services()->sync($d['service_ids'] ?? []);
                $this->consent($contact, $notice, $d);
            }
            $about = $business;
            if ($d['wants_contact']) {
                $about = Lead::create(['business_name' => $d['business_name'], 'business_category' => $d['category'], 'contact_name' => $d['contact_name'],
                    'phone' => $d['phone'], 'email' => $d['email'] ?? null, 'county' => $d['county'], 'source' => $d['source'], 'enquiry' => $d['challenges'] ?? null,
                    'service_category_id' => $d['service_ids'][0] ?? null, 'assigned_to' => $owner?->id, 'next_follow_up' => today(), 'business_id' => $business->id]);
                $this->consent($about, $notice, $d);
                if (($d['ref'] ?? null) && $note = $this->referrals->fromCode($about, $d['ref'])) {
                    $about->interactions()->create(['type' => 'note', 'body' => $note]);
                }
            }
            $what = $d['wants_contact'] ? 'New enquiry from' : ($isNew ? 'New business registered:' : 'Registered again:');
            $this->inbox->tell($owner ? collect([$owner]) : $this->inbox->holders('leads.manage'), ActivityLog::record('registered', $about, "$what {$d['business_name']}, {$d['county']}"));
        });
    }

    /** @param array<int, array{0: string, 1: string, 2: \Illuminate\Http\UploadedFile}> $uploads */
    public function consultant(array $d, array $uploads, PrivacyNotice $notice): void
    {
        $this->files->transaction(function () use ($d, $uploads, $notice) {
            $known = Consultant::withTrashed()->whereRaw('lower(email) = ?', [mb_strtolower($d['email'])])->first();
            if ($known) {
                // The person is told the same thing either way, so nobody can test who has applied.
                $this->inbox->tell($this->inbox->holders('consultants.manage'), ActivityLog::record('registered', $known, "{$known->name} sent the application form again. Nothing was changed."));

                return;
            }
            $c = Consultant::create(collect($d)->only('name', 'email', 'phone', 'county', 'counties_served', 'title', 'years_experience', 'qualifications',
                'certifications', 'experience', 'portfolio_url', 'expected_fee', 'fee_unit', 'source')->all());
            $c->specialisations()->sync($d['specialisation_ids']);
            foreach ($uploads as [$title, $category, $file]) {
                $doc = Document::create(['title' => $title, 'category' => $category, 'consultant_id' => $c->id, 'owner_type' => 'consultant', 'owner_id' => $c->id]);
                $this->files->addVersion($doc, $file);
            }
            $this->onboarding->start($c);
            $this->onboarding->complete($c, 'application');
            $this->consent($c, $notice, $d);
            $this->inbox->tell($this->inbox->holders('consultants.manage'), ActivityLog::record('registered', $c, "New consultant application from {$c->name}, {$c->county}"));
        });
    }

    /** Whoever in business development has the fewest open enquiries. */
    private function salesperson(): ?User
    {
        return User::where('active', true)->whereHas('role', fn ($r) => $r->where('key', 'business_development'))
            ->orderByRaw("(select count(*) from leads where leads.assigned_to = users.id and leads.deleted_at is null and stage not in ('won', 'lost'))")->orderBy('id')->first();
    }

    private function knownContact(string $phone, ?string $email): ?ClientContact
    {
        $digits = substr(preg_replace('/\D/', '', $phone), -9);

        return ClientContact::with('client')->whereNull('erased_at')->whereHas('client')->where(function ($q) use ($digits, $email) {
            $q->whereRaw("right(regexp_replace(phone, '\\D', '', 'g'), 9) = ?", [$digits]);
            if ($email) {
                $q->orWhereRaw('lower(email) = ?', [mb_strtolower($email)]);
            }
        })->orderBy('id')->first();
    }

    private function consent(Model $person, PrivacyNotice $notice, array $d): void
    {
        foreach (['privacy_notice' => true, 'marketing_email' => ! empty($d['email']) && ($d['marketing_email'] ?? false), 'marketing_phone' => $d['marketing_phone'] ?? false,
            'future_roles' => $d['future_roles'] ?? false] as $purpose => $given) {
            if ($given) {
                Consent::create(['subject_type' => $person->getMorphClass(), 'subject_id' => $person->getKey(), 'purpose' => $purpose, 'privacy_notice_id' => $notice->id,
                    'given_on' => today(), 'channel' => 'website', 'evidence' => 'Ticked on the website form']);
            }
        }
    }
}