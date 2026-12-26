<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Complaint;
use App\Models\Consent;
use App\Models\Consultant;
use App\Models\Document;
use App\Models\RetentionRule;
use App\Models\SupportPackage;
use App\Models\User;
use App\Models\Visit;
use App\Models\VisitInvite;
use App\Services\PersonalData;
use App\Services\VisitWatch;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VisitTest extends TestCase
{
    private const AT_SITE = ['latitude' => -1.2921, 'longitude' => 36.8219, 'accuracy' => 20];

    private User $ops;

    private Client $salon;

    private Consultant $consultant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfWeek()->addDays(1)->setTime(8, 0)); // a Tuesday morning
        $this->ops = $this->user('operations');
        $this->salon = $this->client('Gigiri Salon');
        $this->salon->update(['latitude' => -1.2921, 'longitude' => 36.8219]);
        $this->salon->contacts()->create(['name' => 'Owner Naomi', 'email' => 'owner@example.test', 'phone' => '0700000001', 'is_primary' => true]);
        $this->consultant = $this->activeConsultant();
    }

    private function plan(array $extra = []): array
    {
        return $extra + ['client_id' => $this->salon->id, 'consultant_id' => $this->consultant->id, 'title' => 'Customer care training', 'starts_at' => now()->addHours(2)->format('Y-m-d H:i'),
            'duration' => 120, 'mode' => 'on_site', 'details' => 'Upselling', 'consultant_fee' => 10000];
    }

    /** Plans and publishes a visit as operations. */
    private function published(array $extra = []): Visit
    {
        $this->actingAs($this->ops);
        $id = $this->postJson('/api/visits', $this->plan($extra))->assertCreated()->json('id');
        $this->postJson('/api/visits/publish', ['id' => $id])->assertOk()->assertJson(['published' => 1]);

        return Visit::findOrFail($id);
    }

    private function link(Visit $v): string
    {
        return '/api/public/visits/'.VisitInvite::where('visit_id', $v->id)->firstOrFail()->token;
    }

    /** The client acts on their own page, signed in to nothing. Whoever was signed in before carries on afterwards. */
    private function byClient(Visit $v, string $action, array $data)
    {
        $staff = auth()->user();
        auth()->forgetGuards();
        $response = $this->postJson($this->link($v)."/$action", $data);
        $this->actingAs($staff, 'web');

        return $response;
    }

    /** Takes a visit as far as a submitted report. */
    private function reported(array $extra = []): Visit
    {
        $v = $this->published($extra);
        $this->byClient($v, 'answer', ['answer' => 'confirmed'])->assertOk();
        $this->travelTo($v->starts_at);
        $this->actingAs($this->consultant->user);
        $this->postJson("/api/visits/{$v->id}/check-in", self::AT_SITE + ['agree' => true])->assertOk();
        $this->travelTo($v->ends_at);
        $this->postJson("/api/visits/{$v->id}/check-out", self::AT_SITE)->assertOk();
        $this->postJson("/api/visits/{$v->id}/report", ['activities' => 'Trained the team', 'challenges' => 'Internal remark', 'attendees' => 6])->assertOk()->assertJsonPath('status', 'submitted');

        return $v->fresh();
    }

    public function test_a_visit_moves_through_every_step_in_order(): void
    {
        Storage::fake('local');
        $this->actingAs($this->ops);
        $id = $this->postJson('/api/visits', $this->plan())->assertCreated()->assertJsonPath('status', 'draft')->json('id');
        $this->actingAs($this->consultant->user)->getJson("/api/visits/$id")->assertNotFound(); // drafts are private to the office
        $this->actingAs($this->ops)->postJson('/api/visits/publish', ['start' => now()->toDateString()])->assertOk()->assertJson(['published' => 1]);
        $v = Visit::find($id);
        $link = $this->link($v);
        $this->assertSame('sent', VisitInvite::first()->email_status);
        $this->assertStringContainsString('New visit: Customer care training', $this->actingAs($this->consultant->user)->getJson('/api/alerts')->json('data.0.text'));

        // Staff can look at the client's page, but cannot answer or complain in the client's name.
        $this->getJson($link)->assertOk();
        $this->postJson("$link/answer", ['answer' => 'confirmed'])->assertJsonValidationErrors('form');
        $this->postJson("$link/concern", ['details' => 'Not from the client'])->assertJsonValidationErrors('form');
        $this->assertSame(['awaiting_client', null], [$v->refresh()->status, VisitInvite::first()->opened_at]);
        $this->app['auth']->forgetGuards();
        $page = $this->getJson($link)->assertOk()->assertJsonPath('stage', 'awaiting_client')->assertJsonPath('report', null);
        $this->assertStringNotContainsString('fee', $page->content());
        $this->postJson("$link/decide", ['decision' => 'approved'])->assertUnprocessable(); // nothing to approve yet
        $this->postJson("$link/answer", ['answer' => 'confirmed'])->assertOk()->assertJsonPath('stage', 'confirmed');
        $this->assertStringContainsString('Owner Naomi (Gigiri Salon) confirmed', $this->actingAs($this->ops)->getJson('/api/alerts')->json('data.0.text'));

        $this->travelTo($v->starts_at->copy()->addMinutes(20));
        $this->actingAs($this->consultant->user);
        $this->postJson("/api/visits/$id/report", ['activities' => 'Too soon'])->assertUnprocessable();
        $this->postJson("/api/visits/$id/check-in", self::AT_SITE)->assertJsonValidationErrors('agree');
        $this->postJson("/api/visits/$id/check-in", ['latitude' => -1.31, 'agree' => true] + self::AT_SITE)->assertJsonValidationErrors('location');
        $this->assertSame(0, Consent::where('purpose', 'fieldwork_location')->count()); // a refused check-in saves nothing
        $this->postJson("/api/visits/$id/check-in", self::AT_SITE + ['agree' => true])->assertOk()->assertJsonPath('status', 'in_progress')->assertJsonPath('flags', ['late'])->assertJsonMissingPath('check_in_latitude');
        $this->travelTo($v->ends_at);
        $this->postJson("/api/visits/$id/check-out", self::AT_SITE)->assertOk()->assertJsonPath('minutes', 100);
        $this->post("/api/visits/$id/report", ['activities' => 'Trained six people', 'challenges' => 'Internal remark', 'files' => [UploadedFile::fake()->create('sheet.pdf', 10, 'application/pdf')]], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('documents.0.title', 'sheet');
        $doc = Document::sole();
        $this->getJson("/api/documents/{$doc->id}")->assertOk();
        $this->postJson("/api/visits/$id/verify", ['decision' => 'accept'])->assertForbidden();

        $this->actingAs($this->ops)->postJson("/api/visits/$id/verify", ['decision' => 'accept'])->assertOk()->assertJsonPath('status', 'verified');
        $this->actingAs($this->ops, 'web')->postJson("$link/decide", ['decision' => 'approved'])->assertJsonValidationErrors('form');
        $this->assertSame('verified', $v->refresh()->status);
        $this->app['auth']->forgetGuards();
        $page = $this->getJson($link)->assertJsonPath('stage', 'approve')->assertJsonPath('report.activities', 'Trained six people');
        $this->assertStringNotContainsString('Internal remark', $page->content());
        $this->postJson("$link/decide", ['decision' => 'partial'])->assertJsonValidationErrors('comment');
        $this->postJson("$link/decide", ['decision' => 'partial', 'comment' => 'One topic missing', 'rating' => 2])->assertOk()->assertJsonPath('stage', 'decided');
        $this->assertContains('low_rating', DB::table('alerts')->join('activity_logs', 'activity_logs.id', '=', 'activity_log_id')->where('alerts.user_id', $this->ops->id)->pluck('action'));

        $this->actingAs($this->ops)->postJson("/api/visits/$id/validate")->assertJsonValidationErrors('approved_fee');
        $this->postJson("/api/visits/$id/validate", ['approved_fee' => 12000])->assertJsonValidationErrors('approved_fee');
        $this->postJson("/api/visits/$id/validate", ['approved_fee' => 7500])->assertOk()->assertJsonPath('status', 'validated');
        $this->postJson("/api/visits/$id/reconcile")->assertForbidden();
        $this->as('finance');
        $this->postJson("/api/visits/$id/reconcile")->assertOk()->assertJsonPath('status', 'reconciled');
        $this->as('business_development');
        $this->getJson("/api/visits/$id")->assertOk()->assertJsonMissingPath('approved_fee')->assertJsonMissingPath('links');
        $this->actingAs($this->consultant->user)->getJson('/api/visits/performance')->assertJson(['assigned' => 1, 'completed' => 1, 'client_approved' => 1, 'late' => 1, 'rating' => 2, 'fees_validated' => 7500, 'fees_waiting' => 0]);
    }

    public function test_consultants_and_links_reach_only_their_own_visit(): void
    {
        $v = $this->reported();
        $other = $this->activeConsultant();
        $this->actingAs($other->user);
        $this->getJson("/api/visits/{$v->id}")->assertNotFound();
        $this->getJson('/api/visits')->assertJsonPath('total', 0);
        $this->postJson("/api/visits/{$v->id}/check-out")->assertNotFound();
        $this->getJson('/api/visits/performance?consultant_id='.$this->consultant->id)->assertJsonPath('assigned', 0); // always their own
        foreach (['complaints', 'packages', 'quality/consultants', 'visits/options'] as $url) {
            $this->getJson("/api/$url")->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/public/visits/'.str_repeat('a', 43))->assertNotFound();
        $this->getJson("/api/visits/{$v->id}")->assertUnauthorized();
        $link = $this->link($v);
        $this->postJson("$link/answer", ['answer' => 'declined', 'note' => 'Too late'])->assertUnprocessable();
        $this->travel(61)->days();
        $this->getJson($link)->assertNotFound();
        $this->assertDatabaseMissing('activity_logs', ['subject_type' => 'visit_invite']);
    }

    public function test_plans_are_checked_and_changes_need_a_new_answer(): void
    {
        $v = $this->published();
        $this->postJson('/api/visits', $this->plan(['starts_at' => now()->addHours(3)->format('Y-m-d H:i')]))->assertJsonValidationErrors('starts_at'); // already booked
        $this->postJson('/api/visits', $this->plan(['starts_at' => now()->subHour()->format('Y-m-d H:i')]))->assertJsonValidationErrors('starts_at');
        $this->postJson('/api/visits', $this->plan(['starts_at' => now()->addHours(4)->format('Y-m-d H:i')]))->assertCreated(); // straight after is fine
        $this->byClient($v, 'answer', ['answer' => 'confirmed'])->assertOk();
        $this->putJson("/api/visits/{$v->id}", $this->plan(['resources' => 'Projector']))->assertOk()->assertJsonPath('status', 'confirmed');
        $this->putJson("/api/visits/{$v->id}", $this->plan(['starts_at' => now()->addDay()->format('Y-m-d H:i')]))->assertOk()->assertJsonPath('status', 'awaiting_client')->assertJsonPath('confirmed_at', null);
        $this->byClient($v, 'answer', ['answer' => 'reschedule_requested'])->assertJsonValidationErrors('note');
        $this->byClient($v, 'answer', ['answer' => 'reschedule_requested', 'note' => 'Friday please'])->assertOk();
        $this->assertSame([$v->id], array_column($this->getJson('/api/visits?attention=1')->json('data'), 'id'));

        $contact = $this->salon->contacts()->value('id');
        $this->postJson("/api/visits/{$v->id}/answer", ['answer' => 'confirmed', 'contact_id' => 999999])->assertJsonValidationErrors('contact_id');
        $this->postJson("/api/visits/{$v->id}/answer", ['answer' => 'confirmed', 'contact_id' => $contact])->assertOk()->assertJsonPath('answer_recorder.id', $this->ops->id);

        $next = now()->addWeek()->toDateString();
        $this->postJson('/api/visits/copy-week', ['start' => $next])->assertOk()->assertJson(['copied' => 2, 'skipped' => 0]);
        $this->postJson('/api/visits/copy-week', ['start' => $next])->assertUnprocessable(); // not twice
        $this->getJson("/api/visits/week?start=$next")->assertJsonPath('drafts', 2);
        $this->postJson("/api/visits/{$v->id}/cancel", ['reason' => 'Client closed'])->assertOk()->assertJsonPath('status', 'cancelled');
        $this->deleteJson("/api/visits/{$v->id}")->assertUnprocessable(); // only drafts can be deleted
    }

    public function test_check_in_exceptions_are_allowed_but_marked(): void
    {
        $v = $this->published();
        $this->actingAs($this->consultant->user);
        $url = "/api/visits/{$v->id}/check-in";
        $this->postJson("/api/visits/{$v->id}/check-in", self::AT_SITE + ['agree' => true])->assertUnprocessable(); // two hours early
        $this->travelTo($v->starts_at);
        $this->postJson($url)->assertJsonValidationErrors('location');
        $this->postJson($url, ['accuracy' => 900, 'agree' => true] + self::AT_SITE)->assertJsonValidationErrors('location');
        $this->postJson($url, ['latitude' => -1.35, 'agree' => true, 'reason' => 'Training is at a hotel'] + self::AT_SITE)->assertOk()->assertJsonPath('flags', ['outside', 'unconfirmed']);

        $second = $this->published(['starts_at' => now()->addDay()->format('Y-m-d H:i')]);
        $this->travelTo($second->starts_at);
        $this->actingAs($this->consultant->user)->postJson("/api/visits/{$second->id}/check-in", ['reason' => 'I do not share my location'])->assertOk()->assertJsonPath('flags', ['no_location', 'unconfirmed']);

        $remote = $this->published(['starts_at' => now()->addDay()->format('Y-m-d H:i'), 'mode' => 'remote']);
        $this->travelTo($remote->starts_at);
        $this->actingAs($this->consultant->user)->postJson("/api/visits/{$remote->id}/check-in")->assertOk();

        $forgotten = $this->published(['starts_at' => now()->addDay()->format('Y-m-d H:i')]);
        $this->travelTo($forgotten->ends_at->copy()->addHour());
        $times = ['checked_in_at' => $forgotten->starts_at->format('Y-m-d H:i'), 'checked_out_at' => $forgotten->ends_at->format('Y-m-d H:i')];
        $this->actingAs($this->ops)->postJson("/api/visits/{$forgotten->id}/attendance", $times)->assertJsonValidationErrors('attendance_note');
        $this->postJson("/api/visits/{$forgotten->id}/attendance", $times + ['attendance_note' => 'Flat battery'])->assertOk()->assertJsonPath('status', 'report_due')->assertJsonPath('flags', ['unconfirmed', 'manual']);
    }

    public function test_the_watch_warns_once_while_people_can_still_act(): void
    {
        $watch = fn () => app(VisitWatch::class)->run();
        $v = $this->published();
        $this->postJson('/api/packages', ['client_id' => $this->salon->id, 'name' => 'Monthly support', 'starts_on' => now()->subDays(20)->toDateString(), 'ends_on' => now()->addDays(9)->toDateString(), 'items' => ['management_visit' => 8]])->assertCreated();
        Complaint::create(['client_id' => $this->salon->id, 'kind' => 'quality', 'severity' => 'high', 'details' => 'Poor', 'created_at' => now()->subDays(2)]);
        $boss = $this->user('management');
        $this->assertSame(['unconfirmed' => 1, 'late' => 0, 'missed' => 0, 'reports' => 0, 'packages' => 1, 'complaints' => 1], $watch());
        $this->assertSame(0, array_sum($watch()));
        $this->assertDatabaseHas('alerts', ['user_id' => $boss->id]);

        $this->travelTo($v->starts_at->copy()->addMinutes(16));
        $this->assertSame(1, $watch()['late']);
        $this->travelTo($v->ends_at->copy()->addMinutes(31));
        $this->assertSame(1, $watch()['missed']);
        $this->assertSame('missed', $v->fresh()->status);
        $this->assertSame(0, array_sum($watch()));
        $this->assertStringContainsString('Missed visit', $this->actingAs($this->consultant->user)->getJson('/api/alerts')->json('data.0.text'));
        $this->postJson("/api/visits/{$v->id}/check-in", self::AT_SITE + ['agree' => true])->assertUnprocessable();

        $v->update(['status' => 'report_due', 'checked_in_at' => $v->starts_at, 'checked_out_at' => $v->ends_at]);
        $this->travelTo($v->report_due_at->copy()->addMinute());
        $this->assertSame(1, $watch()['reports']);
    }

    public function test_packages_show_what_is_done_and_what_is_left(): void
    {
        $this->actingAs($this->ops);
        $body = ['client_id' => $this->salon->id, 'name' => 'Monthly support', 'starts_on' => now()->startOfMonth()->toDateString(), 'ends_on' => now()->endOfMonth()->toDateString(), 'items' => ['management_visit' => 8, 'coaching' => 3]];
        $this->postJson('/api/packages', ['items' => []] + $body)->assertUnprocessable();
        $this->postJson('/api/packages', ['items' => ['document' => 42]] + $body)->assertJsonValidationErrors('project_id');
        $p = $this->postJson('/api/packages', $body)->assertCreated()->json();
        $item = collect($p['progress'])->firstWhere('kind', 'management_visit')['id'];
        $this->postJson('/api/visits', $this->plan(['client_id' => $this->client('Other')->id, 'package_item_id' => $item]))->assertJsonValidationErrors('package_item_id');
        $this->reported(['package_item_id' => $item]);
        $this->published(['package_item_id' => $item, 'starts_at' => now()->addHours(3)->format('Y-m-d H:i')]);
        $row = collect($this->getJson('/api/packages')->json('data.0.progress'))->firstWhere('kind', 'management_visit');
        $this->assertSame([8, 1, 0, 1, 7, 6], [$row['quantity'], $row['completed'], $row['approved'], $row['booked'], $row['outstanding'], $row['unbooked']]);
        $this->putJson("/api/packages/{$p['id']}", ['items' => ['coaching' => 3]] + $body)->assertJsonValidationErrors('items.management_visit');

        $next = $this->postJson("/api/packages/{$p['id']}/renew")->assertCreated()->assertJsonPath('progress.0.completed', 0)->json();
        $this->assertSame([now()->startOfMonth()->addMonth()->toDateString(), now()->startOfMonth()->addMonth()->endOfMonth()->toDateString()], [$next['starts_on'], $next['ends_on']]);
        $this->postJson("/api/packages/{$p['id']}/renew")->assertUnprocessable();
        $this->assertSame(2, SupportPackage::count());
    }

    public function test_rejected_work_opens_a_complaint_and_goes_back(): void
    {
        $v = $this->reported();
        $this->actingAs($this->ops)->postJson("/api/visits/{$v->id}/verify", ['decision' => 'accept'])->assertOk();
        $this->byClient($v, 'decide', ['decision' => 'rejected', 'comment' => 'Half the session was missing'])->assertOk();
        $c = Complaint::sole();
        $this->assertSame(['disputed', 'incomplete_work', 'high', $this->consultant->id], [$v->fresh()->status, $c->kind, $c->severity, $c->consultant_id]);
        $this->postJson("/api/visits/{$v->id}/validate")->assertUnprocessable();
        $this->postJson("/api/visits/{$v->id}/verify", ['decision' => 'return', 'note' => 'Finish the second half'])->assertOk()->assertJsonPath('status', 'returned');
        $this->actingAs($this->consultant->user)->postJson("/api/visits/{$v->id}/report", ['activities' => 'Finished'])->assertOk()->assertJsonPath('status', 'submitted');

        $this->actingAs($this->ops);
        $edit = ['kind' => 'incomplete_work', 'severity' => 'high'];
        $this->putJson("/api/complaints/{$c->id}", $edit + ['status' => 'resolved'])->assertJsonValidationErrors('resolution');
        $this->putJson("/api/complaints/{$c->id}", $edit + ['status' => 'resolved', 'resolution' => 'Session completed'])->assertOk();
        $this->getJson('/api/complaints?status=unresolved')->assertJsonPath('total', 0);
        $this->assertSame(1, collect($this->getJson('/api/quality/consultants')->json())->firstWhere('id', $this->consultant->id)['complaints']);
    }

    public function test_erasure_ends_links_and_removes_locations(): void
    {
        $v = $this->reported();
        $people = app(PersonalData::class);
        $export = json_encode($people->export($this->consultant->fresh()));
        $this->assertStringContainsString('-1.292100, 36.821900', $export);
        $this->assertStringNotContainsString('36.8219', (string) DB::table('activity_logs')->where('subject_type', 'visit')->pluck('changes')->join(' '));
        $rule = RetentionRule::where('key', 'visit_locations')->firstOrFail();
        $this->as('management');
        $this->getJson("/api/privacy/retention/{$rule->id}/due")->assertJsonPath('total', 0);
        $this->travel(7)->months();
        $this->getJson("/api/privacy/retention/{$rule->id}/due")->assertJsonPath('total', 1);
        $this->putJson("/api/privacy/retention/{$rule->id}", ['months' => 6, 'purpose' => 'Attendance questions', 'active' => true])->assertOk();
        $this->postJson("/api/privacy/retention/{$rule->id}/erase", ['ids' => [$v->id]])->assertJson(['erased' => 1]);
        $this->assertSame([null, 0], [$v->fresh()->check_in_latitude, $v->fresh()->check_in_distance]);

        $contact = $this->salon->contacts()->first();
        $people->erase($contact, 'Request');
        $this->assertSame(0, VisitInvite::count());
        $this->assertDatabaseMissing('activity_logs', ['subject_type' => 'visit', 'description' => 'Owner Naomi']);
        $this->assertStringNotContainsString('Owner Naomi', DB::table('activity_logs')->pluck('description')->join(' '));

        $planned = $this->published(['starts_at' => now()->addDay()->format('Y-m-d H:i')]);
        $this->assertStringContainsString('visits planned', $people->blocker($this->consultant->fresh()));
        $this->postJson("/api/visits/{$planned->id}/cancel", ['reason' => 'Leaving'])->assertOk();
        $this->assertNull($people->blocker($this->consultant->fresh()));
    }
}
