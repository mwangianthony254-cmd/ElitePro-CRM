<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\Engagement;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Quotation;
use App\Models\ServiceCategory;
use App\Models\User;
use App\Notifications\QuotationMail;
use App\Services\PersonalData;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class QuotationTest extends TestCase
{
    private function body(array $extra = []): array
    {
        return $extra + ['service_category_id' => ServiceCategory::value('id'), 'title' => 'Staff training', 'scope' => 'Two days on site.', 'terms' => 'Paid by bank.', 'valid_until' => today()->addDays(14)->toDateString(),
            'tax_rate' => 16, 'discount' => 10000, 'deposit_percent' => 50, 'items' => [['description' => 'Training day', 'quantity' => 2, 'unit_price' => 50000], ['description' => 'Handbook', 'quantity' => 10, 'unit_price' => 1000]]];
    }

    private function lead(array $extra = []): Lead
    {
        return Lead::create($extra + ['business_name' => 'Glow Bar', 'contact_name' => 'Njeri Kamau', 'email' => 'njeri@glow.test', 'phone' => '+254711000001', 'source' => 'referral', 'stage' => 'contacted']);
    }

    private function make(array $extra): Quotation
    {
        return Quotation::findOrFail($this->postJson('/api/quotations', $this->body($extra))->assertCreated()->json('id'));
    }

    /** Prepared by one person, approved by another and sent. Leaves the first person signed in. */
    private function sent(array $extra, ?User $by = null): Quotation
    {
        $by ??= $this->user('business_development');
        $this->actingAs($by);
        $q = $this->make($extra);
        $this->postJson("/api/quotations/{$q->id}/submit")->assertOk();
        $this->as('management');
        $this->postJson("/api/quotations/{$q->id}/decide", ['decision' => 'approved'])->assertOk();
        $this->actingAs($by);
        $this->postJson("/api/quotations/{$q->id}/send", ['email' => false])->assertOk();

        return $q->refresh();
    }

    private function forClient(): array
    {
        $client = $this->client();
        $contact = $client->contacts()->create(['name' => 'Amina Yusuf', 'email' => 'amina@test.test', 'is_primary' => true]);

        return [$client, ['client_id' => $client->id, 'client_contact_id' => $contact->id]];
    }

    public function test_prices_are_worked_out_by_the_server_and_need_someone_else_to_approve(): void
    {
        $lead = $this->lead();
        $boss = $this->user('management');
        $this->as('management');
        $q = $this->make(['lead_id' => $lead->id, 'total' => 1]);
        $this->assertSame([110000.0, 16000.0, 116000.0, 100000.0], [$q->subtotal, $q->tax, $q->total, $q->net()]);
        $this->assertSame('proposal_prepared', $lead->refresh()->stage);

        $this->postJson("/api/quotations/{$q->id}/send", ['email' => false])->assertStatus(422);
        $this->postJson("/api/quotations/{$q->id}/submit")->assertOk()->assertJsonMissing(['decide']);
        $this->assertSame(1, DB::table('alerts')->where('user_id', $boss->id)->count());
        $this->postJson("/api/quotations/{$q->id}/decide", ['decision' => 'approved'])->assertStatus(422);

        $this->actingAs($boss);
        $this->postJson("/api/quotations/{$q->id}/decide", ['decision' => 'returned'])->assertJsonValidationErrors('note');
        $this->postJson("/api/quotations/{$q->id}/decide", ['decision' => 'approved'])->assertOk()->assertJsonPath('status', 'approved');

        // Whoever changes an approved price needs a new approval from somebody else.
        $this->putJson("/api/quotations/{$q->id}", $this->body(['discount' => 50000]))->assertOk()->assertJsonPath('status', 'draft')->assertJsonPath('decided_by', null);
        $this->postJson("/api/quotations/{$q->id}/submit")->assertOk();
        $this->postJson("/api/quotations/{$q->id}/decide", ['decision' => 'approved'])->assertStatus(422);
    }

    public function test_input_is_checked(): void
    {
        [$client, $for] = $this->forClient();
        [, $other] = [$this->client('Other'), $this->client('Third')->contacts()->create(['name' => 'Someone Else'])];
        $this->as('business_development');
        $post = fn (array $extra) => $this->postJson('/api/quotations', $this->body($extra));
        $post([])->assertJsonValidationErrors('client_id');
        $post($for + ['lead_id' => $this->lead()->id])->assertJsonValidationErrors('client_id');
        $post(['client_id' => $client->id])->assertJsonValidationErrors('client_contact_id');
        $post(['client_id' => $client->id, 'client_contact_id' => $other->id])->assertJsonValidationErrors('client_contact_id');
        $post(['lead_id' => $this->lead(['stage' => 'lost'])->id])->assertJsonValidationErrors('lead_id');
        $post($for + ['discount' => 110000])->assertJsonValidationErrors('discount');
        $post($for + ['valid_until' => today()->subDay()->toDateString()])->assertJsonValidationErrors('valid_until');
        $post($for + ['items' => []])->assertJsonValidationErrors('items');
    }

    public function test_only_the_right_roles_can_use_quotations(): void
    {
        [, $for] = $this->forClient();
        $q = $this->sent($for);
        $this->as('consultant');
        $this->getJson('/api/quotations')->assertForbidden();
        $this->getJson("/api/quotations/{$q->id}/pdf")->assertForbidden();
        $this->as('finance');
        $this->getJson("/api/quotations/{$q->id}")->assertOk()->assertJsonPath('url', null)->assertJsonPath('actions', []);
        $this->postJson('/api/quotations', $this->body($for))->assertForbidden();
        $this->postJson("/api/quotations/{$q->id}/withdraw", ['reason' => 'x'])->assertForbidden();
        $this->as('business_development');
        $this->postJson("/api/quotations/{$q->id}/decide", ['decision' => 'approved'])->assertForbidden();
        $this->getJson('/api/quotations/summary')->assertOk()->assertJsonPath('waiting', 1)->assertJsonPath('waiting_value', 100000);
        $this->getJson('/api/quotations/options')->assertOk()->assertJsonPath('terms', 'Paid by bank.');
        foreach (['', '?status=sent', '?search=Test Salon', '?client_id='.$for['client_id']] as $filter) {
            $this->getJson("/api/quotations$filter")->assertOk()->assertJsonPath('total', 1);
        }
        $this->getJson('/api/quotations?status=expired')->assertJsonPath('total', 0);
    }

    public function test_a_client_reads_and_accepts_by_private_link(): void
    {
        Notification::fake();
        $lead = $this->lead();
        $by = $this->user('business_development');
        $q = $this->sent(['lead_id' => $lead->id], $by);
        $this->assertSame('proposal_sent', $lead->refresh()->stage);
        $token = $q->token;
        $this->postJson("/api/quotations/{$q->id}/send", ['email' => true])->assertOk();
        $this->app->terminate();
        Notification::assertSentTo(new AnonymousNotifiable, QuotationMail::class, fn ($m, $c, $to) => $to->routes['mail'] === 'njeri@glow.test' && str_contains($m->toMail($to)->actionUrl, "/q/$token"));
        $this->assertSame($token, $q->refresh()->token);
        $this->assertStringNotContainsString($token, ActivityLog::all()->toJson());

        $url = "/api/public/quotations/$token";
        $this->getJson($url)->assertOk();
        $this->postJson("$url/answer", ['answer' => 'accepted', 'name' => 'Njeri Kamau', 'agree' => true])->assertJsonValidationErrors('form'); // staff cannot answer as the client
        $this->assertSame(['sent', null], [$q->refresh()->status, $q->opened_at]);
        auth()->forgetGuards();
        $this->getJson('/api/public/quotations/'.str_repeat('a', 43))->assertNotFound();
        $page = $this->getJson($url)->assertOk()->assertJsonPath('total', 116000)->assertJsonPath('deposit', 58000)->assertJsonPath('can_answer', true);
        foreach (['token', 'decision_note', 'prepared_by', 'id'] as $private) {
            $page->assertJsonMissingPath($private);
        }
        $this->assertNotNull($q->refresh()->opened_at);
        $this->get("$url/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->postJson("$url/answer", ['answer' => 'accepted'])->assertJsonValidationErrors(['name', 'agree']);
        $this->postJson("$url/answer", ['answer' => 'changes_requested'])->assertJsonValidationErrors('note');
        $this->postJson("$url/answer", ['answer' => 'changes_requested', 'note' => 'Can we start in March?'])->assertOk()->assertJsonPath('can_answer', true);
        $this->assertSame('negotiation', $lead->refresh()->stage);
        $this->postJson("$url/answer", ['answer' => 'accepted', 'name' => 'Njeri Kamau', 'agree' => true])->assertOk()->assertJsonPath('stage', 'accepted')->assertJsonPath('can_answer', false);
        $this->postJson("$url/answer", ['answer' => 'declined', 'note' => 'Changed my mind'])->assertStatus(422);
        $this->assertSame('accepted', $q->refresh()->status);
        $this->assertSame(['link', null], [$q->answer_channel, $q->answer_recorded_by]);
        $this->assertGreaterThan(0, DB::table('alerts')->where('user_id', $by->id)->count());
        $this->travel(120)->days();
        $this->getJson($url)->assertNotFound();
    }

    public function test_an_expired_or_replaced_offer_cannot_be_accepted(): void
    {
        [, $for] = $this->forClient();
        $by = $this->user('business_development');
        $q = $this->sent($for, $by);
        $answer = ['answer' => 'accepted', 'name' => 'Amina Yusuf', 'agree' => true];
        $this->travelTo($q->valid_until->copy()->setTime(20, 0));
        $this->getJson("/api/public/quotations/{$q->token}")->assertJsonPath('can_answer', true); // the last day still counts
        $this->artisan('sak:quotations-due')->expectsOutput('1 reminders');
        $this->artisan('sak:quotations-due')->expectsOutput('0 reminders');
        $this->travelTo($q->valid_until->copy()->addDay()->setTime(9, 0));
        $this->getJson("/api/public/quotations/{$q->token}")->assertJsonPath('stage', 'expired')->assertJsonPath('can_answer', false);
        auth()->forgetGuards();
        $this->postJson("/api/public/quotations/{$q->token}/answer", $answer)->assertStatus(422);
        $this->actingAs($by)->postJson("/api/quotations/{$q->id}/answer", ['answer' => 'accepted', 'channel' => 'phone', 'name' => 'Amina'])->assertStatus(422);

        $new = $this->postJson("/api/quotations/{$q->id}/revise")->assertCreated()->assertJsonPath('code', $q->code.'-V2')->assertJsonPath('status', 'draft')->assertJsonPath('total', 116000)->assertJsonCount(2, 'items');
        $this->postJson("/api/quotations/{$q->id}/revise")->assertStatus(422);
        $this->getJson("/api/public/quotations/{$q->token}")->assertJsonPath('stage', 'replaced')->assertJsonMissingPath('total');
        $this->get("/api/public/quotations/{$q->token}/pdf")->assertNotFound();
        $this->getJson("/api/quotations/{$q->id}")->assertJsonPath('replaced_by.id', $new->json('id'))->assertJsonPath('url', null);
    }

    public function test_an_accepted_quotation_becomes_an_engagement_and_invoices_that_add_up(): void
    {
        [$client, $for] = $this->forClient();
        // 3 x 33,333.33 leaves odd cents to share out.
        $q = $this->sent($for + ['discount' => 0, 'items' => [['description' => 'Day', 'quantity' => 3, 'unit_price' => 33333.33]]]);
        $this->postJson("/api/quotations/{$q->id}/answer", ['answer' => 'accepted', 'channel' => 'signed_form', 'name' => 'Amina Yusuf'])->assertOk();
        $this->assertNotNull($client->onboardingSteps()->where('key', 'proposal')->value('completed_at'));
        $this->postJson("/api/quotations/{$q->id}/engagement")->assertOk();
        $this->postJson("/api/quotations/{$q->id}/engagement")->assertStatus(422);
        $e = Engagement::sole();
        $this->assertSame(['approved', 99999.99, $q->decided_by], [$e->status, $e->contract_value, $e->decided_by]);
        $this->postJson("/api/quotations/{$q->id}/withdraw", ['reason' => 'No'])->assertStatus(422);

        $dates = ['invoice_date' => today()->toDateString(), 'due_date' => today()->addWeek()->toDateString()];
        $this->postJson("/api/quotations/{$q->id}/invoice", $dates + ['percent' => 50])->assertForbidden();
        $this->as('management');
        $this->postJson("/api/engagements/{$e->id}/convert", ['name' => 'Training', 'manager_id' => auth()->id(), 'budget' => 50000, 'priority' => 'medium', 'start_date' => today()->toDateString(), 'due_date' => today()->addMonth()->toDateString()])->assertSuccessful();
        $this->as('finance');
        $this->postJson("/api/quotations/{$q->id}/invoice", $dates + ['percent' => 33.33])->assertOk();
        $this->postJson("/api/quotations/{$q->id}/invoice", $dates + ['percent' => 80])->assertJsonValidationErrors('percent');
        $this->postJson("/api/quotations/{$q->id}/invoice", $dates + ['percent' => 66.67])->assertOk()->assertJsonPath('remaining', 0);
        $this->assertSame([99999.99, 16000.0, 115999.99], [round((float) Invoice::sum('subtotal'), 2), round((float) Invoice::sum('tax'), 2), round((float) Invoice::sum('total'), 2)]);
        $this->assertSame($e->refresh()->project->id, Invoice::latest('id')->first()->project_id);
        $this->postJson("/api/quotations/{$q->id}/invoice", $dates + ['percent' => 1])->assertStatus(422);

        // A voided invoice can be raised again.
        $this->postJson('/api/invoices/'.Invoice::latest('id')->value('id').'/void', ['reason' => 'Mistake'])->assertSuccessful();
        $this->postJson("/api/quotations/{$q->id}/invoice", $dates + ['percent' => 66.67])->assertOk()->assertJsonPath('remaining', 0);
    }

    public function test_one_invoice_for_everything_lists_the_items(): void
    {
        [, $for] = $this->forClient();
        $q = $this->sent($for);
        $this->postJson("/api/quotations/{$q->id}/answer", ['answer' => 'accepted', 'channel' => 'phone', 'name' => 'Amina'])->assertOk();
        $this->as('finance');
        $this->postJson("/api/quotations/{$q->id}/invoice", ['percent' => 100, 'invoice_date' => today()->toDateString(), 'due_date' => today()->toDateString()])->assertOk();
        $i = Invoice::with('items')->sole();
        $this->assertSame([116000.0, 3, -10000.0], [(float) $i->total, $i->items->count(), (float) $i->items->last()->amount]);
        $this->assertEquals($i->subtotal, $i->items->sum('amount'));
        $this->getJson("/api/invoices/{$i->id}")->assertJsonPath('quotation.code', $q->code);
    }

    public function test_converting_the_enquiry_moves_its_quotation_to_the_client(): void
    {
        $lead = $this->lead();
        $q = $this->sent(['lead_id' => $lead->id]);
        $this->postJson("/api/quotations/{$q->id}/answer", ['answer' => 'accepted', 'channel' => 'phone', 'name' => 'Njeri'])->assertOk()->assertJsonMissing(['engagement']);
        $this->postJson("/api/leads/{$lead->id}/convert", ['category' => 'salon'])->assertSuccessful();
        $client = Client::sole();
        $this->assertSame([$client->id, 'Njeri Kamau'], [$q->refresh()->client_id, $q->contact->name]);
        $this->assertNotNull($client->onboardingSteps()->where('key', 'proposal')->value('completed_at'));
        $this->getJson("/api/clients/{$client->id}")->assertJsonPath('quotations.0.code', $q->code);
        $this->assertStringNotContainsString($q->token, $this->getJson("/api/leads/{$lead->id}")->assertJsonPath('quotations.0.code', $q->code)->content());
        $this->postJson("/api/quotations/{$q->id}/engagement")->assertOk()->assertJsonPath('engagement.status', 'approved');
    }

    public function test_personal_details_are_exported_and_erased(): void
    {
        $lead = $this->lead();
        $q = $this->sent(['lead_id' => $lead->id]);
        $token = $q->token;
        auth()->forgetGuards();
        $this->postJson("/api/public/quotations/$token/answer", ['answer' => 'changes_requested', 'note' => 'Call me on my private line'])->assertOk();
        $data = app(PersonalData::class);
        $this->assertStringContainsString('Call me on my private line', json_encode($data->export($lead)));
        $data->erase($lead, 'Asked');
        $q->refresh();
        $this->assertSame(['withdrawn', null, null, null], [$q->status, $q->token, $q->answered_by, $q->answer_note]);
        $this->getJson("/api/public/quotations/$token")->assertNotFound();
        $this->assertStringNotContainsString('Njeri Kamau', ActivityLog::all()->toJson());
    }
}
