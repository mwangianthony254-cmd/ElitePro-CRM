<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Earning;
use App\Models\Employee;
use App\Models\PayrollRate;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\User;
use App\Services\PersonalData;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PayrollTest extends TestCase
{
    private User $finance;

    private User $director;

    private User $sales;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 6, 24)->setTime(9, 0));
        $this->finance = $this->user('finance');
        $this->director = $this->user('management');
        $this->sales = $this->user('business_development');
        PayrollRate::query()->update(['confirmed_at' => now()]);
    }

    private function employee(float $salary, array $extra = []): Employee
    {
        return Employee::create($extra + ['name' => 'Wanja Test', 'basic_salary' => $salary, 'starts_on' => '2025-01-01', 'kra_pin' => 'A123456789Z', 'nssf_no' => '55', 'shif_no' => '66', 'pay_method' => 'mpesa', 'pay_account' => '0712345678']);
    }

    private function prepare(string $month = '2026-06')
    {
        return $this->actingAs($this->finance)->postJson('/api/payroll/runs', ['month' => $month, 'pay_on' => "$month-28"]);
    }

    private function approve(int $id)
    {
        return $this->actingAs($this->director)->postJson("/api/payroll/runs/$id/approve")->assertOk();
    }

    /** Worked out by hand from KRA's bands. */
    public function test_deductions_match_figures_worked_out_by_hand(): void
    {
        $this->employee(50000, ['name' => 'A']);
        $this->employee(20000, ['name' => 'B']);
        $this->employee(1000000, ['name' => 'C']);
        $this->employee(50000, ['name' => 'D', 'resident' => false, 'insurance_premium' => 10000, 'mortgage_interest' => 40000]);
        $slips = $this->prepare()->assertCreated()->json('slips');
        $get = fn ($i, ...$k) => array_map(fn ($x) => (float) $slips[$i][$x], $k);
        $this->assertSame([3000.0, 1375.0, 750.0, 44875.0, 8245.85, 5845.85, 39029.15], $get(0, 'nssf', 'shif', 'housing', 'taxable', 'tax', 'paye', 'net'));
        $this->assertSame([1200.0, 550.0, 300.0, 17950.0, 1795.0, 0.0, 17950.0], $get(1, 'nssf', 'shif', 'housing', 'taxable', 'tax', 'paye', 'net'));
        $this->assertSame([6480.0, 27500.0, 15000.0, 951020.0, 292740.35, 658279.65], $get(2, 'nssf', 'shif', 'housing', 'taxable', 'paye', 'net'));
        // No personal relief for a non-resident; mortgage interest stops at 30,000; insurance relief is 15%.
        $this->assertSame([30000.0, 14875.0, 1487.5, 0.0, 1500.0, 0.0], $get(3, 'mortgage', 'taxable', 'tax', 'relief', 'insurance_relief', 'paye'));
    }

    public function test_allowances_pension_unpaid_days_and_part_months(): void
    {
        $e = $this->employee(60000, ['starts_on' => '2026-06-16']); // 15 of 30 days
        $this->actingAs($this->finance);
        foreach ([['allowance', 10000], ['extra', 5000], ['unpaid', 2000], ['reimbursement', 1500], ['pension', 40000], ['advance', 1000], ['third_party', 500]] as [$kind, $amount]) {
            $this->postJson("/api/payroll/employees/{$e->id}/items", ['kind' => $kind, 'name' => ucfirst($kind), 'amount' => $kind === 'pension' ? 3000 : $amount, 'from_month' => '2026-06', 'to_month' => '2026-06'])->assertCreated();
        }
        $s = $this->prepare()->assertCreated()->json('slips.0');
        // 30,000 + 5,000 + 5,000 - 2,000 = 38,000
        $this->assertEquals([38000, 1500, 2280, 1045, 570, 3000], [$s['gross'], $s['expenses_repaid'], $s['nssf'], $s['shif'], $s['housing'], $s['pension']]);
        $this->assertEquals(38000 - 2280 - 3000 - 1045 - 570, $s['taxable']);
        $this->assertEquals(round(38000 + 1500 - 2280 - 1045 - 570 - $s['paye'] - 3000 - 1000 - 500, 2), $s['net']);
        $this->assertSame('Basic salary (15 of 30 days)', $s['lines'][0]['name']);

        // Regular pay only, when the accountant says so: 38,000 less the 5,000 extra.
        PayrollRate::query()->update(['housing_on_extras' => false]);
        $this->assertEquals(495, $this->prepare()->json('slips.0.housing'));
        $this->assertSame([1, 1], [PayrollRun::count(), Payslip::count()]); // preparing again replaces it
    }

    public function test_nothing_runs_on_rates_nobody_confirmed(): void
    {
        $this->employee(50000);
        $rate = PayrollRate::sole();
        $body = ['starts_month' => '2026-02', 'nssf_upper' => 120000] + $rate->only('bands', 'housing_on_extras', 'remit_day', ...PayrollRate::NUMBERS);
        $this->actingAs($this->finance)->putJson("/api/payroll/rates/{$rate->id}", $body)->assertOk()->assertJsonPath('confirmed_at', null)->assertJsonPath('nssf_upper', 120000);
        $this->prepare()->assertJsonValidationErrors('month');
        $this->postJson("/api/payroll/rates/{$rate->id}/confirm")->assertOk();
        $this->postJson('/api/payroll/rates', ['starts_month' => '2026-07'] + $body)->assertCreated();
        $this->postJson('/api/payroll/rates', ['starts_month' => '2026-08', 'bands' => [['size' => 100, 'rate' => 10]]] + $body)->assertJsonValidationErrors('bands');
        $this->postJson('/api/payroll/rates', ['starts_month' => '2026-08', 'nssf_upper' => 10] + $body)->assertJsonValidationErrors('nssf_upper');
        $this->prepare()->assertCreated(); // June still uses the confirmed set
        $this->prepare('2026-07')->assertUnprocessable(); // the future is not open
    }

    public function test_approval_payment_and_the_two_thirds_rule(): void
    {
        $e = $this->employee(50000, ['user_id' => $this->sales->id]);
        $i = $e->items()->create(['kind' => 'advance', 'name' => 'Advance', 'amount' => 30000, 'from_month' => '2026-06']);
        $this->prepare()->assertUnprocessable();
        $this->assertSame(0, PayrollRun::count());
        $i->update(['amount' => 5000]);
        $id = $this->prepare()->assertCreated()->assertJsonPath('status', 'prepared')->json('id');
        $this->postJson("/api/payroll/runs/$id/approve")->assertForbidden();
        $this->postJson("/api/payroll/runs/$id/record", ['paid_on' => '2026-06-24', 'reference' => 'X'])->assertUnprocessable();
        $slip = Payslip::sole();
        $this->actingAs($this->sales)->getJson("/api/payslips/{$slip->id}")->assertNotFound(); // not approved yet

        $super = $this->user('super_admin');
        $this->actingAs($super)->postJson('/api/payroll/runs', ['month' => '2026-06', 'pay_on' => '2026-06-28'])->assertCreated();
        $this->postJson("/api/payroll/runs/$id/approve")->assertUnprocessable(); // cannot approve your own
        $this->approve($id)->assertJsonMissingPath('slips.0.pay_account');
        $this->prepare()->assertUnprocessable();
        $this->getJson("/api/payroll/runs/$id")->assertJsonPath('slips.0.pay_account', '0712345678');
        $this->postJson("/api/payroll/employees/{$e->id}/items", ['kind' => 'extra', 'name' => 'Late', 'amount' => 5, 'from_month' => '2026-06'])->assertJsonValidationErrors('from_month');

        $this->actingAs($this->sales);
        $this->getJson('/api/alerts')->assertJsonPath('data.0.link', '/my-pay?slip='.Payslip::sole()->id);
        $this->getJson('/api/my-payslips')->assertOk()->assertJsonCount(1, 'payslips')->assertJsonPath('employee.account_ends', '5678');
        $this->assertStringStartsWith('%PDF', $this->get('/api/payslips/'.Payslip::sole()->id.'/pdf')->assertOk()->getContent());
        $this->assertStringStartsWith('%PDF', $this->get('/api/payroll/year?year=2026')->assertOk()->getContent());

        $this->actingAs($this->finance)->postJson("/api/payroll/runs/$id/record", ['paid_on' => '2026-06-24', 'reference' => 'BANK1'])->assertOk()->assertJsonPath('status', 'paid');
        $this->postJson("/api/payroll/runs/$id/cancel", ['reason' => 'x'])->assertUnprocessable();
        $csv = $this->get("/api/payroll/runs/$id/export")->assertOk()->getContent();
        $this->assertStringContainsString('A123456789Z', $csv);
    }

    public function test_approved_commission_is_taxed_and_paid_with_the_salary(): void
    {
        $e = $this->employee(50000, ['user_id' => $this->sales->id]);
        $make = fn (array $x) => Earning::create($x + ['user_id' => $this->sales->id, 'kind' => 'acquisition', 'description' => 'Commission', 'amount' => 10000, 'earned_on' => '2026-06-10', 'status' => 'approved']);
        $a = $make([]);
        $b = $make(['kind' => 'reimbursement', 'amount' => 800, 'taxable' => false]);
        $waiting = $make(['status' => 'earned']);
        $id = $this->prepare()->assertJson(['gross' => 60000, 'commission' => 10800, 'expenses_repaid' => 800])->json('id');
        $this->assertSame('scheduled', Earning::withStage()->find($a->id)->stage);
        $this->postJson('/api/pay/earnings/payroll', ['ids' => [$a->id], 'reference' => 'x', 'settled_on' => '2026-06-24'])->assertUnprocessable();
        $this->postJson("/api/payroll/runs/$id/cancel", ['reason' => 'Wrong'])->assertOk();
        $this->assertSame('payable', Earning::withStage()->find($a->id)->stage);
        $this->postJson('/api/pay/earnings/payroll', ['ids' => [$a->id], 'reference' => 'x', 'settled_on' => '2026-06-24'])->assertUnprocessable();

        $id = $this->prepare()->json('id');
        $this->approve($id);
        $this->actingAs($this->finance)->postJson("/api/payroll/runs/$id/record", ['paid_on' => '2026-06-24', 'reference' => 'B'])->assertOk();
        $this->assertSame(['paid', 'paid', 'earned'], [$a->fresh()->status, $b->fresh()->status, $waiting->fresh()->status]);

        // Cost: 60,000 gross + 800 repaid + 10,000 still waiting + employer NSSF 3,600, levy 900 and NITA 50.
        $p = $this->getJson('/api/profit?from=2026-06-01&to=2026-06-30')->assertOk()->json('summary');
        $this->assertEquals(-75350, $p['net_profit']);
        $this->assertEquals(54550, $p['payroll']);
        $s = Payslip::where('payroll_run_id', $id)->sole();
        $this->assertEquals(-$s->net, $p['cash_flow']);
        $this->assertEquals(10000, $p['payables']);
        $this->assertEquals(round($s->paye + 7200 + 1650 + 1800 + 50, 2), $p['payroll_owed']);
        $this->assertEquals(-75350, collect($this->getJson('/api/profit?from=2026-06-01&to=2026-06-30')->json('rows'))->sum('profit'));
        $this->assertEquals(75350, collect($this->getJson('/api/profit?from=2026-01-01&to=2026-06-30')->json('months'))->firstWhere('month', '2026-06')['costs']);
        $this->postJson('/api/expenses', ['category' => 'salaries', 'description' => 'Salaries', 'amount' => 5, 'spent_on' => '2026-06-20'])->assertJsonValidationErrors('category');
    }

    public function test_deductions_are_recorded_once_and_finance_is_reminded(): void
    {
        $this->employee(50000);
        $id = $this->prepare()->json('id');
        $this->postJson("/api/payroll/runs/$id/remit", $pay = ['kinds' => ['paye', 'housing'], 'paid_on' => '2026-06-24', 'reference' => 'PRN1'])->assertUnprocessable();
        $this->approve($id)->assertJsonPath('due_on', '2026-07-09');
        $this->actingAs($this->finance)->postJson("/api/payroll/runs/$id/remit", $pay)->assertOk();
        $this->postJson("/api/payroll/runs/$id/remit", $pay)->assertUnprocessable();
        $this->postJson("/api/payroll/runs/$id/remit", ['kinds' => ['pension']] + $pay)->assertUnprocessable();
        $this->postJson("/api/payroll/runs/$id/cancel", ['reason' => 'x'])->assertUnprocessable();
        $this->getJson('/api/payroll/runs')->assertJsonPath('data.0.owed', 6000 + 1375 + 50);
        $this->artisan('sak:payroll-due')->assertSuccessful();
        $this->assertSame(0, ActivityLog::where('action', 'due')->count());
        $this->travelTo(now()->setDate(2026, 7, 5));
        $this->artisan('sak:payroll-due')->assertSuccessful();
        $this->assertStringContainsString('9 July', ActivityLog::where('action', 'due')->sole()->description);
        $this->postJson("/api/payroll/runs/$id/remit", ['kinds' => ['nssf', 'shif', 'nita'], 'paid_on' => '2026-07-05', 'reference' => 'P2'])->assertOk();
        $this->getJson('/api/payroll/runs')->assertJsonPath('data.0.owed', 0);
    }

    public function test_salaries_are_private(): void
    {
        $e = $this->employee(50000, ['user_id' => $this->sales->id]);
        $other = $this->employee(90000, ['name' => 'Other']);
        $id = $this->prepare()->json('id');
        $this->approve($id);
        $theirs = Payslip::where('employee_id', $other->id)->value('id');
        foreach (['business_development', 'operations', 'consultant'] as $role) {
            $this->as($role);
            foreach (['/api/payroll/runs', "/api/payroll/runs/$id", '/api/payroll/employees', "/api/payroll/employees/{$e->id}", '/api/payroll/rates'] as $url) {
                $this->getJson($url)->assertForbidden();
            }
            $this->getJson("/api/payslips/$theirs")->assertNotFound();
            $this->get("/api/payroll/year?year=2026&employee_id={$other->id}")->assertNotFound();
        }
        $this->actingAs($this->director)->getJson("/api/payroll/employees/{$e->id}")->assertForbidden();
        $this->postJson('/api/payroll/runs', ['month' => '2026-06', 'pay_on' => '2026-06-28'])->assertForbidden();
        $this->assertStringNotContainsString('A123456789Z', $this->getJson('/api/payroll/employees')->assertOk()->getContent());

        $this->actingAs($this->finance);
        $body = ['name' => $e->name, 'basic_salary' => 77777, 'pay_method' => 'mpesa', 'pay_account' => '0799999999', 'kra_pin' => 'A123456789Z', 'starts_on' => null, 'ends_on' => '2027-01-31'];
        $this->putJson("/api/payroll/employees/{$e->id}", $body)->assertOk()->assertJsonPath('pay_account', '0799999999');
        $log = json_encode(ActivityLog::where('subject_type', 'employee')->get()->toArray());
        $this->assertStringNotContainsString('77777', $log);
        $this->assertStringNotContainsString('0799999999', $log);
        $this->assertStringNotContainsString('0799999999', json_encode(DB::table('employees')->get()));
        $this->actingAs($this->sales);
        $this->assertStringContainsString('Payment details changed', $this->getJson('/api/alerts')->assertJsonPath('data.0.link', '/my-pay')->json('data.0.text'));
    }

    public function test_leavers_can_be_exported_and_erased_but_payslips_stay(): void
    {
        $e = $this->employee(50000, ['name' => 'Njoki Leaver', 'email' => 'njoki@example.test']);
        $id = $this->prepare()->json('id');
        $people = app(PersonalData::class);
        $this->assertStringContainsString('still employed', $people->blocker($e));
        $e->update(['ends_on' => '2026-06-20']);
        $this->assertStringContainsString('not finished', $people->blocker($e));
        $this->approve($id);
        $this->actingAs($this->finance)->postJson("/api/payroll/runs/$id/record", ['paid_on' => '2026-06-24', 'reference' => 'B'])->assertOk();
        $this->assertSame('employee', $people->search('Njoki')[0]['type']);
        $this->assertContains('Payslips', array_column($people->export($e), 'title'));
        $people->erase($e->fresh(), 'Asked');
        $e->refresh();
        $this->assertSame([PersonalData::ERASED, null, null], [$e->name, $e->kra_pin, $e->email]);
        $this->assertSame('Njoki Leaver', Payslip::sole()->payee['name']);
        $this->getJson('/api/payroll/employees')->assertJsonCount(0);
        $this->getJson("/api/payroll/runs/$id")->assertOk()->assertJsonPath('slips.0.name', 'Njoki Leaver');
        $this->travelTo(now()->addMonth());
        $this->prepare('2026-07')->assertUnprocessable();
    }
}
