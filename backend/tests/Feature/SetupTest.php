<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\ClientContact;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Project;
use App\Models\ProjectDecision;
use App\Models\ProjectLink;
use App\Models\ProjectPayment;
use App\Models\Quotation;
use App\Models\ServiceCategory;
use App\Notifications\OwnerMail;
use App\Services\PersonalData;
use App\Services\Setup;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SetupTest extends TestCase
{
    private function owner(Project $p): ClientContact
    {
        return $p->client->contacts()->create(['name' => 'Baraka Otieno', 'email' => 'baraka@blade.test', 'is_primary' => true]);
    }

    private function link(Project $p, ?ClientContact $c = null): string
    {
        $c ??= $this->owner($p);
        $this->postJson("/api/projects/{$p->id}/setup/links", ['client_contact_id' => $c->id, 'email' => false])->assertOk();

        return ProjectLink::where('client_contact_id', $c->id)->sole()->token;
    }

    private function stage(Project $p, string $name, array $extra = []): int
    {
        $this->postJson("/api/projects/{$p->id}/milestones", $extra + ['name' => $name])->assertOk();

        return $p->milestones()->where('name', $name)->value('id');
    }

    public function test_the_plan_for_a_new_business_is_laid_out_in_order(): void
    {
        $this->as('operations');
        $p = $this->project(null, ['start_date' => '2026-01-05', 'due_date' => '2026-02-01']);
        $options = $this->getJson("/api/projects/{$p->id}/setup")->assertOk()->json('template');
        $this->assertCount(19, $options);
        $url = "/api/projects/{$p->id}/setup/plan";
        $this->postJson($url, ['stages' => ['nonsense']])->assertStatus(422);
        $data = $this->postJson($url, ['stages' => array_column($options, 'value'), 'investment_budget' => 10000000])->assertOk()->assertJsonPath('investment_budget', 10000000)->json();
        $stages = collect($data['stages'])->keyBy('name');
        $this->assertCount(19, $stages);
        foreach ($stages as $s) {
            foreach ($s['after'] as $id) {
                $this->assertGreaterThan($stages->firstWhere('id', $id)['due_date'], $s['start_date'], $s['name']);
            }
        }
        // consultation 1, discovery 3, assessment 5, scouting 14: worked out by hand from 5 January.
        $this->assertSame(['2026-01-14', '2026-01-27'], [$stages['Location scouting']['start_date'], $stages['Location scouting']['due_date']]);
        $this->assertSame(['not_started', 'waiting'], [$stages['Initial consultation']['state'], $stages['Business discovery']['state']]);
        $this->assertSame($stages->max('due_date'), $p->refresh()->due_date->toDateString());
        $this->postJson($url, ['stages' => ['launch']])->assertStatus(422);

        // Leaving out a stage passes its requirement on.
        $short = $this->project($p->client);
        $stages = collect($this->postJson("/api/projects/{$short->id}/setup/plan", ['stages' => ['scouting', 'design']])->assertOk()->json('stages'))->keyBy('name');
        $this->assertSame([$stages['Location scouting']['id']], $stages['Interior design and 3D renders']['after']);
    }

    public function test_work_waits_for_the_stages_before_it(): void
    {
        $this->as('operations');
        $p = $this->project();
        $a = $this->stage($p, 'Design');
        $b = $this->stage($p, 'Fit-out', ['after' => [$a]]);
        $c = $this->stage($p, 'Launch', ['after' => [$b]]);
        $url = "/api/projects/{$p->id}";
        $this->putJson("$url/milestones/$a", ['name' => 'Design', 'after' => [$c]])->assertJsonValidationErrors('after');
        $this->putJson("$url/milestones/$a", ['name' => 'Design', 'after' => [$a]])->assertJsonValidationErrors('after');
        $foreign = $this->stage($this->project($p->client), 'Elsewhere');
        $this->putJson("$url/milestones/$a", ['name' => 'Design', 'after' => [$foreign]])->assertJsonValidationErrors('after.0');

        $task = fn ($stage, $status = 'todo') => ['title' => "Work $stage", 'priority' => 'medium', 'status' => $status, 'milestone_id' => $stage];
        $this->postJson("$url/tasks", $task($b, 'in_progress'))->assertStatus(422);
        $this->postJson("$url/tasks", $task($b))->assertOk();
        $this->postJson("$url/tasks", $task($a))->assertOk();
        [$ta, $tb] = [$p->tasks()->where('milestone_id', $a)->value('id'), $p->tasks()->where('milestone_id', $b)->value('id')];
        $this->patchJson("$url/tasks/$tb", ['progress' => 50])->assertStatus(422);
        $this->patchJson("$url/tasks/$tb", ['status' => 'done'])->assertStatus(422);
        $this->postJson("$url/milestones/$b/toggle")->assertStatus(422);

        $this->patchJson("$url/tasks/$ta", ['progress' => 50])->assertOk();
        $stages = $this->getJson("$url/setup")->json('stages');
        $this->assertSame([['in_progress', 50, []], ['waiting', 0, ['Design']]], array_map(fn ($s) => [$s['state'], $s['progress'], $s['waits_for']], array_slice(collect($stages)->sortBy('id')->values()->all(), 0, 2)));
        $this->patchJson("$url/tasks/$ta", ['status' => 'done'])->assertOk();
        $this->postJson("$url/milestones/$a/toggle")->assertOk();
        $this->patchJson("$url/tasks/$tb", ['status' => 'done'])->assertOk();
        $this->postJson("$url/milestones/$b/toggle")->assertOk();
        $this->postJson("$url/milestones/$a/toggle")->assertStatus(422); // the next stage is already complete
        $this->putJson("$url/milestones/$b", ['name' => 'Fit-out', 'after' => [$a, $c]])->assertJsonValidationErrors('after');
    }

    public function test_the_owner_follows_and_decides_by_private_link(): void
    {
        Notification::fake();
        Storage::fake('local');
        $boss = $this->as('operations');
        $p = $this->project(null, ['manager_id' => $boss->id, 'investment_budget' => 10000000]);
        $url = "/api/projects/{$p->id}";
        $design = $this->stage($p, 'Interior design', ['needs_approval' => true, 'budget' => 400000, 'due_date' => today()->subDay()->toDateString()]);
        $this->stage($p, 'Fit-out', ['after' => [$design]]);
        $p->tasks()->create(['title' => 'Internal secret task', 'status' => 'done', 'progress' => 100, 'milestone_id' => $design]);
        $this->postJson("$url/setup/costs", ['milestone_id' => $design, 'description' => 'Architect', 'amount' => 150000, 'spent_on' => today()->toDateString()])->assertOk()->assertJsonPath('spent', 150000)->assertJsonPath('planned', 400000);
        $this->assertSame(0, Expense::count()); // the owner's money is not the company's
        $this->postJson("$url/milestones/$design/toggle")->assertStatus(422);

        $token = $this->link($p);
        $this->assertStringNotContainsString($token, ActivityLog::all()->toJson());
        $this->postJson("$url/deliverables", ['title' => '3D renders', 'milestone_id' => $design])->assertOk();
        $d = $p->deliverables()->sole();
        $ask = ['milestone_id' => $design, 'title' => 'Which look?', 'options' => ['Dark', 'Light'], 'deliverable_id' => $d->id];
        $this->postJson("$url/setup/decisions", $ask)->assertJsonValidationErrors('deliverable_id');
        $this->postJson("$url/deliverables/{$d->id}/submit", ['file' => UploadedFile::fake()->create('renders.pdf', 20, 'application/pdf')])->assertOk();
        $this->postJson("$url/deliverables/{$d->id}/decide", ['decision' => 'approved'])->assertOk();
        $this->postJson("$url/setup/decisions", ['options' => ['One']] + $ask)->assertJsonValidationErrors('options');
        $this->postJson("$url/setup/decisions", $ask)->assertOk();
        $this->app->terminate();
        Notification::assertSentOnDemand(OwnerMail::class, fn ($m, $c, $to) => $to->routes['mail'] === 'baraka@blade.test' && str_contains($m->toMail($to)->actionUrl, "/p/$token"));
        $row = ProjectDecision::sole();
        $this->patchJson("$url/status", ['status' => 'under_review'])->assertOk();
        $this->patchJson("$url/status", ['status' => 'completed'])->assertStatus(422);

        $this->postJson("$url/setup/payments", ['name' => 'Deposit', 'amount' => 200000, 'milestone_id' => null])->assertOk();
        $this->postJson("$url/setup/payments", ['name' => 'Design agreed', 'amount' => 100000, 'milestone_id' => $design])->assertOk();
        $this->as('finance');
        $this->postJson("$url/setup/payments/".ProjectPayment::where('name', 'Deposit')->value('id').'/invoice', ['invoice_date' => today()->toDateString(), 'due_date' => today()->toDateString(), 'tax_rate' => 16])->assertOk();

        $public = "/api/public/projects/$token";
        $this->getJson($public)->assertOk();
        $this->postJson("$public/decisions/{$row->id}", ['answer' => 'approved', 'choice' => 'Dark'])->assertStatus(422); // staff cannot answer as the owner
        $this->assertNull(ProjectLink::sole()->opened_at);
        $this->app['auth']->forgetGuards();
        $page = $this->getJson($public)->assertOk()->assertJsonPath('investment_budget', 10000000)->assertJsonPath('spent', 150000)->assertJsonPath('stages.0.late', true)->assertJsonPath('stages.0.responsible', $boss->name)->assertJsonPath('stages.1.waits_for.0', 'Interior design')->assertJsonPath('decisions.0.file', true)
            ->assertJsonPath('payments.0.state', 'invoiced')->assertJsonPath('payments.0.invoice.total', 232000)->assertJsonMissingPath('payments.0.invoice.id')->assertJsonPath('payments.1.state', 'upcoming')->assertJsonPath('payments.1.invoice', null);
        foreach (['Internal secret task', '300000', $token] as $private) { // tasks and what the work costs the company
            $this->assertStringNotContainsString($private, $page->content());
        }
        $this->get("$public/decisions/{$row->id}/file")->assertOk()->assertDownload('renders.pdf');
        $this->postJson("$public/decisions/{$row->id}", ['answer' => 'approved'])->assertJsonValidationErrors('choice');
        $this->postJson("$public/decisions/{$row->id}", ['answer' => 'approved', 'choice' => 'Pink'])->assertJsonValidationErrors('choice');
        $this->postJson("$public/decisions/{$row->id}", ['answer' => 'changes_requested'])->assertJsonValidationErrors('note');
        $this->postJson("$public/decisions/{$row->id}", ['answer' => 'approved', 'choice' => 'Dark'])->assertOk()->assertJsonPath('decisions.0.choice', 'Dark')->assertJsonPath('decisions.0.answered_by', 'Baraka Otieno');
        $this->postJson("$public/decisions/{$row->id}", ['answer' => 'approved', 'choice' => 'Light'])->assertStatus(422);
        $this->assertNotNull(ProjectLink::sole()->opened_at);
        $this->assertSame(1, DB::table('alerts')->where('user_id', $boss->id)->where('project_id', $p->id)->count());

        $this->actingAs($boss);
        $this->assertStringStartsWith("/projects/{$p->id}?tab=owner", $this->getJson('/api/alerts')->json('data.0.link'));
        $this->postJson("$url/milestones/$design/toggle")->assertOk();
        $this->deleteJson("$url/setup/links/".ProjectLink::value('id'))->assertOk();
        $this->getJson($public)->assertNotFound();
    }

    public function test_links_open_one_project_only_and_end_with_it(): void
    {
        $this->as('operations');
        [$p, $other] = [$this->project(), $this->project($this->client('Other'))];
        $token = $this->link($p);
        $stranger = $other->client->contacts()->create(['name' => 'Somebody Else']);
        $this->postJson("/api/projects/{$p->id}/setup/links", ['client_contact_id' => $stranger->id, 'email' => false])->assertJsonValidationErrors('client_contact_id');
        $this->postJson("/api/projects/{$other->id}/setup/links", ['client_contact_id' => $stranger->id, 'email' => true])->assertJsonValidationErrors('email');
        $this->postJson("/api/projects/{$other->id}/setup/decisions", ['title' => 'Private'])->assertOk();
        $row = ProjectDecision::sole();
        $this->postJson("/api/public/projects/$token/decisions/{$row->id}", ['answer' => 'approved'])->assertNotFound();
        $this->getJson("/api/public/projects/$token/decisions/{$row->id}/file")->assertNotFound();
        $this->getJson('/api/public/projects/'.str_repeat('a', 43))->assertNotFound();
        $p->update(['status' => 'completed', 'completed_at' => now()]);
        $this->travel(80)->days();
        $this->getJson("/api/public/projects/$token")->assertOk();
        $this->travel(20)->days();
        $this->getJson("/api/public/projects/$token")->assertNotFound();
    }

    public function test_payments_follow_the_stages_and_never_pass_the_contract(): void
    {
        $this->as('operations');
        $p = $this->project(); // contract value 500,000
        $s = $this->stage($p, 'Design');
        $url = "/api/projects/{$p->id}/setup/payments";
        $this->postJson($url, ['name' => 'Deposit', 'amount' => 200000, 'milestone_id' => null])->assertOk()->assertJsonPath('payments.0.state', 'ready');
        $this->postJson($url, ['name' => 'Design done', 'amount' => 300001, 'milestone_id' => $s])->assertJsonValidationErrors('amount');
        $this->postJson($url, ['name' => 'Design done', 'amount' => 300000, 'milestone_id' => $s])->assertOk()->assertJsonPath('payments.1.state', 'upcoming');
        [$deposit, $second] = ProjectPayment::orderBy('id')->pluck('id')->all();
        $dates = ['invoice_date' => today()->toDateString(), 'due_date' => today()->addWeek()->toDateString(), 'tax_rate' => 16];
        $this->postJson("$url/$deposit/invoice", $dates)->assertForbidden();
        $this->deleteJson("/api/projects/{$p->id}/milestones/$s")->assertStatus(422);

        $finance = $this->as('finance');
        $this->postJson("$url/$second/invoice", $dates)->assertStatus(422);
        $this->postJson("$url/$deposit/invoice", $dates)->assertOk()->assertJsonPath('payments.0.state', 'invoiced');
        $this->postJson("$url/$deposit/invoice", $dates)->assertStatus(422);
        $i = Invoice::sole();
        $this->assertSame([200000.0, 32000.0, 232000.0, $p->id], [$i->subtotal, $i->tax, $i->total, $i->project_id]);
        $this->postJson("/api/invoices/{$i->id}/payments", ['amount' => 232000, 'method' => 'cash', 'paid_on' => today()->toDateString()])->assertSuccessful();

        $this->as('operations');
        $this->deleteJson("$url/$deposit")->assertStatus(422);
        $this->putJson("$url/$deposit", ['name' => 'Deposit', 'amount' => 1, 'milestone_id' => null])->assertStatus(422);
        $this->postJson("/api/projects/{$p->id}/milestones/$s/toggle")->assertOk();
        $this->assertSame(1, DB::table('alerts')->where('user_id', $finance->id)->count());
        $this->actingAs($finance);
        $this->getJson("/api/projects/{$p->id}/setup")->assertJsonPath('payments.0.state', 'paid')->assertJsonPath('payments.1.state', 'ready');
        $this->postJson("$url/$second/invoice", $dates)->assertOk();
        $this->postJson('/api/invoices/'.Invoice::latest('id')->value('id').'/void')->assertOk();
        $this->getJson("/api/projects/{$p->id}/setup")->assertJsonPath('payments.1.state', 'ready');
        $this->postJson('/api/invoices', ['client_id' => $p->client_id, 'project_id' => $p->id, 'invoice_date' => today()->toDateString(), 'due_date' => today()->toDateString(), 'tax_rate' => 0, 'items' => [['description' => 'By hand', 'quantity' => 1, 'unit_price' => 100000]]])->assertCreated();
        $this->postJson("$url/$second/invoice", $dates)->assertStatus(422); // 200,000 + 100,000 + 300,000 is over the contract
    }

    public function test_payments_from_a_quotation_share_its_limit(): void
    {
        $by = $this->as('operations');
        $client = $this->client();
        $q = Quotation::create(['client_id' => $client->id, 'service_category_id' => ServiceCategory::value('id'), 'title' => 'New barbershop', 'subtotal' => 100000, 'tax_rate' => 16, 'tax' => 16000, 'total' => 116000, 'valid_until' => today()->addMonth(), 'status' => 'accepted']);
        $this->postJson("/api/quotations/{$q->id}/engagement")->assertOk();
        $this->postJson("/api/engagements/{$q->refresh()->engagement_id}/convert", ['name' => 'Barbershop', 'manager_id' => $by->id, 'budget' => 1, 'priority' => 'high', 'start_date' => today()->toDateString(), 'due_date' => today()->toDateString()])->assertCreated();
        $p = Project::sole();
        $url = "/api/projects/{$p->id}/setup/payments";
        $this->postJson($url, ['name' => 'Deposit', 'amount' => 60000, 'milestone_id' => null])->assertOk();
        $dates = ['invoice_date' => today()->toDateString(), 'due_date' => today()->toDateString()];
        $this->as('finance');
        $this->postJson("/api/quotations/{$q->id}/invoice", $dates + ['percent' => 50])->assertOk();
        $pay = ProjectPayment::value('id');
        $this->postJson("$url/$pay/invoice", $dates + ['tax_rate' => 0])->assertStatus(422);
        ProjectPayment::sole()->update(['amount' => 50000]);
        $this->postJson("$url/$pay/invoice", $dates + ['tax_rate' => 0])->assertOk();
        $this->assertSame([100000.0, 16000.0, 2], [(float) Invoice::sum('subtotal'), (float) Invoice::sum('tax'), Invoice::where('quotation_id', $q->id)->count()]);
    }

    public function test_consultants_see_their_stages_but_not_prices_or_links(): void
    {
        $this->as('operations');
        $p = $this->project();
        $s = $this->stage($p, 'Design');
        $this->link($p);
        $c = $this->activeConsultant();
        $this->actingAs($c->user);
        $this->getJson("/api/projects/{$p->id}/setup")->assertNotFound();
        $this->assign($p, $c);
        $r = $this->getJson("/api/projects/{$p->id}/setup")->assertOk()->assertJsonCount(1, 'stages');
        foreach (['payments', 'links', 'contacts', 'contract_value', 'quotation'] as $key) {
            $r->assertJsonMissingPath($key);
        }
        $url = "/api/projects/{$p->id}/setup";
        $cost = ['milestone_id' => $s, 'description' => 'Paint', 'amount' => 5000, 'spent_on' => today()->toDateString()];
        $id = $this->postJson("$url/costs", $cost)->assertOk()->json('costs.0.id');
        foreach (['plan', 'decisions', 'links', 'payments'] as $path) {
            $this->postJson("$url/$path", [])->assertForbidden();
        }
        $this->deleteJson("$url/costs/$id")->assertOk()->assertJsonCount(0, 'costs');
        $this->as('operations');
        $id = $this->postJson("$url/costs", $cost)->json('costs.0.id');
        $this->actingAs($c->user)->deleteJson("$url/costs/$id")->assertForbidden();
    }

    public function test_late_stages_and_answers_are_reported_once(): void
    {
        $boss = $this->as('operations');
        $p = $this->project(null, ['manager_id' => $boss->id]);
        $this->stage($p, 'Design', ['due_date' => today()->addDays(2)->toDateString()]);
        $this->postJson("/api/projects/{$p->id}/setup/decisions", ['title' => 'Colour', 'answer_by' => today()->addDays(2)->toDateString()])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->travel(2)->days();
        $this->assertSame(0, app(Setup::class)->remind());
        $this->travel(1)->days();
        $this->assertSame(2, app(Setup::class)->remind());
        $this->assertSame(0, app(Setup::class)->remind());
        $this->assertSame(2, DB::table('alerts')->where('user_id', $boss->id)->count());
        $p->milestones()->sole()->update(['due_date' => today()->addDays(5)]);
        $this->travel(6)->days();
        $this->assertSame(1, app(Setup::class)->remind());
    }

    public function test_an_erased_owner_loses_the_link(): void
    {
        $this->as('operations');
        $p = $this->project();
        $owner = $this->owner($p);
        $owner->update(['is_primary' => false]);
        $token = $this->link($p, $owner);
        $this->postJson("/api/projects/{$p->id}/setup/decisions", ['title' => 'Colour'])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson("/api/public/projects/$token/decisions/".ProjectDecision::value('id'), ['answer' => 'changes_requested', 'note' => 'My brother will pay'])->assertOk();
        $data = app(PersonalData::class);
        $this->assertStringContainsString('My brother will pay', json_encode($data->export($owner)));
        $data->erase($owner, 'Asked');
        $this->getJson("/api/public/projects/$token")->assertNotFound();
        $this->assertNull(ProjectDecision::sole()->answer_note);
        $this->assertStringNotContainsString('Baraka Otieno', ActivityLog::all()->toJson());
    }
}
