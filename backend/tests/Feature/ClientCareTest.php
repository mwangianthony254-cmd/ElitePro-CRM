<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientFollowup;
use App\Models\Consultant;
use App\Models\Earning;
use App\Models\Engagement;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\LoyaltyBenefit;
use App\Models\LoyaltyEntry;
use App\Models\LoyaltySetting;
use App\Models\ReferralReward;
use App\Models\Referrer;
use App\Models\ServiceCategory;
use App\Models\SupportPackage;
use App\Services\ClientCare;
use App\Services\PersonalData;
use App\Support\Kenya;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClientCareTest extends TestCase
{
    private function referrer(array $who = []): int
    {
        return $this->postJson('/api/referrers', $who + ['type' => 'professional', 'name' => 'Njeri the stylist', 'phone' => '0722 000 111'])->assertCreated()->json('id');
    }

    private function lead(array $extra = []): Lead
    {
        return Lead::create($extra + ['business_name' => 'New Look Salon', 'contact_name' => 'Owner', 'phone' => '0733 444 555', 'source' => 'phone']);
    }

    /** A won referral worth 100,000 before VAT, invoiced with 16% VAT. */
    private function won(Lead $lead, float $value = 100000): Invoice
    {
        $client = Client::create(['name' => $lead->business_name, 'category' => 'salon', 'status' => 'onboarding']);
        Engagement::create(['client_id' => $client->id, 'lead_id' => $lead->id, 'service_category_id' => ServiceCategory::value('id'), 'title' => 'Setup', 'contract_value' => $value, 'status' => 'approved']);
        $lead->update(['stage' => 'won', 'client_id' => $client->id, 'closed_at' => now()]);

        return Invoice::create(['client_id' => $client->id, 'invoice_date' => today(), 'due_date' => today(), 'subtotal' => $value, 'tax' => $value * .16, 'total' => $value * 1.16]);
    }

    private function pay(Invoice $i, float $amount, string $ref)
    {
        $this->actingAs($this->user('finance'));

        return $this->postJson("/api/invoices/{$i->id}/payments", ['amount' => $amount, 'method' => 'mpesa', 'reference' => $ref, 'paid_on' => today()->toDateString()]);
    }

    private function stageOf(Lead $l): string
    {
        return $this->getJson('/api/referrals?search='.$l->refresh()->code)->assertOk()->json('data.0.reward_stage');
    }

    public function test_a_reward_follows_the_clients_money(): void
    {
        $this->as('business_development');
        $id = $this->referrer(['rate' => 40]); // only management sets a rate, so this is ignored
        $lead = $this->lead();
        $this->postJson("/api/leads/{$lead->id}/referrer", ['referrer_id' => $id])->assertOk();
        $this->postJson("/api/leads/{$lead->id}/referrer", ['referrer_id' => $id])->assertStatus(422);
        $this->assertSame([5.0, 'referral'], [$lead->refresh()->referral_rate, $lead->source]);
        LoyaltySetting::current()->update(['referral_rate' => 9]); // agreed rates do not move
        $this->assertSame('open', $this->stageOf($lead));
        $invoice = $this->won($lead);
        $this->assertSame('waiting', $this->stageOf($lead));
        $this->pay($invoice, 60000, 'A1')->assertOk();
        $this->assertSame('waiting', $this->stageOf($lead));
        $boss = $this->user('management');
        $this->actingAs($boss)->postJson("/api/referrals/{$lead->id}/decide", ['decision' => 'approved'])->assertStatus(422);
        $this->pay($invoice, 56000, 'A2')->assertOk();
        $this->assertSame('ready', $this->stageOf($lead));
        $this->assertSame(1, DB::table('alerts')->where('user_id', $boss->id)->count());

        $this->postJson("/api/referrals/{$lead->id}/decide", ['decision' => 'approved'])->assertForbidden();
        $this->actingAs($boss)->postJson("/api/referrals/{$lead->id}/decide", ['decision' => 'approved'])->assertOk()->assertJsonPath('amount', 5000)->assertJsonPath('reward_stage', 'approved');
        $this->postJson("/api/referrals/{$lead->id}/decide", ['decision' => 'refused', 'note' => 'x'])->assertStatus(422);
        $this->getJson('/api/referrals/summary')->assertJsonPath('owed', 5000);
        $this->as('finance');
        $this->postJson("/api/referrals/{$lead->id}/pay", ['paid_on' => today()->toDateString(), 'method' => 'mpesa'])->assertStatus(422);
        $this->postJson("/api/referrals/{$lead->id}/pay", ['paid_on' => today()->toDateString(), 'method' => 'mpesa', 'reference' => 'RW1'])->assertOk()->assertJsonPath('reward_stage', 'paid');
        $this->postJson("/api/referrals/{$lead->id}/pay", ['paid_on' => today()->toDateString(), 'method' => 'mpesa', 'reference' => 'RW2'])->assertStatus(422);
        $x = Expense::where('category', 'referral')->sole();
        $this->assertSame([5000.0, 'approved', $lead->client_id], [$x->amount, $x->status, $x->client_id]);
        $this->getJson('/api/referrals/summary')->assertJsonPath('owed', 0)->assertJsonPath('paid', 5000);
    }

    public function test_who_can_count_as_a_referral(): void
    {
        $boss = $this->as('management');
        $id = $this->referrer(['rate' => 10]);
        $try = fn (Lead $l, int $r) => $this->postJson("/api/leads/{$l->id}/referrer", ['referrer_id' => $r])->assertStatus(422)->json('errors.referrer_id.0');
        $this->assertSame('People cannot refer themselves.', $try($this->lead(['phone' => '+254722000111']), $id));

        $client = $this->client();
        $client->contacts()->create(['name' => 'Amina', 'phone' => '0799123456', 'is_primary' => true]);
        $this->assertSame('This business is already a client.', $try($this->lead(['phone' => '254799123456']), $id));
        $own = $this->referrer(['type' => 'client', 'client_id' => $client->id]);
        $this->assertSame('People cannot refer themselves.', $try($this->lead(['phone' => '0799 123 456']), $own));
        $this->postJson('/api/referrers', ['type' => 'client', 'client_id' => $client->id])->assertStatus(422);

        $this->lead(['phone' => '0755000000']);
        $this->assertSame('This business had already contacted us before.', $try($this->lead(['phone' => '0755000000']), $id));
        $this->assertStringContainsString('closed', $try($this->lead(['phone' => '0755000001', 'stage' => 'lost']), $id));

        // The person who recorded it cannot also approve it.
        $lead = $this->lead(['phone' => '0755000002']);
        $this->postJson("/api/leads/{$lead->id}/referrer", ['referrer_id' => $id])->assertOk();
        $this->pay($this->won($lead), 116000, 'B1')->assertOk();
        $this->actingAs($boss)->postJson("/api/referrals/{$lead->id}/decide", ['decision' => 'approved'])->assertStatus(422);
        $this->actingAs($this->user('management'))->postJson("/api/referrals/{$lead->id}/decide", ['decision' => 'approved'])->assertOk()->assertJsonPath('amount', 10000);
    }

    public function test_consultants_and_staff_are_rewarded_through_their_earnings(): void
    {
        $c = $this->activeConsultant();
        $this->as('business_development');
        $this->postJson('/api/referrers', ['type' => 'staff', 'user_id' => $c->user_id])->assertStatus(422);
        $id = $this->referrer(['type' => 'consultant', 'consultant_id' => $c->id]);
        $lead = $this->lead();
        $this->postJson("/api/leads/{$lead->id}/referrer", ['referrer_id' => $id])->assertOk();
        $this->pay($this->won($lead), 116000, 'C1')->assertOk();
        $this->as('management');
        $this->postJson("/api/referrals/{$lead->id}/decide", ['decision' => 'approved'])->assertOk();
        $e = Earning::where('consultant_id', $c->id)->sole();
        $this->assertSame([5000.0, 'referral', 'approved', true], [$e->amount, $e->kind, $e->status, $e->taxable]);
        $this->as('finance');
        $this->postJson("/api/referrals/{$lead->id}/pay", ['paid_on' => today()->toDateString(), 'method' => 'cash'])->assertStatus(422);
        $e->update(['status' => 'paid']);
        $this->assertSame('paid', $this->stageOf($lead));
        $this->assertSame(0, Expense::count());
        $this->actingAs($c->user()->first())->getJson('/api/referrals')->assertForbidden();
    }

    public function test_a_referral_link_counts_new_businesses_only(): void
    {
        $this->as('management');
        $code = Referrer::findOrFail($this->referrer())->code;
        $this->app['auth']->forgetGuards();
        $form = ['business_name' => 'Fresh Cuts', 'category' => 'barbershop', 'county' => Kenya::COUNTIES[0], 'town' => 'Town', 'contact_name' => 'Musa', 'phone' => '0711222333', 'source' => 'referral', 'wants_contact' => true, 'notice_read' => true, 'ref' => strtolower($code)];
        $body = $this->postJson('/api/public/business', $form)->assertCreated()->getContent();
        $this->assertStringNotContainsString('Njeri', $body);
        $this->assertNotNull(Lead::sole()->referrer_id);
        $this->postJson('/api/public/business', $form)->assertCreated(); // the same business again
        $second = Lead::latest('id')->first();
        $this->assertNull($second->referrer_id);
        $this->assertStringContainsString('already contacted us', $second->interactions()->sole()->body);
        $this->postJson('/api/public/business', ['ref' => 'WRONG', 'phone' => '0711222334'] + $form)->assertCreated();
    }

    public function test_points_come_from_payments_and_never_go_below_zero(): void
    {
        $this->as('business_development');
        $invoice = $this->won($this->lead());
        $client = $invoice->client_id;
        $this->pay($invoice, 16000, 'D1')->assertOk();
        $this->assertSame(0, LoyaltyEntry::count()); // the programme starts turned off
        $this->putJson('/api/loyalty/settings', [])->assertForbidden();
        $this->as('management');
        $this->putJson('/api/loyalty/settings', ['points_on' => true, 'kes_per_point' => 1000, 'referral_rate' => 5, 'quiet_days' => 90])->assertOk();
        $this->postJson('/api/loyalty/benefits', ['name' => 'Free consultation', 'kind' => 'consultation', 'points' => 40])->assertOk();
        $this->pay($invoice, 58000, 'D2')->assertOk(); // 50,000 without VAT
        $this->as('operations');
        $benefit = LoyaltyBenefit::sole()->id;
        $this->getJson("/api/clients/$client/retention")->assertOk()->assertJsonPath('balance', 50);
        $this->postJson("/api/clients/$client/points", ['points' => 500, 'reason' => 'x'])->assertForbidden();
        $this->postJson("/api/clients/$client/redeem", ['benefit_id' => $benefit])->assertOk()->assertJsonPath('balance', 10);
        $this->postJson("/api/clients/$client/redeem", ['benefit_id' => $benefit])->assertStatus(422);
        $this->as('management');
        $this->postJson("/api/clients/$client/points", ['points' => -11, 'reason' => 'Mistake'])->assertStatus(422);
        $this->postJson("/api/clients/$client/points", ['points' => 5, 'reason' => 'Goodwill'])->assertOk()->assertJsonPath('balance', 15);
    }

    public function test_clients_who_need_attention_are_found_and_followed_up(): void
    {
        $me = $this->as('operations');
        $quiet = Client::create(['name' => 'Quiet Spa', 'category' => 'spa', 'status' => 'active', 'client_since' => today()->subDays(200)]);
        $busy = Client::create(['name' => 'Busy Salon', 'category' => 'salon', 'status' => 'active', 'client_since' => today()->subDays(200)]);
        $this->project($busy);
        $ending = Client::create(['name' => 'Ending Salon', 'category' => 'salon', 'status' => 'active', 'client_since' => today()->subDays(200), 'account_manager_id' => $me->id]);
        SupportPackage::create(['client_id' => $ending->id, 'name' => 'Monthly support', 'starts_on' => today()->subDays(60), 'ends_on' => today()->addDays(10)]);
        Client::create(['name' => 'Only mapped', 'category' => 'spa', 'status' => 'prospect']);
        $found = collect($this->getJson('/api/retention/attention')->assertOk()->json())->map(fn ($x) => $x['client']['name'].' '.$x['reason'])->all();
        $this->assertSame(['Ending Salon renewal', 'Quiet Spa quiet'], $found);

        $care = app(ClientCare::class);
        $this->actingAs($this->user('management'));
        $this->assertSame([1, 0], [$care->remind(), $care->remind()]);
        $f = ClientFollowup::sole();
        $this->assertSame([$ending->id, 'renewal', $me->id], [$f->client_id, $f->reason, $f->assigned_to]);
        $this->assertSame(1, DB::table('alerts')->where('user_id', $me->id)->count());
        $this->actingAs($me)->getJson('/api/alerts')->assertJsonPath('data.0.link', "/retention?tab=followups&open={$f->id}");
        $done = ['outcome' => 'interested', 'type' => 'call', 'result' => 'Wants six more months', 'again_on' => today()->addWeek()->toDateString()];
        $this->postJson("/api/retention/followups/{$f->id}/finish", $done)->assertOk();
        $this->postJson("/api/retention/followups/{$f->id}/finish", $done)->assertStatus(422);
        $this->assertSame('Wants six more months', $ending->interactions()->sole()->body);
        $this->getJson('/api/retention/followups')->assertJsonPath('total', 1);
        $this->getJson('/api/retention/attention')->assertJsonCount(1);
        $this->assertSame(0, $care->remind()); // the new one is due next week

        // A renewed package is not chased.
        SupportPackage::create(['client_id' => $ending->id, 'name' => 'Next', 'starts_on' => today()->addDays(11), 'ends_on' => today()->addDays(200)]);
        $this->travel(40)->days();
        $this->assertNotContains($ending->id, $care->attention()->pluck('client_id'));
    }

    public function test_services_that_similar_businesses_took_are_suggested(): void
    {
        $this->as('operations');
        [$a, $b] = ServiceCategory::orderBy('id')->limit(2)->pluck('id')->all();
        foreach (['One', 'Two'] as $name) {
            foreach ([$a, $b] as $s) {
                Engagement::create(['client_id' => ($c = Client::firstOrCreate(['name' => $name], ['category' => 'spa', 'status' => 'active']))->id, 'service_category_id' => $s, 'title' => 'Work', 'contract_value' => 1, 'status' => 'approved']);
            }
        }
        $c = Client::create(['name' => 'Three', 'category' => 'spa', 'status' => 'active']);
        $c->services()->sync([$a]);
        $this->getJson("/api/clients/{$c->id}/retention")->assertJsonCount(1, 'recommended')->assertJsonPath('recommended.0.id', $b)->assertJsonPath('recommended.0.clients', 2);
    }

    public function test_a_referrer_can_be_erased_once_paid(): void
    {
        $this->as('business_development');
        $r = Referrer::findOrFail($this->referrer());
        $lead = $this->lead();
        $this->postJson("/api/leads/{$lead->id}/referrer", ['referrer_id' => $r->id])->assertOk();
        $people = app(PersonalData::class);
        $this->assertSame(['referrer'], array_column($people->search('njeri'), 'type'));
        $w = ReferralReward::create(['lead_id' => $lead->id, 'referrer_id' => $r->id, 'value' => 1, 'rate' => 5, 'amount' => 1, 'status' => 'approved']);
        $this->assertStringContainsString('still owed', $people->blocker($r));
        $w->update(['status' => 'paid']);
        $this->assertContains('Referrals', array_column($people->export($r), 'title'));
        $people->erase($r, 'Asked for it');
        $this->assertSame([PersonalData::ERASED, null, false], [$r->refresh()->name, $r->phone, $r->active]);
        $this->assertFalse(DB::table('activity_logs')->where('description', 'like', '%Njeri%')->exists());
    }
}
