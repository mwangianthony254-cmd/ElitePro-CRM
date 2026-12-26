<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Earning;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Placement;
use App\Models\ReportRun;
use App\Models\ServiceCategory;
use App\Models\Visit;
use App\Services\PersonalData;
use App\Services\Reports;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use ZipArchive;

class ReportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-16 10:00:00'); // a Wednesday; last week was 7 to 13 December
    }

    private function visit(Client $c, int $consultant, string $at, string $status, array $extra = []): Visit
    {
        return Visit::create($extra + ['client_id' => $c->id, 'consultant_id' => $consultant, 'service_category_id' => ServiceCategory::value('id'), 'title' => 'Coaching', 'mode' => 'on_site', 'starts_at' => $at, 'ends_at' => date('Y-m-d H:i:s', strtotime("$at +2 hours")), 'report_due_at' => date('Y-m-d H:i:s', strtotime("$at +1 day")), 'status' => $status, 'consultant_fee' => 5000]);
    }

    private function figures(array $report): array
    {
        return collect($report['parts'])->flatMap(fn ($p) => $p['figures'] ?? [])->mapWithKeys(fn ($f) => [$f['name'] => $f['value']])->all();
    }

    private function part(array $report, string $title): ?array
    {
        return collect($report['parts'])->firstWhere('title', $title);
    }

    private function get2(string $path): array
    {
        return $this->getJson("/api/reports/$path")->assertOk()->json();
    }

    /** Two clients in two counties, one week of work. */
    private function week(): array
    {
        $a = Client::create(['name' => 'Nairobi Glow', 'category' => 'salon', 'status' => 'active', 'county' => 'Nairobi', 'client_since' => '2026-01-10']);
        $b = Client::create(['name' => 'Kisumu Cuts', 'category' => 'barbershop', 'status' => 'active', 'county' => 'Kisumu', 'client_since' => '2026-12-08']);
        $c = $this->activeConsultant();
        $this->visit($a, $c->id, '2026-12-07 09:00:00', 'validated', ['client_rating' => 5]);
        $this->visit($a, $c->id, '2026-12-08 09:00:00', 'approved', ['client_rating' => 4]);
        $this->visit($a, $c->id, '2026-12-13 20:00:00', 'submitted');
        $this->visit($a, $c->id, '2026-12-09 09:00:00', 'missed');
        $this->visit($b, $c->id, '2026-12-10 09:00:00', 'confirmed');
        $this->visit($b, $c->id, '2026-12-10 12:00:00', 'cancelled'); // never counted
        $this->visit($b, $c->id, '2026-12-14 09:00:00', 'validated'); // the week after
        foreach ([[$a, 116000, '2026-12-09'], [$b, 58000, '2026-12-13'], [$b, 11600, '2026-12-14']] as [$client, $amount, $on]) {
            $i = Invoice::create(['client_id' => $client->id, 'invoice_date' => '2026-12-01', 'due_date' => '2026-12-15', 'subtotal' => 200000, 'tax' => 32000, 'total' => 232000]);
            $i->payments()->create(['amount' => $amount, 'method' => 'mpesa', 'paid_on' => $on, 'reference' => "R$amount"]);
        }

        return [$a, $b, $c];
    }

    public function test_the_weekly_report_matches_the_records(): void
    {
        [$a, , $c] = $this->week();
        Placement::create(['client_id' => $a->id, 'name' => 'Private Person', 'job_title' => 'Nail technician', 'started_on' => '2026-12-10']);
        $lead = Lead::create(['business_name' => 'Won one', 'contact_name' => 'X', 'phone' => '0700', 'source' => 'phone', 'county' => 'Nairobi']);
        $lead->forceFill(['stage' => 'won', 'created_at' => '2026-12-08', 'closed_at' => '2026-12-11'])->save();
        $lead->interactions()->create(['type' => 'call', 'body' => 'Called', 'user_id' => $this->user('business_development')->id])->forceFill(['created_at' => '2026-12-08 11:00:00'])->save();
        $this->as('management');
        $r = $this->get2('weekly');
        $this->assertSame(['2026-12-07', '2026-12-13'], [$r['from'], $r['to']]);
        $f = $this->figures($r);
        $this->assertEquals([5, 3, 2, 1, 2, 60, 4.5], [$f['Planned visits and sessions'], $f['Completed'], $f['Not completed'], $f['Missed'], $f['Approved by client'], $f['Completion rate'], $f['Average client rating']]);
        $this->assertEquals([1, 1, 1, 0, 1], [$f['New enquiries'], $f['Calls made'], $f['Enquiries won'], $f['Enquiries lost'], $f['People placed with clients']]);
        $this->assertEquals([174000, 232000 * 3 - 185600], [$f['Received from clients'], $f['Clients still owe today']]);
        $this->assertEquals([['2026-12-07', 1, 1, 0, 1], ['2026-12-08', 1, 1, 0, 1], ['2026-12-09', 1, 0, 1, 0], ['2026-12-10', 1, 0, 1, 0], ['2026-12-13', 1, 1, 0, 0]], $this->part($r, 'Planned and completed each day')['rows']);
        $this->assertEquals([[$c->name, 5, 3, 2, 2]], $this->part($r, 'By consultant')['rows']);
        $this->assertSame('Missed visit', $this->part($r, 'Open issues today')['rows'][0][0]);
        // One day only.
        $this->assertEquals(1, $this->figures($this->get2('daily?from=2026-12-07'))['Planned visits and sessions']);
        // The month against the month before it.
        $now = collect($this->part($this->get2('management?from=2026-12-01&to=2026-12-31'), 'Compared with 1 Nov 2026 to 30 Nov 2026')['rows'])->firstWhere(0, 'Received from clients');
        $this->assertEquals([185600, 0, 185600], array_column(array_slice($now, 1), 'value'));
    }

    public function test_filters_narrow_every_figure_or_leave_it_out(): void
    {
        [$a, $b, $c] = $this->week();
        $this->as('management');
        $r = $this->get2('weekly?county=Kisumu');
        $f = $this->figures($r);
        $this->assertEquals([1, 0, 58000], [$f['Planned visits and sessions'], $f['Completed'], $f['Received from clients']]);
        $this->assertArrayNotHasKey('Calls made', $f);
        $this->assertStringContainsString('Calls made', implode(' ', $r['notes']));
        $this->assertSame([['name' => 'County', 'value' => 'Kisumu']], $r['filters']);
        $this->assertEquals(4, $this->figures($this->get2("weekly?client={$a->id}"))['Planned visits and sessions']);
        $f = $this->figures($this->get2("weekly?consultant={$c->id}"));
        $this->assertEquals(5, $f['Planned visits and sessions']);
        $this->assertArrayNotHasKey('Received from clients', $f);
        // A filter a report does not have is ignored rather than half applied.
        $this->assertSame([], $this->get2("commission?county=Kisumu")['filters']);
        $this->getJson('/api/reports/weekly?county=Atlantis')->assertStatus(422);
        $this->getJson('/api/reports/weekly?from=2026-12-10&to=2026-12-01')->assertStatus(422);
        // Counties side by side.
        $rows = collect($this->part($this->get2('county?from=2026-12-01&to=2026-12-31'), 'Each county')['rows'])->keyBy(0);
        $this->assertEquals([1, 1, 0, 4, 3, 116000], array_slice($rows['Nairobi'], 1, 6));
        $this->assertEquals([1, 1, 1, 2, 1, 69600], array_slice($rows['Kisumu'], 1, 6));
    }

    public function test_money_reports_agree_with_the_books(): void
    {
        [$a, $b, $c] = $this->week();
        foreach ([[$a->id, 5000, 'paid'], [$b->id, 7000, 'approved'], [$b->id, 900, 'rejected']] as [$client, $amount, $status]) {
            Earning::create(['consultant_id' => $c->id, 'client_id' => $client, 'kind' => 'delivery', 'description' => 'Visit', 'amount' => $amount, 'earned_on' => '2026-12-10', 'status' => $status]);
        }
        DB::table('expenses')->insert([['category' => 'rent', 'description' => 'Office', 'amount' => 20000, 'spent_on' => '2026-12-02', 'status' => 'approved', 'client_id' => null, 'created_at' => now(), 'updated_at' => now()], ['category' => 'transport', 'description' => 'Trip', 'amount' => 3000, 'spent_on' => '2026-12-02', 'status' => 'approved', 'client_id' => $a->id, 'created_at' => now(), 'updated_at' => now()]]);
        $this->as('management');
        $period = 'from=2026-12-01&to=2026-12-31';
        $f = $this->figures($this->get2("financial?$period"));
        $this->assertEquals([160000, 25600, 12000, 3000, 145000, 125000], [$f['Income without VAT'], $f['VAT received'], $f['Consultant pay'], $f['Spent directly on clients'], $f['Gross profit'], $f['Net profit']]);
        $f = $this->figures($this->get2("financial?$period&client={$a->id}"));
        $this->assertEquals([100000, 5000, 3000, 92000, 116000], [$f['Income without VAT'], $f['Consultant pay'], $f['Spent directly on clients'], $f['Gross profit'], $f['By clients']]);
        $this->assertArrayNotHasKey('Net profit', $f);
        $f = $this->figures($this->get2("commission?$period"));
        $this->assertEquals([12000, 0, 7000, 5000], [$f['Earned'], $f['Waiting for approval'], $f['Approved, not paid'], $f['Paid']]);
        $clients = collect($this->part($this->get2("services?$period"), 'Each client')['rows'])->keyBy(0);
        $this->assertEquals([100000, 5000, 0, 3000, 92000, 92], array_slice($clients['Nairobi Glow'], 1));
        $this->assertEquals([1, 1, 50], [($g = $this->figures($this->get2("growth?from=2026-12-10&to=2026-12-31")))['Businesses on record'] - 1, $g['Clients'] - 1, $g['Earlier clients served again'] / 2]);
        // Ratings and complaints.
        DB::table('complaints')->insert(['client_id' => $a->id, 'consultant_id' => $c->id, 'kind' => 'quality', 'severity' => 'low', 'status' => 'open', 'details' => 'x', 'created_at' => '2026-12-09', 'updated_at' => now(), 'due_at' => '2026-12-20']);
        $f = $this->figures($this->get2("satisfaction?$period"));
        $this->assertEquals([4.5, 2, 1, 1], [$f['Average rating of visits'], $f['Visits rated'], $f['Received'], $f['Open today']]);
        $this->assertEquals([$c->name, null, 6, 4, 1, 3, 4.5, 1, 0, 12000], $this->part($this->get2("consultants?$period"), 'Each consultant')['rows'][0]);
    }

    public function test_every_report_opens_empty_and_full_as_page_pdf_and_excel(): void
    {
        $boss = $this->as('management');
        foreach ([0, 1] as $full) {
            foreach (Reports::LIST as $key => [, , , $filters]) {
                $this->assertNotEmpty($this->get2("$key?from=2026-11-01&to=2026-12-31")['parts'], $key);
                foreach ($full ? $filters : [] as $filter) {
                    $value = ['county' => 'Kisumu', 'client' => $x[1]->id, 'consultant' => $x[2]->id, 'service' => ServiceCategory::value('id'), 'tier' => DB::table('business_tiers')->value('id'), 'department' => DB::table('departments')->value('id')][$filter];
                    $this->get2("$key?from=2026-11-01&to=2026-12-31&$filter=$value");
                }
            }
            $x = $full ? [] : $this->week();
        }
        $this->assertStringStartsWith('%PDF', $this->get('/api/reports/weekly/pdf')->assertOk()->getContent());
        Client::where('name', 'Kisumu Cuts')->update(['name' => '=HYPERLINK("http://bad")']);
        $bytes = $this->get('/api/reports/services/excel?from=2026-12-01&to=2026-12-31')->assertOk()->assertHeader('content-disposition', 'attachment; filename="service-profitability-2026-12-01-to-2026-12-31.xlsx"')->getContent();
        file_put_contents($file = tempnam(sys_get_temp_dir(), 't'), $bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file));
        foreach (['[Content_Types].xml', 'xl/workbook.xml', 'xl/styles.xml', 'xl/worksheets/sheet1.xml', 'xl/worksheets/sheet4.xml'] as $part) {
            $this->assertNotFalse(simplexml_load_string($zip->getFromName($part)), $part);
        }
        $sheet = $zip->getFromName('xl/worksheets/sheet4.xml'); // each client
        $this->assertStringContainsString('t="inlineStr"><is><t xml:space="preserve">=HYPERLINK(', $sheet);
        $this->assertStringNotContainsString('<f>', $sheet);
        $this->assertStringContainsString('<v>100000</v>', $sheet);
        $zip->close();
        unlink($file);
        $this->assertDatabaseHas('activity_logs', ['action' => 'exported', 'user_id' => $boss->id, 'description' => 'Service profitability report for 2026-12-01 to 2026-12-31 downloaded as Excel']);
    }

    public function test_each_role_only_opens_reports_on_records_it_may_see(): void
    {
        $this->week();
        $keys = fn () => collect($this->getJson('/api/reports')->assertOk()->json('reports'))->pluck('key')->all();
        $this->as('management');
        $this->assertCount(count(Reports::LIST), $keys());
        $this->as('operations');
        $this->assertSame([], array_intersect($keys(), ['financial', 'tax', 'commission', 'services']));
        foreach (['financial', 'tax', 'commission', 'services', 'nonsense'] as $key) {
            $this->getJson("/api/reports/$key")->assertNotFound();
        }
        $this->get('/api/reports/financial/excel')->assertNotFound();
        $this->assertArrayNotHasKey('Received from clients', $this->figures($this->get2('weekly')));
        $this->assertNotContains('Received', array_column($this->part($this->get2('county'), 'Each county')['columns'], 0));
        $this->assertNotContains('Earned', array_column($this->part($this->get2('consultants'), 'Each consultant')['columns'], 0));
        $this->as('finance');
        $this->assertContains('tax', $keys());
        $this->assertNotContains('sales', $keys());
        foreach (['consultant', 'digital_marketing'] as $role) {
            $this->as($role);
            $this->getJson('/api/reports')->assertForbidden();
            $this->getJson('/api/reports/weekly')->assertForbidden();
        }
    }

    public function test_management_is_told_once_when_a_report_is_ready(): void
    {
        $boss = $this->user('management');
        $other = $this->user('operations');
        $this->assertSame(2, app(Reports::class)->announce());
        $this->assertSame(0, app(Reports::class)->announce());
        $run = ReportRun::where('key', 'weekly')->firstOrFail();
        $this->assertSame(['2026-12-07', '2026-12-13'], [$run->from_on->toDateString(), $run->to_on->toDateString()]);
        $this->assertSame(0, DB::table('alerts')->where('user_id', $other->id)->count());
        $this->actingAs($boss);
        $alerts = $this->getJson('/api/alerts')->assertOk()->json('data');
        $this->assertCount(2, $alerts);
        $this->assertContains("/reports?run={$run->id}", array_column($alerts, 'link'));
        $this->getJson("/api/reports/runs/{$run->id}")->assertOk()->assertJson(['key' => 'weekly', 'from_on' => '2026-12-07']);
        $this->travelTo('2026-12-21 07:00:00');
        $this->assertSame(1, app(Reports::class)->announce());
    }

    public function test_placements_are_private_and_can_be_erased(): void
    {
        $this->as('operations');
        [$c, $d] = [$this->client(), $this->client('Other')];
        $body = ['client_id' => $c->id, 'name' => 'Private Person', 'phone' => '0711222333', 'job_title' => 'Barber', 'started_on' => '2024-01-01'];
        $this->postJson('/api/placements', $body + ['project_id' => $this->project($d)->id])->assertStatus(422);
        $id = $this->postJson('/api/placements', $body)->assertCreated()->json('id');
        $this->putJson("/api/placements/$id", ['left_on' => '2023-01-01'] + $body)->assertStatus(422);
        $this->putJson("/api/placements/$id", ['left_on' => '2024-06-01'] + $body)->assertOk();
        $this->assertCount(1, $this->getJson('/api/placements?state=left')->json('data'));
        $this->assertStringNotContainsString('Private Person', json_encode($this->get2('recruitment?from=2024-01-01&to=2024-12-31')));
        $this->assertStringNotContainsString('Private Person', DB::table('activity_logs')->get()->toJson());
        $this->as('business_development');
        $this->getJson('/api/placements')->assertForbidden();
        $people = app(PersonalData::class);
        $this->assertSame('placement', $people->search('0711 222 333')[0]['type']);
        $this->assertStringContainsString('Barber', json_encode($people->export($p = Placement::find($id))));
        $rule = \App\Models\RetentionRule::where('key', 'placements')->firstOrFail();
        $this->assertSame([$id], app(\App\Services\Retention::class)->due($rule)->pluck('id')->all());
        $people->erase($p, 'Asked');
        $this->assertSame(['Erased person', null], [$p->refresh()->name, $p->phone]);
        $this->as('management');
        $this->assertEquals(1, $this->figures($this->get2('recruitment?from=2024-01-01&to=2024-12-31'))['People placed']);
    }
}
