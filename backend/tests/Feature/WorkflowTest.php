<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\ClientUpdate;
use App\Models\Consultant;
use App\Models\Engagement;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\ServiceCategory;
use App\Models\Specialisation;
use App\Notifications\ProjectProgress;
use App\Services\AssessmentScoring;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WorkflowTest extends TestCase
{
    private function lead(): Lead
    {
        $id = $this->postJson('/api/leads', ['business_name' => 'Nia Salon', 'contact_name' => 'Nia', 'phone' => '+254700000001', 'source' => 'website',
            'service_category_id' => ServiceCategory::value('id'), 'estimated_value' => 200000])->assertCreated()->assertJsonPath('stage', 'new_enquiry')->json('id');

        return Lead::find($id);
    }

    public function test_enquiry_becomes_a_client_an_engagement_and_a_project(): void
    {
        $this->as('business_development');
        $lead = $this->lead();
        $this->postJson("/api/leads/{$lead->id}/interactions", ['type' => 'call', 'body' => 'Called'])->assertOk()->assertJsonPath('stage', 'contacted');
        $c = $this->postJson("/api/leads/{$lead->id}/consultations", ['scheduled_at' => now()->addDay()->toIso8601String(), 'channel' => 'video'])
            ->assertJsonPath('stage', 'consultation_scheduled')->json('consultations.0.id');
        $this->patchJson("/api/consultations/$c", ['status' => 'completed'])->assertOk();
        $this->assertSame('consultation_completed', $lead->fresh()->stage);
        $this->patchJson("/api/leads/{$lead->id}/stage", ['stage' => 'won'])->assertUnprocessable();
        $this->patchJson("/api/leads/{$lead->id}/stage", ['stage' => 'lost'])->assertUnprocessable();

        $body = ['category' => 'salon', 'create_engagement' => true, 'engagement_title' => 'SOP rollout', 'service_category_id' => $lead->service_category_id];
        $clientId = $this->postJson("/api/leads/{$lead->id}/convert", $body)->assertCreated()->assertJsonPath('status', 'onboarding')->json('id');
        $this->postJson("/api/leads/{$lead->id}/convert", $body)->assertUnprocessable();
        $client = Client::find($clientId);
        $this->assertMatchesRegularExpression('/^CL-\d{4,}$/', $client->code);
        $this->assertEqualsCanonicalizing(['registration', 'services', 'consultation'], $client->onboardingSteps()->whereNotNull('completed_at')->pluck('key')->all());
        $this->postJson("/api/clients/$clientId/steps/project")->assertUnprocessable();

        $e = Engagement::firstWhere('client_id', $clientId);
        $this->assertSame(200000.0, $e->contract_value);
        $this->postJson("/api/engagements/{$e->id}/submit")->assertOk();
        $this->postJson("/api/engagements/{$e->id}/decide", ['decision' => 'approved'])->assertForbidden();

        $ops = $this->as('operations');
        $project = ['name' => 'SOP rollout', 'manager_id' => $ops->id, 'start_date' => '2027-01-05', 'due_date' => '2027-03-05', 'budget' => 100000, 'priority' => 'high'];
        $this->postJson("/api/engagements/{$e->id}/convert", $project)->assertUnprocessable();
        $this->as('management');
        $this->postJson("/api/engagements/{$e->id}/decide", ['decision' => 'approved'])->assertOk();
        $this->actingAs($ops);
        $pid = $this->postJson("/api/engagements/{$e->id}/convert", $project)->assertCreated()->assertJsonPath('status', 'not_started')->json('id');
        $this->postJson("/api/engagements/{$e->id}/convert", $project)->assertUnprocessable();

        $consultant = $this->activeConsultant();
        $this->postJson("/api/projects/$pid/team", ['consultant_id' => $consultant->id, 'role' => 'Lead', 'allocation' => 60])->assertOk();
        $done = $client->onboardingSteps()->whereNotNull('completed_at')->pluck('key');
        $this->assertTrue($done->contains('proposal') && $done->contains('project') && $done->contains('consultant'));
        $this->assertTrue(ActivityLog::where('action', 'approved')->where('subject_type', 'engagement')->exists());
    }

    public function test_assessment_scores_gaps_and_exports_a_pdf(): void
    {
        $this->as('operations');
        $client = $this->client();
        $a = $this->postJson('/api/assessments', ['client_id' => $client->id, 'title' => 'Baseline'])->assertCreated();
        $id = $a->json('id');
        $this->assertCount(18, $a->json('responses'));
        $this->postJson("/api/assessments/$id/complete")->assertUnprocessable();
        $this->get("/api/assessments/$id/pdf")->assertConflict();

        $responses = collect($a->json('responses'))->map(fn ($r) => ['id' => $r['id'], 'score' => $r['category'] === 'people' ? 1 : 5, 'note' => null]);
        $this->putJson("/api/assessments/$id", ['summary' => 'Ok', 'responses' => $responses->all()])->assertOk();
        $r = $this->postJson("/api/assessments/$id/complete")->assertOk()->assertJsonPath('scores.categories.people', 0)->assertJsonPath('scores.categories.growth', 100);
        $total = collect($a->json('responses'));
        $this->assertSame((int) round(100 * $total->where('category', '!=', 'people')->sum('weight') / $total->sum('weight')), $r->json('scores.overall'));
        $this->assertCount(5, $r->json('improvement_plans'));
        $this->putJson("/api/assessments/$id", ['summary' => 'Changed'])->assertUnprocessable();
        $this->assertStringStartsWith('%PDF', $this->get("/api/assessments/$id/pdf")->assertOk()->getContent());
        $this->assertNotNull($client->onboardingSteps()->where('key', 'assessment')->value('completed_at'));

        $s = new AssessmentScoring;
        $this->assertSame(['high', 'high', 'medium', 'low', 'medium', 'low'], [$s->priority(1, 3), $s->priority(2, 2), $s->priority(1, 1), $s->priority(2, 1), $s->priority(3, 2), $s->priority(3, 1)]);
    }

    public function test_consultant_onboarding_runs_in_order_and_opens_an_account(): void
    {
        Storage::fake('local');
        Notification::fake();
        $ops = $this->as('operations');
        $id = $this->postJson('/api/consultants', ['name' => 'Asha', 'email' => 'asha@example.test', 'phone' => '+254700000002', 'title' => 'Trainer',
            'national_id' => '11112222', 'specialisation_ids' => [Specialisation::value('id')]])->assertCreated()->json('id');
        $url = "/api/consultants/$id";
        $step = fn (string $k) => $this->postJson("$url/steps/$k");
        $doc = fn (string $cat) => $this->postJson('/api/documents', ['title' => $cat, 'category' => $cat, 'consultant_id' => $id, 'file' => UploadedFile::fake()->createWithContent('a.txt', 'x')])->assertCreated();

        $step('qualifications')->assertUnprocessable();
        $step('documents')->assertUnprocessable();
        $doc('cv');
        $step('documents')->assertOk();
        $this->postJson("$url/decide", ['decision' => 'approved'])->assertUnprocessable();
        $step('qualifications')->assertOk();
        $step('interview')->assertUnprocessable();
        $iv = $this->postJson("$url/interviews", ['scheduled_at' => now()->toIso8601String(), 'channel' => 'video', 'interviewer_id' => $ops->id])->assertOk()->json('interviews.0.id');
        $this->putJson("$url/interviews/$iv", ['score' => 9, 'evaluation' => 'Strong', 'recommendation' => 'hire'])->assertOk();
        $this->postJson("$url/decide", ['decision' => 'approved'])->assertOk()->assertJsonPath('status', 'approved');
        $this->postJson("$url/activate")->assertUnprocessable();
        $step('contract')->assertUnprocessable();
        $doc('consultant_agreement');
        foreach (['contract', 'agreement', 'orientation'] as $k) {
            $step($k)->assertOk();
        }
        $this->postJson("$url/activate")->assertOk()->assertJsonPath('status', 'active')->assertJsonPath('availability', 'available');
        $c = Consultant::find($id);
        $this->assertFalse($c->onboardingSteps()->whereNull('completed_at')->exists());
        Notification::assertSentTo($c->user, ResetPassword::class);
    }

    public function test_consultants_cannot_be_overbooked_or_assigned_before_onboarding(): void
    {
        $this->as('operations');
        $c = $this->activeConsultant();
        [$one, $two, $three] = [$this->project(), $this->project(), $this->project()];
        $assign = fn ($p, $pct, $who = null) => $this->postJson("/api/projects/{$p->id}/team", ['consultant_id' => ($who ?? $c)->id, 'role' => 'Lead', 'allocation' => $pct]);
        $assign($one, 60)->assertOk();
        $assign($one, 10)->assertUnprocessable();
        $this->assertSame('partially_available', $c->fresh()->availability);
        $assign($two, 50)->assertUnprocessable()->assertJsonValidationErrorFor('allocation');
        $assign($two, 40)->assertOk();
        $this->assertSame('assigned', $c->fresh()->availability);
        $this->patchJson("/api/projects/{$one->id}/status", ['status' => 'cancelled'])->assertOk();
        $this->assertSame('partially_available', $c->fresh()->availability);
        $applicant = Consultant::create(['name' => 'New', 'email' => 'new@example.test']);
        $assign($three, 10, $applicant)->assertUnprocessable();
    }

    public function test_deliverable_review_and_project_completion_rules(): void
    {
        Storage::fake('local');
        $p = $this->project();
        $c = $this->activeConsultant();
        $this->assign($p, $c);
        $this->as('operations');
        $url = "/api/projects/{$p->id}";
        $d = $this->postJson("$url/deliverables", ['title' => 'Report'])->assertOk()->json('deliverables.0.id');
        $this->postJson("$url/tasks", ['title' => 'Work', 'priority' => 'high', 'assignee_id' => $this->activeConsultant()->user_id])->assertUnprocessable();
        $t = $this->postJson("$url/tasks", ['title' => 'Work', 'priority' => 'high', 'assignee_id' => $c->user_id])->assertOk()->json('tasks.0.id');
        $this->postJson("$url/deliverables/$d/decide", ['decision' => 'approved'])->assertUnprocessable();

        $file = fn ($s) => ['file' => UploadedFile::fake()->createWithContent('r.txt', $s)];
        $this->actingAs($c->user);
        $this->postJson("$url/deliverables/$d/submit", $file('v1'))->assertOk();
        $this->postJson("$url/deliverables/$d/submit", $file('v2'))->assertUnprocessable();
        $this->postJson("$url/deliverables/$d/decide", ['decision' => 'approved'])->assertForbidden();
        $this->patchJson("$url/status", ['status' => 'under_review'])->assertForbidden();

        $this->as('operations');
        $this->postJson("$url/deliverables/$d/decide", ['decision' => 'revision_requested'])->assertUnprocessable();
        $this->postJson("$url/deliverables/$d/decide", ['decision' => 'revision_requested', 'note' => 'Add costs'])->assertOk();
        $this->actingAs($c->user)->postJson("$url/deliverables/$d/submit", $file('v2'))->assertOk()->assertJsonCount(2, 'deliverables.0.document.versions');

        $this->as('operations');
        $this->patchJson("$url/status", ['status' => 'completed'])->assertUnprocessable();
        $this->patchJson("$url/status", ['status' => 'under_review'])->assertOk();
        $this->patchJson("$url/status", ['status' => 'completed'])->assertUnprocessable();
        $this->postJson("$url/deliverables/$d/decide", ['decision' => 'approved'])->assertOk();
        $this->patchJson("$url/tasks/$t", ['progress' => 100])->assertOk()->assertJsonPath('tasks.0.status', 'done');
        $this->patchJson("$url/status", ['status' => 'completed', 'client_rating' => 5])->assertOk()->assertJsonPath('client_rating', 5);
        $this->assertSame('available', $c->fresh()->availability);
        $this->actingAs($c->user)->getJson($url)->assertOk();
    }

    public function test_invoices_total_correctly_and_drive_the_dashboard(): void
    {
        $p = $this->project();
        $this->as('finance');
        $body = ['client_id' => $p->client_id, 'project_id' => $p->id, 'invoice_date' => today()->toDateString(), 'due_date' => today()->addWeek()->toDateString(), 'tax_rate' => 16,
            'items' => [['description' => 'Deposit', 'quantity' => 2, 'unit_price' => 50000.55], ['description' => 'Travel', 'quantity' => 1, 'unit_price' => 1000]]];
        $inv = $this->postJson('/api/invoices', $body)->assertCreated()->assertJsonPath('subtotal', 101001.1)->assertJsonPath('tax', 16160.18)->assertJsonPath('total', 117161.28)->json('id');
        $this->postJson('/api/invoices', ['client_id' => $this->client('Other')->id] + $body)->assertUnprocessable();
        $pay = fn ($amount, $ref) => $this->postJson("/api/invoices/$inv/payments", ['amount' => $amount, 'method' => 'mpesa', 'reference' => $ref, 'paid_on' => today()->toDateString()]);
        $pay(200000, 'AAA')->assertUnprocessable();
        $pay(17161.28, 'AAA')->assertOk();
        $pay(1000, 'AAA')->assertUnprocessable()->assertJsonValidationErrorFor('reference');
        $this->postJson("/api/invoices/$inv/void")->assertUnprocessable();

        $dash = $this->getJson('/api/dashboard')->assertOk();
        $this->assertEquals(17161.28, $dash->json('kpis.total_revenue'));
        $this->assertEquals(100000, $dash->json('kpis.outstanding'));
        $this->assertEquals(1, $dash->json('kpis.active_projects'));
        $this->assertNull($dash->json('kpis.client_satisfaction'));
        $other = ServiceCategory::where('id', '!=', $p->service_category_id)->value('id');
        $this->assertEquals(0, $this->getJson("/api/dashboard?service_category_id=$other")->json('kpis.total_revenue'));

        $this->as('operations');
        $ops = $this->getJson('/api/dashboard')->assertOk()->assertJsonMissingPath('kpis.total_revenue')->assertJsonMissingPath('revenue');
        $this->assertNotContains('invoice', collect($ops->json('activity'))->pluck('subject_type'));
    }

    public function test_dashboard_pipeline_follows_lead_stages_and_permission(): void
    {
        $this->as('business_development');
        $this->lead();
        $won = $this->lead();
        $won->update(['stage' => 'won', 'closed_at' => now()->subYears(3)]);
        $stages = fn () => collect($this->getJson('/api/dashboard')->assertOk()->json('pipeline'))->keyBy('key');
        $this->assertEquals([1, 200000], [$stages()['enquiry']['count'], $stages()['enquiry']['value']]);
        $this->assertSame(0, $stages()['won']['count']);
        $won->update(['closed_at' => now()]);
        $this->assertSame(1, $stages()['won']['count']);
        $this->assertSame(['won' => 1, 'lost' => 0, 'open' => 1], $this->getJson('/api/dashboard')->json('lead_outcomes'));

        $this->as('finance');
        $this->getJson('/api/dashboard')->assertOk()->assertJsonMissingPath('pipeline')->assertJsonMissingPath('lead_outcomes');
    }

    public function test_lead_overview_counts_owners_win_rate_and_quiet_leads(): void
    {
        $me = $this->as('business_development');
        $quiet = $this->lead();
        $this->lead()->update(['stage' => 'won', 'closed_at' => now()]);
        $this->lead()->update(['stage' => 'lost', 'closed_at' => now()]);
        $this->lead()->update(['stage' => 'lost', 'closed_at' => now()->subYears(2)]);
        Lead::whereKey($quiet->id)->toBase()->update(['updated_at' => now()->subDays(9), 'next_follow_up' => today()]);
        $o = $this->getJson('/api/leads/overview')->assertOk()->assertJsonPath('kpis.open', 1)->assertJsonPath('kpis.win_rate', 50)->assertJsonPath('kpis.follow_ups_due', 1);
        $this->assertEquals([$me->id, 1, 200000, 1, 1], array_values(collect($o->json('owners.0'))->only('id', 'open', 'value', 'won', 'lost')->all()));
        $this->assertSame([$quiet->id, 9], [$o->json('quiet.0.id'), $o->json('quiet.0.idle_days')]);
        $this->postJson("/api/leads/{$quiet->id}/interactions", ['type' => 'call', 'body' => 'Called'])->assertOk();
        $this->assertSame([], $this->getJson('/api/leads/overview')->json('quiet'));

        $this->as('finance');
        $this->getJson('/api/leads/overview')->assertForbidden();
    }

    public function test_sales_targets_follow_payments_and_stay_private(): void
    {
        $this->travelTo('2027-07-02 12:00');
        $seller = $this->user('business_development');
        $mine = $this->client('Mine');
        $mine->update(['account_manager_id' => $seller->id]);
        $pay = function ($client, $amount, $on) {
            $i = Invoice::create(['client_id' => $client->id, 'invoice_date' => $on, 'due_date' => $on, 'subtotal' => $amount, 'total' => $amount]);
            $i->payments()->create(['amount' => $amount, 'method' => 'cash', 'paid_on' => $on]);
        };
        $pay($mine, 300000, '2027-01-01');
        $pay($mine, 50000, '2026-12-31');
        $pay($this->client('Unowned'), 100000, '2027-06-30');

        $this->as('management');
        $this->getJson('/api/targets')->assertOk()->assertJsonPath('company.target', null)->assertJsonPath('company.id', null);
        $id = $this->putJson('/api/targets', ['year' => 2027, 'user_id' => null, 'amount' => 1000000])->assertSuccessful()->json('id');
        $this->putJson('/api/targets', ['year' => 2027, 'user_id' => null, 'amount' => 1200000])->assertOk()->assertJsonPath('id', $id);
        $this->putJson('/api/targets', ['year' => 2027, 'user_id' => $seller->id, 'amount' => 400000])->assertSuccessful();
        $this->putJson('/api/targets', ['year' => 2027, 'user_id' => $this->user('consultant')->id, 'amount' => 1])->assertUnprocessable();
        $this->putJson('/api/targets', ['year' => 2027, 'amount' => 0])->assertUnprocessable();

        $d = $this->getJson('/api/targets?year=2027')->assertOk();
        $this->assertEquals([1200000, 400000, 33, 800000], array_values(collect($d->json('company'))->only('target', 'achieved', 'percent', 'remaining')->all()));
        $this->assertEqualsWithDelta(1200000 * 183 / 365, $d->json('company.expected'), 0.01);
        $this->assertFalse($d->json('company.on_pace'));
        $this->assertEqualsWithDelta(800000 / 6, $d->json('company.per_month'), 0.01);
        $this->assertEquals([300000, 100000], [$d->json('company.months.0.value'), $d->json('company.months.5.value')]);
        $this->assertEquals([[$seller->id, 300000, 75, true], [null, 100000, null, null]],
            collect($d->json('staff'))->map(fn ($s) => [$s['user_id'], $s['achieved'], $s['percent'] ?? null, $s['on_pace'] ?? null])->all());
        $this->assertEquals(50000, $this->getJson('/api/targets?year=2026')->json('company.achieved'));
        $this->getJson('/api/dashboard')->assertJsonPath('target.percent', 33)->assertJsonPath('my_target', null);

        $this->actingAs($seller);
        $this->getJson('/api/targets')->assertForbidden();
        $this->getJson('/api/dashboard')->assertOk()->assertJsonMissingPath('target')->assertJsonPath('my_target.percent', 75);
        $this->as('finance');
        $this->getJson('/api/targets')->assertOk();
        $this->putJson('/api/targets', ['year' => 2027, 'amount' => 5])->assertForbidden();
        $this->deleteJson("/api/targets/$id")->assertForbidden();
        $this->as('management');
        $this->deleteJson("/api/targets/$id")->assertNoContent();
        $this->assertDatabaseHas('activity_logs', ['subject_type' => 'sales_target', 'action' => 'deleted']);
    }

    public function test_selected_projects_alert_the_reporting_line(): void
    {
        $director = $this->user('management');
        $gone = $this->user('operations', ['active' => false, 'reports_to' => $director->id]);
        $manager = $this->user('operations', ['reports_to' => $gone->id]);
        $outsider = $this->user('operations');
        $c = $this->activeConsultant();
        $project = $this->project(null, ['manager_id' => $manager->id]);
        $other = $this->project(null, ['manager_id' => $manager->id]);
        $this->assign($project, $c);
        $task = $project->tasks()->create(['title' => 'Audit stock', 'assignee_id' => $c->user_id]);
        $url = "/api/projects/{$project->id}";
        $texts = fn ($user) => $this->actingAs($user)->getJson('/api/alerts')->assertOk()->json('data.*.text');
        $this->assertDatabaseCount('alerts', 0);

        $this->actingAs($manager)->putJson("$url/notifications", ['notify_line' => true, 'client_contact_id' => null])->assertOk()
            ->assertJsonPath('line.*.id', [$manager->id, $director->id]);
        $this->assertSame([], $texts($manager), 'Nobody is told about their own action.');
        $this->assertSame(['Project "Test project" notification settings changed'], $texts($director));

        $this->actingAs($c->user);
        $this->getJson("$url/notifications")->assertForbidden();
        $this->putJson("$url/notifications", ['notify_line' => false, 'client_contact_id' => null])->assertForbidden();
        $this->patchJson("$url/tasks/{$task->id}", ['progress' => 50])->assertOk();
        $this->patchJson("$url/tasks/{$task->id}", ['progress' => 75])->assertOk();
        $this->postJson("$url/comments", ['body' => 'A private remark'])->assertOk();
        Storage::fake('local');
        $d = $project->deliverables()->create(['title' => 'Stock report']);
        $this->postJson("$url/deliverables/{$d->id}/submit", ['file' => UploadedFile::fake()->create('r.pdf', 5, 'application/pdf')])->assertOk();
        $expected = ['Deliverable "Stock report" submitted for review', 'Deliverable "Stock report" created', 'New comment', 'Task "Audit stock" is now 75% complete', 'Task "Audit stock" moved to in progress'];
        $this->assertSame($expected, $texts($manager));
        $this->assertSame([...$expected, 'Project "Test project" notification settings changed'], $texts($director));
        foreach ([$outsider, $gone, $c->user] as $nobody) {
            $this->assertDatabaseMissing('alerts', ['user_id' => $nobody->id]);
        }
        $other->tasks()->create(['title' => 'Not selected']);
        $this->assertDatabaseMissing('alerts', ['project_id' => $other->id]);

        $this->actingAs($outsider)->postJson('/api/alerts/read')->assertNoContent();
        $first = $this->actingAs($manager)->getJson('/api/alerts')->assertJsonPath('unread', 5)->json('data.0.id');
        $this->postJson('/api/alerts/read', ['ids' => [$first]])->assertNoContent();
        $this->getJson('/api/alerts?unread=1')->assertJsonPath('unread', 4)->assertJsonPath('total', 4);
        $this->postJson('/api/alerts/read')->assertNoContent();
        $this->getJson('/api/alerts')->assertJsonPath('unread', 0)->assertJsonPath('total', 5);
        $this->actingAs($director)->getJson('/api/alerts')->assertJsonPath('unread', 6);
    }

    public function test_reporting_lines_cannot_form_a_circle(): void
    {
        $this->as('super_admin');
        $top = $this->user('management');
        $mid = $this->user('operations', ['reports_to' => $top->id]);
        $low = $this->user('operations', ['reports_to' => $mid->id]);
        $body = fn ($u, $to) => ['name' => $u->name, 'email' => $u->email, 'role_id' => $u->role_id, 'active' => true, 'reports_to' => $to];
        $this->putJson("/api/admin/users/{$top->id}", $body($top, $low->id))->assertJsonValidationErrors('reports_to');
        $this->putJson("/api/admin/users/{$top->id}", $body($top, $top->id))->assertJsonValidationErrors('reports_to');
        $this->putJson("/api/admin/users/{$low->id}", $body($low, $top->id))->assertOk()->assertJsonPath('manager.id', $top->id);
    }

    public function test_client_updates_go_to_the_chosen_contact_at_key_points_only(): void
    {
        Notification::fake();
        $manager = $this->as('operations');
        $client = $this->client();
        $contact = $client->contacts()->create(['name' => 'Nia', 'email' => 'nia@example.test', 'is_primary' => true]);
        $noEmail = $client->contacts()->create(['name' => 'Ken']);
        $stranger = $this->client('Other')->contacts()->create(['name' => 'Zed', 'email' => 'zed@example.test']);
        $project = $this->project($client, ['manager_id' => $manager->id]);
        $task = $project->tasks()->create(['title' => 'Internal task', 'progress' => 40]);
        $milestone = $project->milestones()->create(['name' => 'Training done']);
        $url = "/api/projects/{$project->id}";

        $this->postJson("$url/updates", ['message' => 'Too early'])->assertUnprocessable();
        foreach ([$noEmail, $stranger] as $wrong) {
            $this->putJson("$url/notifications", ['notify_line' => false, 'client_contact_id' => $wrong->id])->assertJsonValidationErrors('client_contact_id');
        }
        $this->putJson("$url/notifications", ['notify_line' => false, 'client_contact_id' => $contact->id])->assertOk();
        $this->patchJson("$url/tasks/{$task->id}", ['progress' => 60])->assertOk();
        $this->postJson("$url/comments", ['body' => 'Internal remark'])->assertOk();
        Notification::assertNothingSent();

        $this->patchJson("$url/status", ['status' => 'under_review'])->assertOk();
        $this->as('management');
        $this->postJson("$url/milestones/{$milestone->id}/toggle")->assertOk();
        $this->postJson("$url/updates", ['message' => "First line\nSecond line"])->assertCreated();
        Notification::assertSentOnDemandTimes(ProjectProgress::class, 3);
        Notification::assertSentOnDemand(ProjectProgress::class, fn ($n, $via, $to) => $to->routes['mail'] === 'nia@example.test'
            && $n->toMail($to)->replyTo[0][0] === $manager->email);
        $updates = $this->getJson("$url/notifications")->assertOk()->json('updates');
        $this->assertSame(['sent', 'sent', 'sent'], array_column($updates, 'status'));
        $this->assertSame("We have completed the milestone \"Training done\" on your project \"Test project\".\nOverall progress: 60%.", $updates[1]['message']);
        $this->postJson("$url/updates/{$updates[0]['id']}/resend")->assertUnprocessable();
        ClientUpdate::whereKey($updates[0]['id'])->update(['status' => 'failed']);
        $this->postJson("$url/updates/{$updates[0]['id']}/resend")->assertNoContent();
        Notification::assertSentOnDemandTimes(ProjectProgress::class, 4);

        $this->patchJson("$url/status", ['status' => 'cancelled'])->assertOk();
        Notification::assertSentOnDemandTimes(ProjectProgress::class, 4);

        config(['mail.default' => 'log']);
        $this->postJson("$url/updates", ['message' => 'Not really sent'])->assertCreated();
        $this->getJson("$url/notifications")->assertJsonPath('email_ready', false)->assertJsonPath('updates.0.status', 'logged')->assertJsonPath('updates.0.sent_at', null);
    }

    public function test_audit_entries_cannot_be_altered(): void
    {
        $this->client();
        $log = ActivityLog::firstOrFail();
        $before = $log->description;
        $this->assertFalse($log->update(['description' => 'x']));
        $this->assertFalse($log->delete());
        $this->assertSame($before, $log->fresh()->description);
    }
}
