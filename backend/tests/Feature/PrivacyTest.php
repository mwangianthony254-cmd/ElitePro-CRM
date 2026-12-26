<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\ClientContact;
use App\Models\Consent;
use App\Models\Consultant;
use App\Models\DataRequest;
use App\Models\Document;
use App\Models\Lead;
use App\Models\PrivacyNotice;
use App\Models\RetentionRule;
use App\Services\Onboarding;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PrivacyTest extends TestCase
{
    private function lead(array $extra = []): Lead
    {
        return Lead::create($extra + ['business_name' => 'Zuri Salon', 'contact_name' => 'Nancy Wangari', 'phone' => '+254722000101', 'email' => 'nancy@example.test', 'source' => 'website', 'enquiry' => 'Call Nancy']);
    }

    private function request(string $type = 'deletion', bool $verified = true): int
    {
        $id = $this->postJson('/api/privacy/requests', ['type' => $type, 'received_on' => today()->toDateString(), 'requester_name' => 'Nancy Wangari', 'contact' => 'nancy@example.test'])->assertCreated()->json('id');
        if ($verified) {
            $this->postJson("/api/privacy/requests/$id/verify", ['verification' => 'Called the number on file'])->assertOk();
        }

        return $id;
    }

    private function link(int $id, string $type, int $subject)
    {
        return $this->postJson("/api/privacy/requests/$id/people", ['type' => $type, 'id' => $subject])->assertOk();
    }

    public function test_only_the_right_roles_reach_data_protection(): void
    {
        $rule = RetentionRule::first()->id;
        foreach (['consultant' => 403, 'finance' => 403, 'operations' => 403, 'business_development' => 403, 'management' => 200, 'super_admin' => 200] as $role => $status) {
            $this->as($role);
            foreach (['overview', 'requests', 'consents', 'missing-notice', 'notices', 'retention', "retention/$rule/due", 'people?search=nancy'] as $path) {
                $this->assertSame($status, $this->getJson("/api/privacy/$path")->status(), "$role on $path");
            }
        }
        $this->as('operations');
        $this->postJson('/api/privacy/requests/1/erase', ['confirm' => 'x', 'keep_agreements' => true])->assertForbidden();
        $this->postJson("/api/privacy/retention/$rule/erase", ['ids' => [1]])->assertForbidden();
    }

    public function test_consent_follows_record_access_and_can_be_withdrawn(): void
    {
        $lead = $this->lead();
        $body = ['purpose' => 'marketing_email', 'given_on' => today()->toDateString(), 'channel' => 'phone', 'evidence' => 'Agreed on a call'];
        $this->as('finance');
        $this->postJson("/api/consents/lead/{$lead->id}", $body)->assertForbidden();
        $this->getJson("/api/consents/lead/{$lead->id}")->assertForbidden();

        $this->as('business_development');
        $id = $this->postJson("/api/consents/lead/{$lead->id}", $body)->assertCreated()->json('0.id');
        $this->postJson("/api/consents/lead/{$lead->id}", $body)->assertUnprocessable();
        $this->postJson("/api/consents/lead/{$lead->id}", ['given_on' => today()->addDay()->toDateString()] + $body)->assertUnprocessable();
        $consultant = $this->activeConsultant();
        $this->postJson("/api/consents/consultant/{$consultant->id}", $body)->assertForbidden();
        $this->postJson("/api/consents/$id/withdraw", ['withdrawal_note' => 'Asked by email'])->assertOk();
        $this->assertNotNull(Consent::find($id)->withdrawn_at);
        $this->postJson("/api/consents/$id/withdraw")->assertUnprocessable();
        $this->postJson("/api/consents/lead/{$lead->id}", $body)->assertCreated()->assertJsonCount(2);
        $this->assertStringNotContainsString('Asked by email', json_encode(ActivityLog::where('subject_type', 'consent')->get()));
    }

    public function test_notices_are_versioned_and_fixed_once_published(): void
    {
        $lead = $this->lead();
        $this->as('management');
        $draft = PrivacyNotice::firstWhere('audience', 'clients');
        $given = ['purpose' => 'privacy_notice', 'given_on' => today()->toDateString(), 'channel' => 'email'];
        $this->postJson("/api/consents/lead/{$lead->id}", $given)->assertJsonValidationErrors('purpose');
        $this->postJson("/api/privacy/notices/{$draft->id}/publish")->assertUnprocessable(); // placeholders remain
        $this->putJson("/api/privacy/notices/{$draft->id}", ['audience' => 'clients', 'body' => 'Our notice'])->assertOk();
        $this->postJson("/api/privacy/notices/{$draft->id}/publish")->assertOk();
        $this->assertSame(1, $draft->fresh()->version);
        $this->putJson("/api/privacy/notices/{$draft->id}", ['audience' => 'clients', 'body' => 'Changed'])->assertUnprocessable();

        $this->getJson('/api/privacy/missing-notice?type=lead')->assertJsonPath('total', 1);
        $this->postJson("/api/consents/lead/{$lead->id}", $given)->assertCreated()->assertJsonPath('0.notice.version', 1);
        $this->getJson('/api/privacy/missing-notice?type=lead')->assertJsonPath('total', 0);
    }

    public function test_deadlines_follow_the_request_type(): void
    {
        $this->as('management');
        foreach (['access' => 7, 'correction' => 14, 'deletion' => 14, 'objection' => 14, 'restriction' => 14, 'portability' => 30] as $type => $days) {
            $this->assertSame(today()->addDays($days)->toDateString(), DataRequest::find($this->request($type, false))->due_on->toDateString(), $type);
        }
        DataRequest::first()->update(['due_on' => today()->subDay()]);
        $this->getJson('/api/privacy/overview')->assertJson(['open' => 6, 'overdue' => 1]);
    }

    public function test_export_needs_verified_identity_and_covers_everything_held(): void
    {
        $c = $this->activeConsultant();
        app(Onboarding::class)->start($c);
        $c->interviews()->create(['scheduled_at' => now(), 'channel' => 'video', 'evaluation' => 'Strong answers']);
        $project = $this->project();
        $this->assign($project, $c);
        $project->comments()->create(['user_id' => $c->user_id, 'body' => 'My own comment']);
        $other = $this->activeConsultant();

        $this->as('management');
        $id = $this->request('access', false);
        $this->link($id, 'consultant', $c->id);
        $this->getJson("/api/privacy/requests/$id/export?format=json")->assertUnprocessable();
        $this->postJson("/api/privacy/requests/$id/verify", ['verification' => 'Saw their ID'])->assertOk();
        $json = $this->get("/api/privacy/requests/$id/export?format=json")->assertOk()->streamedContent();
        foreach (['12345678', 'Strong answers', 'My own comment', $project->name, $c->email] as $expected) {
            $this->assertStringContainsString($expected, $json);
        }
        $this->assertStringNotContainsString($other->email, $json);
        $this->assertStringStartsWith('%PDF', $this->get("/api/privacy/requests/$id/export?format=pdf")->assertOk()->getContent());
        $this->assertSame(2, ActivityLog::where(['action' => 'exported', 'subject_type' => 'data_request'])->count());
        $this->postJson("/api/privacy/requests/$id/erase", ['confirm' => "DR-000$id", 'keep_agreements' => true])->assertUnprocessable();
    }

    public function test_erasing_a_lead_and_contact_also_cleans_the_audit_log(): void
    {
        $this->as('business_development');
        $lead = $this->lead();
        $this->postJson("/api/leads/{$lead->id}/interactions", ['type' => 'call', 'body' => 'Nancy Wangari wants a quote'])->assertOk();
        $client = $this->postJson("/api/leads/{$lead->id}/convert", ['category' => 'salon'])->assertCreated()->json('id');
        $contact = ClientContact::firstWhere('client_id', $client);
        $contact->update(['phone' => '+254722000102', 'position' => 'Owner']);
        $contact->update(['phone' => '+254722000101']);
        $lead->fresh()->update(['email' => 'nancy.new@example.test']);
        $entries = ActivityLog::count();

        $this->as('management');
        $found = $this->getJson('/api/privacy/people?search='.urlencode('0722 000 101'))->assertOk()->json();
        $this->assertEqualsCanonicalizing(['lead', 'client_contact'], array_column($found, 'type'));
        $id = $this->request('deletion', false);
        $this->link($id, 'lead', $lead->id);
        $this->link($id, 'client_contact', $contact->id);
        $code = DataRequest::find($id)->code;
        $this->postJson("/api/privacy/requests/$id/erase", ['confirm' => $code, 'keep_agreements' => true])->assertUnprocessable();
        $this->postJson("/api/privacy/requests/$id/verify", ['verification' => 'Called back'])->assertOk();
        $this->postJson("/api/privacy/requests/$id/erase", ['confirm' => 'wrong', 'keep_agreements' => true])->assertJsonValidationErrors('confirm');
        $this->postJson("/api/privacy/requests/$id/close", ['status' => 'completed', 'outcome' => 'Done'])->assertUnprocessable();
        $this->postJson("/api/privacy/requests/$id/erase", ['confirm' => $code, 'keep_agreements' => true])->assertOk();

        $this->assertSame('Zuri Salon', $lead->fresh()->business_name);
        foreach (['leads', 'client_contacts', 'interactions', 'consultations', 'activity_logs', 'consents'] as $table) {
            $dump = json_encode(DB::table($table)->get(), JSON_UNESCAPED_SLASHES);
            foreach (['Nancy Wangari', '254722000101', 'nancy@example.test', 'nancy.new@example.test'] as $personal) {
                $this->assertStringNotContainsString($personal, $dump, "$table still holds $personal");
            }
        }
        $this->assertGreaterThan($entries, ActivityLog::count()); // entries are cleaned, never removed
        $this->assertTrue(ActivityLog::where('action', 'erased')->where('subject_type', 'lead')->exists());

        $this->postJson("/api/privacy/requests/$id/close", ['status' => 'completed', 'outcome' => 'Erased'])->assertOk()->assertJsonPath('status', 'completed');
        $this->putJson("/api/privacy/requests/$id", ['requester_name' => 'x', 'contact' => 'y'])->assertUnprocessable();
        $this->as('business_development');
        $this->putJson("/api/leads/{$lead->id}", ['business_name' => 'Back', 'contact_name' => 'Nancy', 'phone' => '1', 'source' => 'website'])->assertUnprocessable();
    }

    public function test_details_shared_with_another_person_stay_in_the_log(): void
    {
        $this->as('management');
        $gone = $this->lead();
        $stays = $this->lead(['business_name' => 'Other salon', 'email' => 'other@example.test', 'phone' => '+254722999999']);
        $stays->update(['contact_name' => 'Someone Else']);
        $stays->update(['contact_name' => 'Nancy Wangari']);
        $id = $this->request();
        $this->link($id, 'lead', $gone->id);
        $this->postJson("/api/privacy/requests/$id/erase", ['confirm' => DataRequest::find($id)->code, 'keep_agreements' => true])->assertOk();
        $this->assertSame('Nancy Wangari', $stays->fresh()->contact_name);
        $this->assertStringContainsString('Nancy Wangari', json_encode(ActivityLog::where('subject_id', $stays->id)->where('subject_type', 'lead')->get()));
    }

    public function test_erasing_a_consultant_removes_files_account_and_access(): void
    {
        Storage::fake('local');
        $c = $this->activeConsultant();
        $project = $this->project();
        $this->assign($project, $c);
        $this->as('operations');
        foreach (['cv', 'consultant_agreement'] as $category) {
            $this->postJson('/api/documents', ['title' => "File $category", 'category' => $category, 'consultant_id' => $c->id, 'file' => UploadedFile::fake()->createWithContent('a.txt', $category)])->assertCreated();
        }
        [$cv, $agreement] = Document::orderBy('id')->get()->map(fn ($d) => $d->latestVersion()->first()->path)->all();
        $oldEmail = $c->email;

        $this->as('management');
        $id = $this->request();
        $this->link($id, 'consultant', $c->id);
        $this->link($id, 'user', $c->user_id);
        $erase = fn () => $this->postJson("/api/privacy/requests/$id/erase", ['confirm' => DataRequest::find($id)->code, 'keep_agreements' => true]);
        $erase()->assertUnprocessable(); // still on an open project
        $this->assertNull($c->fresh()->erased_at);
        $project->update(['status' => 'completed']);
        $erase()->assertOk();

        $c = Consultant::find($c->id);
        $this->assertSame(['Erased person', null, 'erased'], [$c->name, $c->national_id, $c->status]);
        Storage::disk('local')->assertMissing($cv);
        Storage::disk('local')->assertExists($agreement);
        $this->assertSame(1, Document::count());
        $this->assertFalse($c->user()->first()->active);
        $this->assertStringNotContainsString($oldEmail, json_encode([DB::table('users')->get(), DB::table('activity_logs')->get()]));
        $this->getJson('/api/consultants')->assertJsonPath('total', 0);
        $this->getJson("/api/projects/{$project->id}")->assertOk();
        $this->postJson('/api/login', ['email' => $oldEmail, 'password' => 'Correct-horse-1'])->assertUnprocessable();
    }

    public function test_retention_erases_only_approved_and_due_records(): void
    {
        Storage::fake('local');
        $this->as('management');
        $old = $this->lead(['stage' => 'lost']);
        $new = $this->lead(['stage' => 'lost', 'closed_at' => now(), 'contact_name' => 'Recent Person']);
        $held = $this->lead(['stage' => 'lost', 'contact_name' => 'Waiting Person']);
        DB::table('leads')->whereIn('id', [$old->id, $held->id])->update(['closed_at' => now()->subMonths(25)]);
        $this->link($this->request('access', false), 'lead', $held->id);

        $rule = RetentionRule::firstWhere('key', 'lost_leads');
        $this->assertFalse($rule->active);
        $this->getJson("/api/privacy/retention/{$rule->id}/due")->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $old->id);
        $this->postJson("/api/privacy/retention/{$rule->id}/erase", ['ids' => [$old->id]])->assertUnprocessable();
        $this->putJson("/api/privacy/retention/{$rule->id}", ['months' => 24, 'purpose' => 'Follow-up', 'active' => true])->assertOk();
        $this->postJson("/api/privacy/retention/{$rule->id}/erase", ['ids' => [$old->id, $new->id, $held->id]])->assertOk()->assertJson(['erased' => 1]);
        $this->assertSame(['Erased person', 'Recent Person', 'Waiting Person'], Lead::orderBy('id')->pluck('contact_name')->all());
    }

    public function test_applicants_who_agreed_to_future_roles_are_kept_and_deleted_files_are_purged(): void
    {
        Storage::fake('local');
        $this->as('management');
        $make = fn (string $n) => Consultant::create(['name' => "Applicant $n", 'email' => "$n@example.test", 'status' => 'rejected']);
        [$a, $b] = [$make('first'), $make('second')];
        Consent::create(['subject_type' => 'consultant', 'subject_id' => $b->id, 'purpose' => 'future_roles', 'given_on' => today(), 'channel' => 'email']);
        $client = $this->client();
        $doc = $this->postJson('/api/documents', ['title' => 'Old', 'category' => 'other', 'client_id' => $client->id, 'file' => UploadedFile::fake()->createWithContent('a.txt', 'x')])->assertCreated()->json('id');
        $path = Document::find($doc)->latestVersion->path;
        $this->deleteJson("/api/documents/$doc")->assertNoContent();
        DB::table('consultants')->update(['updated_at' => now()->subYears(2)]);
        DB::table('documents')->update(['deleted_at' => now()->subYear()]);

        RetentionRule::query()->update(['active' => true]);
        $rules = RetentionRule::pluck('id', 'key');
        $this->getJson("/api/privacy/retention/{$rules['rejected_applicants']}/due")->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $a->id);
        $this->postJson("/api/privacy/retention/{$rules['deleted_files']}/erase", ['ids' => [$doc]])->assertJson(['erased' => 1]);
        Storage::disk('local')->assertMissing($path);
        $this->assertSame(0, Document::withTrashed()->count());
        foreach ($rules as $id) {
            $this->getJson("/api/privacy/retention/$id/due")->assertOk();
        }
    }
}
