<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\Consultant;
use App\Models\Earning;
use App\Models\Invoice;
use App\Models\PayAgreement;
use App\Models\Payout;
use App\Models\TaxCategory;
use App\Models\User;
use App\Models\Visit;
use App\Services\Pay;
use App\Services\PersonalData;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PayTest extends TestCase
{
    private User $finance;

    private User $director;

    private User $ops;

    private Client $salon;

    private Consultant $consultant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 6, 16)->setTime(9, 0)); // a Tuesday
        $this->finance = $this->user('finance');
        $this->director = $this->user('management');
        $this->ops = $this->user('operations');
        $this->salon = $this->client('Gigiri Salon');
        $this->consultant = $this->activeConsultant();
        TaxCategory::query()->update(['confirmed_at' => now()]);
        $this->consultant->update(['kra_pin' => 'A123456789Z', 'tax_category_id' => TaxCategory::orderBy('id')->value('id'), 'pay_method' => 'mpesa', 'pay_account' => '0712345678']);
    }

    private function agreement(array $extra = []): PayAgreement
    {
        return PayAgreement::create($extra + ['consultant_id' => $this->consultant->id, 'kind' => 'delivery', 'rate' => 30, 'starts_on' => '2026-01-01', 'status' => 'approved']);
    }

    private function earning(float $amount, array $extra = []): Earning
    {
        return Earning::create($extra + ['consultant_id' => $this->consultant->id, 'kind' => 'performance', 'description' => 'Work', 'amount' => $amount, 'earned_on' => now()->toDateString(), 'status' => 'approved'])->fresh();
    }

    private function approvedVisit(array $extra = []): Visit
    {
        return Visit::create($extra + ['client_id' => $this->salon->id, 'consultant_id' => $this->consultant->id, 'title' => 'Managers training', 'starts_at' => now()->subDay(), 'ends_at' => now()->subDay()->addHours(2),
            'report_due_at' => now(), 'mode' => 'on_site', 'status' => 'approved', 'client_decision' => 'approved', 'consultant_fee' => 10000]);
    }

    private function prepare(array $extra = [])
    {
        return $this->actingAs($this->finance)->postJson('/api/payouts', $extra + ['consultant_id' => $this->consultant->id, 'pay_on' => now()->toDateString()]);
    }

    private function pay(int $id, string $reference = 'QWE123'): void
    {
        $this->actingAs($this->director)->postJson("/api/payouts/$id/approve")->assertOk();
        $this->actingAs($this->finance)->postJson("/api/payouts/$id/record", ['paid_on' => now()->toDateString(), 'method' => 'mpesa', 'reference' => $reference])->assertOk()->assertJsonPath('status', 'paid');
    }

    /** The company's own example: work worth 100,000 at 30%, less 5% tax, is 28,500. */
    public function test_a_visit_is_planned_validated_taxed_and_paid(): void
    {
        $a = $this->agreement();
        $this->actingAs($this->ops);
        $id = $this->postJson('/api/visits', ['client_id' => $this->salon->id, 'consultant_id' => $this->consultant->id, 'title' => 'Training', 'starts_at' => now()->addDay()->format('Y-m-d H:i'), 'duration' => 120, 'mode' => 'on_site', 'work_value' => 100000])
            ->assertCreated()->assertJsonPath('consultant_fee', 30000)->assertJsonPath('pay_agreement_id', $a->id)->json('id');
        $this->assertSame(0, Earning::count());

        Visit::find($id)->update(['status' => 'approved', 'client_decision' => 'approved', 'starts_at' => now()->subDay(), 'ends_at' => now()]);
        $this->postJson("/api/visits/$id/validate")->assertOk()->assertJsonPath('earning.status', 'earned');
        $e = Earning::sole();
        $this->assertSame([30000.0, 100000.0, 30.0], [$e->amount, $e->base, $e->rate]);

        $this->prepare()->assertUnprocessable(); // finance has not approved it yet
        $this->postJson('/api/pay/earnings/decide', ['ids' => [$e->id], 'decision' => 'approve'])->assertOk();
        $this->assertSame('reconciled', Visit::find($id)->status);
        $this->postJson('/api/payouts/quote', ['consultant_id' => $this->consultant->id, 'pay_on' => now()->toDateString()])->assertOk()->assertJson(['gross' => 30000, 'tax' => 1500, 'net' => 28500]);
        $this->assertSame(0, Payout::count());
        $p = $this->prepare()->assertCreated()->assertJson(['gross' => 30000, 'tax' => 1500, 'net' => 28500, 'status' => 'prepared'])->json('id');
        $this->prepare()->assertUnprocessable(); // the same work cannot be paid twice

        $this->postJson("/api/payouts/$p/approve")->assertForbidden();
        $this->postJson("/api/payouts/$p/record", ['paid_on' => now()->toDateString(), 'method' => 'mpesa', 'reference' => 'X1'])->assertUnprocessable();
        $this->pay($p);
        $this->assertSame('paid', $e->fresh()->status);
        // Tuesday plus five working days
        $this->assertSame('2026-06-23', Payout::find($p)->tax_due_on->toDateString());
        $this->actingAs($this->consultant->user);
        $this->assertStringContainsString('You have been paid KES 28,500.00', $this->getJson('/api/alerts')->assertJsonPath('data.0.link', '/my-pay')->json('data.0.text'));
        $this->getJson('/api/my-pay')->assertOk()->assertJsonPath('summary.paid_net', 28500)->assertJsonPath('summary.outstanding', 0)->assertJsonPath('details.account_ends', '5678');
    }

    public function test_reconciling_the_visit_is_the_same_step_as_approving_the_earning(): void
    {
        $v = $this->approvedVisit(['client_decision' => 'partial']);
        $this->actingAs($this->ops)->postJson("/api/visits/{$v->id}/validate", ['approved_fee' => 6000])->assertOk();
        $this->actingAs($this->finance)->postJson("/api/visits/{$v->id}/reconcile")->assertOk()->assertJsonPath('status', 'reconciled');
        $this->assertSame(['approved', 6000.0], [Earning::sole()->status, Earning::sole()->amount]);

        $free = $this->approvedVisit(['consultant_fee' => null]);
        $this->actingAs($this->ops)->postJson("/api/visits/{$free->id}/validate")->assertOk();
        $this->actingAs($this->finance)->postJson("/api/visits/{$free->id}/reconcile")->assertOk();
        $this->assertSame(1, Earning::count());
    }

    public function test_a_typed_fee_is_kept_and_a_calculated_one_follows_the_value(): void
    {
        $this->agreement();
        $this->agreement(['rate' => 40, 'service_category_id' => $service = DB::table('service_categories')->value('id')]);
        $body = ['client_id' => $this->salon->id, 'consultant_id' => $this->consultant->id, 'title' => 'Training', 'starts_at' => now()->addDay()->format('Y-m-d H:i'), 'duration' => 60, 'mode' => 'on_site'];
        $this->actingAs($this->ops);
        $id = $this->postJson('/api/visits', $body + ['work_value' => 50000, 'service_category_id' => $service])->assertJsonPath('consultant_fee', 20000)->json('id');
        $this->putJson("/api/visits/$id", $body + ['work_value' => 60000, 'consultant_fee' => 20000])->assertOk()->assertJsonPath('consultant_fee', 18000); // general rate, new value
        $this->putJson("/api/visits/$id", $body + ['work_value' => 60000, 'consultant_fee' => 9000])->assertOk()->assertJsonPath('consultant_fee', 9000)->assertJsonPath('pay_agreement_id', null);
        $this->postJson('/api/visits/publish', ['id' => $id])->assertOk();
        $this->actingAs($this->consultant->user);
        $seen = $this->getJson("/api/visits/$id")->assertOk()->assertJsonPath('consultant_fee', 9000)->json();
        $this->assertArrayNotHasKey('work_value', $seen);
    }

    public function test_small_months_are_exempt_until_the_limit_is_passed(): void
    {
        $this->earning(20000);
        $first = $this->prepare()->assertJson(['tax' => 0, 'net' => 20000])->json('id');
        $this->earning(4000);
        $this->prepare()->assertJson(['tax' => 0, 'net' => 4000]); // exactly 24,000 in the month
        $this->earning(6000);
        $third = $this->prepare()->assertJson(['tax_base' => 30000, 'tax' => 1500, 'net' => 4500])->json('id');
        $this->earning(10000);
        $this->prepare()->assertJson(['tax_base' => 10000, 'tax' => 500]);
        $this->earning(5000);
        $this->prepare(['pay_on' => '2026-07-01'])->assertJson(['tax' => 0]); // a new month starts again

        // Undoing an earlier payment would make the later tax wrong.
        $this->postJson("/api/payouts/$first/cancel", ['reason' => 'Mistake'])->assertUnprocessable();
        $last = Payout::whereMonth('pay_on', 6)->latest('id')->first();
        $this->postJson("/api/payouts/{$last->id}/cancel", ['reason' => 'Mistake'])->assertOk()->assertJsonPath('status', 'cancelled');
        $this->postJson("/api/payouts/$third/cancel", ['reason' => 'Mistake'])->assertOk();
        $this->assertSame(2, Earning::stage('payable')->count());
    }

    public function test_other_rates_and_untaxed_amounts(): void
    {
        $this->consultant->update(['tax_category_id' => TaxCategory::where('rate', 20)->value('id')]);
        $this->earning(10000);
        $this->earning(3000, ['kind' => 'reimbursement', 'taxable' => false]);
        $this->earning(-1000, ['kind' => 'adjustment']);
        $this->prepare()->assertCreated()->assertJson(['gross' => 12000, 'taxable' => 9000, 'tax' => 1800, 'net' => 10200]);
        $this->earning(-500, ['kind' => 'adjustment']);
        $this->prepare()->assertUnprocessable();
    }

    public function test_nobody_is_paid_without_a_confirmed_rate_and_a_pin(): void
    {
        $this->earning(50000);
        $this->consultant->update(['kra_pin' => null]);
        $this->prepare()->assertUnprocessable()->assertJsonValidationErrors('consultant_id');
        $this->consultant->update(['kra_pin' => 'A123456789Z']);
        $cat = TaxCategory::find($this->consultant->tax_category_id);
        $this->putJson("/api/tax/categories/{$cat->id}", ['name' => $cat->name, 'rate' => 6, 'monthly_exemption' => 24000, 'remit_days' => 5])->assertOk()->assertJsonPath('confirmed_at', null);
        $this->prepare()->assertUnprocessable();
        $this->postJson("/api/tax/categories/{$cat->id}/confirm")->assertOk();
        $this->prepare()->assertCreated()->assertJson(['tax' => 3000]);
    }

    public function test_duties_are_separated(): void
    {
        $admin = $this->user('super_admin');
        $this->actingAs($admin);
        $body = ['consultant_id' => $this->consultant->id, 'kind' => 'delivery', 'rate' => 30, 'starts_on' => '2026-06-01'];
        $a = $this->postJson('/api/pay/agreements', $body)->assertCreated()->assertJsonPath('status', 'pending')->json('id');
        $this->postJson("/api/pay/agreements/$a/decide", ['decision' => 'approved'])->assertUnprocessable();
        $this->assertNull(app(Pay::class)->agreement('delivery', 'consultant_id', $this->consultant->id, now())); // no effect until approved
        $this->postJson('/api/pay/agreements', $body)->assertUnprocessable()->assertJsonValidationErrors('starts_on');
        $this->actingAs($this->director)->postJson("/api/pay/agreements/$a/decide", ['decision' => 'approved'])->assertOk();

        $this->actingAs($admin);
        $e = $this->postJson('/api/pay/earnings', ['consultant_id' => $this->consultant->id, 'kind' => 'performance', 'description' => 'Bonus', 'amount' => 30000, 'earned_on' => now()->toDateString()])->assertCreated()->json('id');
        $this->postJson('/api/pay/earnings/decide', ['ids' => [$e], 'decision' => 'approve'])->assertUnprocessable();
        $this->actingAs($this->director)->postJson('/api/pay/earnings/decide', ['ids' => [$e], 'decision' => 'approve'])->assertOk();
        $p = $this->actingAs($admin)->postJson('/api/payouts', ['consultant_id' => $this->consultant->id, 'pay_on' => now()->toDateString()])->assertCreated()->json('id');
        $this->postJson("/api/payouts/$p/approve")->assertUnprocessable();

        $x = $this->postJson('/api/expenses', ['category' => 'marketing', 'description' => 'Adverts', 'amount' => 5000, 'spent_on' => now()->toDateString()])->assertCreated()->json('id');
        $this->postJson("/api/expenses/$x/decide", ['decision' => 'approved'])->assertUnprocessable();
        $this->actingAs($this->finance)->postJson("/api/expenses/$x/decide", ['decision' => 'approved'])->assertForbidden();
        $this->actingAs($this->director)->postJson("/api/expenses/$x/decide", ['decision' => 'approved'])->assertOk();
    }

    public function test_pay_can_wait_until_the_client_has_paid(): void
    {
        $this->agreement(['payable_when' => 'client_paid']);
        $v = $this->approvedVisit(['work_value' => 50000, 'consultant_fee' => 15000, 'pay_agreement_id' => PayAgreement::value('id')]);
        $this->actingAs($this->ops)->postJson("/api/visits/{$v->id}/validate")->assertOk();
        $e = Earning::sole();
        $this->actingAs($this->finance)->postJson('/api/pay/earnings/decide', ['ids' => [$e->id], 'decision' => 'approve'])->assertOk();
        $this->getJson('/api/pay/earnings?stage=waiting')->assertOk()->assertJsonPath('total', 1);
        $this->prepare()->assertUnprocessable();
        $other = Invoice::create(['client_id' => $this->client('Other')->id, 'invoice_date' => now(), 'due_date' => now(), 'subtotal' => 1, 'total' => 1]);
        $this->putJson("/api/pay/earnings/{$e->id}/invoice", ['invoice_id' => $other->id])->assertUnprocessable();
        $i = Invoice::create(['client_id' => $this->salon->id, 'invoice_date' => now(), 'due_date' => now(), 'subtotal' => 50000, 'tax' => 8000, 'total' => 58000]);
        $this->putJson("/api/pay/earnings/{$e->id}/invoice", ['invoice_id' => $i->id])->assertOk();
        $this->postJson("/api/invoices/{$i->id}/payments", ['amount' => 57999, 'method' => 'cash', 'paid_on' => now()->toDateString()])->assertOk();
        $this->prepare()->assertUnprocessable();
        $this->postJson("/api/invoices/{$i->id}/payments", ['amount' => 1, 'method' => 'cash', 'paid_on' => now()->toDateString()])->assertOk();
        $this->prepare()->assertCreated();
    }

    public function test_a_client_payment_earns_the_account_manager_a_commission_without_vat(): void
    {
        $sales = $this->user('business_development');
        $this->salon->update(['account_manager_id' => $sales->id]);
        $this->agreement(['consultant_id' => null, 'user_id' => $sales->id, 'kind' => 'acquisition', 'rate' => 10]);
        $i = Invoice::create(['client_id' => $this->salon->id, 'invoice_date' => now(), 'due_date' => now(), 'subtotal' => 100000, 'tax' => 16000, 'total' => 116000]);
        $this->actingAs($this->finance)->postJson("/api/invoices/{$i->id}/payments", ['amount' => 58000, 'method' => 'cash', 'paid_on' => now()->toDateString()])->assertOk();
        $e = Earning::sole();
        $this->assertSame([$sales->id, 5000.0, 50000.0], [$e->user_id, $e->amount, $e->base]);
        $this->postJson('/api/pay/earnings/payroll', ['ids' => [$e->id], 'reference' => 'June salary', 'settled_on' => now()->toDateString()])->assertUnprocessable();
        $this->postJson('/api/pay/earnings/decide', ['ids' => [$e->id], 'decision' => 'approve'])->assertOk();
        $this->postJson('/api/pay/earnings/payroll', ['ids' => [$e->id], 'reference' => 'June salary', 'settled_on' => now()->toDateString()])->assertOk();
        $this->actingAs($sales)->getJson('/api/my-pay')->assertOk()->assertJsonPath('summary.paid', 5000)->assertJsonPath('earnings.0.kind', 'acquisition');
    }

    public function test_monthly_amounts_are_added_once(): void
    {
        $this->agreement(['kind' => 'retainer', 'rate' => null, 'amount' => 40000]);
        $this->agreement(['kind' => 'transport', 'rate' => null, 'amount' => 5000, 'ends_on' => '2026-04-30']);
        $this->agreement(['kind' => 'communication', 'rate' => null, 'amount' => 1000, 'status' => 'pending']);
        $this->artisan('sak:monthly-pay')->assertSuccessful();
        $this->actingAs($this->finance)->postJson('/api/pay/earnings/monthly', ['month' => '2026-05'])->assertOk()->assertJson(['added' => 0]);
        $this->assertSame(['Retainer for May 2026', '2026-05-31'], [Earning::sole()->description, Earning::sole()->earned_on->toDateString()]);
        $this->postJson('/api/pay/earnings/monthly', ['month' => '2026-04'])->assertJson(['added' => 2]);
        $this->postJson('/api/pay/earnings/monthly', ['month' => '2026-07'])->assertUnprocessable();
    }

    public function test_tax_is_owed_until_it_is_recorded_as_paid_to_kra(): void
    {
        Storage::fake('local');
        $this->earning(50000);
        $p = $this->prepare()->assertJson(['tax' => 2500, 'net' => 47500])->json('id');
        $this->pay($p);
        $this->getJson('/api/tax?year=2026')->assertOk()->assertJsonPath('owed.0.tax', 2500)->assertJsonPath('months.0.owed', 2500);
        $this->post("/api/tax/certificates/$p", ['certificate_no' => 'WHT1'], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->post('/api/tax/remittances', ['payout_ids' => [$p], 'paid_on' => '2026-06-15', 'reference' => 'PRN0'], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->post('/api/tax/remittances', ['payout_ids' => [$p], 'paid_on' => '2026-06-16', 'reference' => 'PRN1', 'file' => UploadedFile::fake()->create('slip.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('amount', 2500);
        $this->post('/api/tax/remittances', ['payout_ids' => [$p], 'paid_on' => '2026-06-16', 'reference' => 'PRN2'], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->getJson('/api/tax?year=2026')->assertJsonCount(0, 'owed')->assertJsonPath('months.0.remitted', 2500)->assertJsonCount(1, 'without_certificate');
        $this->post("/api/tax/certificates/$p", ['certificate_no' => 'WHT1', 'file' => UploadedFile::fake()->create('cert.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertNoContent();
        $csv = $this->get('/api/tax/export?year=2026')->assertOk()->getContent();
        $this->assertStringContainsString('A123456789Z', $csv);
        $this->assertStringContainsString('WHT1', $csv);

        // The consultant can have their certificate, but not the company's KRA slip.
        [$slip, $cert] = [DB::table('documents')->where('owner_type', 'tax_remittance')->value('id'), DB::table('documents')->where('owner_type', 'payout')->value('id')];
        $this->get("/api/documents/$cert/download")->assertOk();
        $this->actingAs($this->consultant->user)->get("/api/documents/$cert/download")->assertOk();
        $this->getJson("/api/documents/$slip")->assertNotFound();
        $this->actingAs($this->ops)->getJson("/api/documents/$slip")->assertNotFound();
    }

    public function test_people_only_reach_their_own_pay(): void
    {
        $this->earning(50000);
        $p = $this->prepare()->json('id');
        $other = $this->activeConsultant();
        $this->actingAs($this->consultant->user)->getJson("/api/payouts/$p")->assertNotFound(); // not until it is paid
        $this->pay($p);
        $this->actingAs($this->consultant->user);
        $seen = $this->getJson("/api/payouts/$p")->assertOk()->json();
        $this->assertArrayNotHasKey('payee_pin', $seen);
        $this->assertArrayNotHasKey('send_to', $seen);
        $this->assertStringStartsWith('%PDF', $this->get("/api/payouts/$p/pdf")->assertOk()->getContent());
        $this->assertStringStartsWith('%PDF', $this->get("/api/pay/statement?year=2026&consultant_id={$other->id}")->assertOk()->getContent());
        $this->assertStringContainsString($this->consultant->name, ActivityLog::where('action', 'exported')->latest('id')->value('description')); // asking for someone else gives your own
        foreach (['pay/consultants', 'pay/earnings', 'pay/agreements', 'payouts', 'tax', 'tax/export', 'expenses', 'profit', 'pay/options'] as $url) {
            $this->getJson("/api/$url")->assertForbidden();
        }
        $this->actingAs($other->user)->getJson("/api/payouts/$p")->assertNotFound();
        $this->get("/api/payouts/$p/pdf")->assertNotFound();
        $this->actingAs($this->ops)->getJson("/api/payouts/$p")->assertNotFound();
        $this->getJson('/api/profit')->assertForbidden();
        $this->actingAs($this->director)->getJson("/api/pay/consultants/{$this->consultant->id}")->assertForbidden(); // account numbers are for finance only
    }

    public function test_changed_payment_details_are_announced_and_kept_private(): void
    {
        $body = ['kra_pin' => 'A123456789Z', 'tax_residency' => 'resident', 'tax_category_id' => $this->consultant->tax_category_id, 'pay_method' => 'bank_transfer', 'pay_account' => 'Equity 0011223344'];
        $this->actingAs($this->finance)->putJson("/api/pay/consultants/{$this->consultant->id}", $body)->assertOk()->assertJsonPath('pay_account', 'Equity 0011223344');
        $this->assertStringNotContainsString('0011223344', DB::table('consultants')->where('id', $this->consultant->id)->value('pay_account'));
        $this->assertStringNotContainsString('0011223344', ActivityLog::all()->toJson());
        $this->actingAs($this->consultant->user)->getJson('/api/alerts')->assertJsonPath('data.0.text', "Payment details changed for {$this->consultant->name}")->assertJsonPath('data.0.link', '/my-pay');
        $this->actingAs($this->ops);
        $this->assertStringNotContainsString('0011223344', $this->getJson("/api/consultants/{$this->consultant->id}")->assertOk()->getContent());
    }

    public function test_profit_counts_costs_when_earned_and_income_without_vat(): void
    {
        $project = $this->project($this->salon);
        $i = Invoice::create(['client_id' => $this->salon->id, 'project_id' => $project->id, 'invoice_date' => now(), 'due_date' => now(), 'subtotal' => 100000, 'tax' => 16000, 'total' => 116000]);
        $this->actingAs($this->finance)->postJson("/api/invoices/{$i->id}/payments", ['amount' => 116000, 'method' => 'cash', 'paid_on' => now()->toDateString()])->assertOk();
        $this->earning(30000, ['kind' => 'delivery', 'client_id' => $this->salon->id, 'project_id' => $project->id, 'status' => 'earned']);
        $this->earning(9000, ['client_id' => $this->salon->id, 'status' => 'rejected']);
        foreach ([[5000, $this->salon->id, 'approved'], [20000, null, 'approved'], [7000, null, 'pending']] as [$amount, $client_id, $status]) {
            \App\Models\Expense::create(compact('amount', 'client_id', 'status') + ['category' => 'transport', 'description' => 'Fuel', 'spent_on' => now()]);
        }
        $r = $this->getJson('/api/profit?from=2026-06-01&to=2026-06-30&by=client')->assertOk();
        $r->assertJson(['summary' => ['income' => 100000, 'vat_received' => 16000, 'delivery' => 30000, 'gross_profit' => 65000, 'overheads' => 20000, 'net_profit' => 45000, 'cash_in' => 116000, 'cash_out' => 25000, 'payables' => 30000, 'receivables' => 0]]);
        $r->assertJsonPath('rows.0.name', 'Gigiri Salon')->assertJsonPath('rows.0.profit', 65000)->assertJsonPath('rows.0.margin', 65)->assertJsonPath('months.0.profit', 45000);
        foreach (['project', 'service', 'county', 'tier', 'consultant'] as $by) {
            $this->getJson("/api/profit?from=2026-06-01&to=2026-06-30&by=$by")->assertOk();
        }
        $this->getJson('/api/profit?from=2026-01-01&to=2026-05-31')->assertJsonPath('summary.net_profit', 0);
    }

    public function test_pay_records_follow_the_privacy_rules(): void
    {
        $data = app(PersonalData::class);
        $e = $this->earning(50000);
        $text = json_encode($data->export($this->consultant->fresh()));
        $this->assertStringContainsString('0712345678', $text);
        $this->assertStringContainsString('Earnings', $text);
        $this->assertStringContainsString('still owed money', $data->blocker($this->consultant));
        $p = $this->prepare()->json('id');
        $this->pay($p);
        $this->assertStringContainsString('has not been fully settled', $data->blocker($this->consultant));
        $this->postJson('/api/tax/remittances', ['payout_ids' => [$p], 'paid_on' => now()->toDateString(), 'reference' => 'PRN1'])->assertCreated();
        $this->postJson("/api/tax/certificates/$p", ['certificate_no' => 'WHT1'])->assertNoContent();
        $this->assertNull($data->blocker($this->consultant));
        $name = $this->consultant->name;
        $kept = $data->erase($this->consultant, 'Asked');
        $this->assertStringContainsString('tax law', implode(' ', $kept));
        $this->assertNull($this->consultant->fresh()->pay_account);
        $this->assertSame([$name, 'A123456789Z'], [Payout::find($p)->payee_name, Payout::find($p)->payee_pin]);
        $this->assertSame('paid', $e->fresh()->status);
    }
}
