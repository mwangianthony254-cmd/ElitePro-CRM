<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ContentItem;
use App\Models\MarketingAccount;
use App\Models\MarketingLink;
use App\Notifications\MarketingMail;
use App\Services\Marketing;
use App\Services\PersonalData;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MarketingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Notification::fake();
        $this->travelTo('2026-12-16 10:00:00'); // Wednesday
    }

    private function account(array $extra = [], ?array $quotas = null): int
    {
        return $this->postJson('/api/marketing', $extra + ['name' => 'Glow Instagram', 'starts_on' => '2026-12-14', 'channels' => ['instagram', 'tiktok'], 'client_approves' => false,
            'quotas' => $quotas ?? [['channel' => 'instagram', 'kind' => 'post', 'quantity' => 3, 'per' => 'day'], ['channel' => 'instagram', 'kind' => 'story', 'quantity' => 5, 'per' => 'day'], ['channel' => 'tiktok', 'kind' => 'video', 'quantity' => 2, 'per' => 'week']]])->assertCreated()->json('id');
    }

    private function item(int $account, array $extra = []): int
    {
        return $this->postJson("/api/marketing/$account/content", $extra + ['channel' => 'instagram', 'kind' => 'post', 'title' => 'New braids', 'caption' => 'Book today', 'planned_at' => '2026-12-15T10:00', 'quantity' => 1, 'shows_people' => false])->assertCreated()->json('id');
    }

    public function test_promised_planned_and_published_content_is_compared(): void
    {
        $this->as('management');
        $id = $this->account();
        // Wednesday to Sunday: three posts and one entry of five stories a day, and two videos.
        $this->assertSame(5 * 3 + 5 + 2, $this->postJson("/api/marketing/$id/fill", ['week' => '2026-12-14'])->assertOk()->json('added'));
        $this->assertSame(0, $this->postJson("/api/marketing/$id/fill", ['week' => '2026-12-14'])->json('added'));
        $publish = fn (string $kind, string $day, int $n, int $quantity = 1) => MarketingAccount::find($id)->items()->create(['channel' => $kind === 'video' ? 'tiktok' : 'instagram', 'kind' => $kind, 'title' => 'Done', 'planned_at' => "$day 09:00:00", 'quantity' => $quantity])->update(['status' => 'published', 'published_quantity' => $n]);
        // Monday had one post too many, Tuesday two too few; the extra one does not make up for it.
        foreach ([1, 2, 3, 4] as $x) {
            $publish('post', '2026-12-14', 1);
        }
        $publish('post', '2026-12-15', 1);
        $publish('story', '2026-12-14', 8, 8);
        $publish('story', '2026-12-15', 3, 5);
        $publish('video', '2026-12-15', 1);
        $d = collect($this->getJson("/api/marketing/$id/content?from=2026-12-14&to=2026-12-20")->assertOk()->json('delivery'))->keyBy('kind');
        $this->assertEquals([21, 20, 5, 6, 2], [$d['post']['promised'], $d['post']['planned'], $d['post']['published'], $d['post']['due'], $d['post']['behind']]);
        $this->assertEquals([35, 38, 11, 10, 2], [$d['story']['promised'], $d['story']['planned'], $d['story']['published'], $d['story']['due'], $d['story']['behind']]);
        $this->assertEquals([2, 3, 1, 0, 0], [$d['video']['promised'], $d['video']['planned'], $d['video']['published'], $d['video']['due'], $d['video']['behind']]);
        $this->assertEquals(['promised' => 58, 'published' => 4 + 8 + 1, 'behind' => 4], $this->getJson('/api/marketing')->json('data.0.week'));
        // What is skipped no longer counts as planned.
        $i = ContentItem::where('status', 'draft')->where('kind', 'post')->value('id');
        $this->postJson("/api/marketing/$id/content/$i/skip", ['reason' => 'Public holiday'])->assertNoContent();
        $this->assertEquals(19, $this->getJson("/api/marketing/$id/content?from=2026-12-14&to=2026-12-20")->json('delivery.0.planned'));
        $this->getJson("/api/marketing/$id/content?from=2026-01-01&to=2026-12-20")->assertStatus(422);
    }

    public function test_one_person_prepares_and_another_approves(): void
    {
        $maker = $this->user('digital_marketing');
        $boss = $this->user('management');
        $this->actingAs($maker);
        $a = $this->account();
        $i = $this->item($a, ['caption' => null]);
        $this->postJson("/api/marketing/$a/content/submit", ['ids' => [$i]])->assertStatus(422); // nothing to look at
        $this->putJson("/api/marketing/$a/content/$i", $body = ['channel' => 'instagram', 'kind' => 'post', 'topic' => 'testimonial', 'title' => 'New braids', 'caption' => 'She loves it', 'planned_at' => '2026-12-15T10:00', 'quantity' => 1, 'shows_people' => true])->assertOk();
        $this->postJson("/api/marketing/$a/content/submit", ['ids' => [$i]])->assertStatus(422)->assertJsonFragment(['form' => ['Say how the people in "New braids" agreed to be shown.']]);
        $this->putJson("/api/marketing/$a/content/$i", $body += ['permission_note' => 'Signed form of 1 December'])->assertOk();
        $this->postJson("/api/marketing/$a/content/$i/publish", ['published_at' => '2026-12-15T11:00', 'published_quantity' => 1, 'url' => 'https://instagram.com/p/1'])->assertStatus(422);
        $this->postJson("/api/marketing/$a/content/submit", ['ids' => [$i]])->assertOk();
        $this->postJson("/api/marketing/$a/content/$i/decide", ['decision' => 'approved'])->assertStatus(422);
        $this->assertSame(1, DB::table('alerts')->where('user_id', $boss->id)->count());
        $this->actingAs($boss);
        $this->postJson("/api/marketing/$a/content/$i/decide", ['decision' => 'changes'])->assertStatus(422);
        $this->postJson("/api/marketing/$a/content/$i/decide", ['decision' => 'approved'])->assertOk()->assertJson(['status' => 'approved', 'decided_by' => $boss->name]);
        $this->actingAs($maker);
        // Moving the time keeps the approval, changing the words does not.
        $this->putJson("/api/marketing/$a/content/$i", ['planned_at' => '2026-12-15T16:00'] + $body)->assertOk()->assertJson(['status' => 'approved']);
        $this->putJson("/api/marketing/$a/content/$i", ['caption' => 'Something else'] + $body)->assertOk()->assertJson(['status' => 'draft', 'decided_by' => null]);
        $this->postJson("/api/marketing/$a/content/submit", ['ids' => [$i]])->assertOk();
        $this->actingAs($boss)->postJson("/api/marketing/$a/content/$i/decide", ['decision' => 'approved'])->assertOk();
        // A new picture also needs a new answer.
        $this->actingAs($maker)->post("/api/marketing/$a/content/$i/files", ['file' => UploadedFile::fake()->image('a.jpg')], ['Accept' => 'application/json'])->assertOk()->assertJson(['status' => 'draft']);
        $this->postJson("/api/marketing/$a/content/submit", ['ids' => [$i]])->assertOk();
        $this->actingAs($boss)->postJson("/api/marketing/$a/content/$i/decide", ['decision' => 'approved'])->assertOk();
        $this->actingAs($maker);
        $done = ['published_at' => '2026-12-15T11:00', 'published_quantity' => 1];
        $this->postJson("/api/marketing/$a/content/$i/publish", $done)->assertStatus(422); // no proof
        $this->postJson("/api/marketing/$a/content/$i/publish", ['url' => 'javascript:alert(1)'] + $done)->assertStatus(422);
        $this->postJson("/api/marketing/$a/content/$i/publish", ['published_at' => '2026-12-17T11:00', 'url' => 'https://x.test'] + $done)->assertStatus(422);
        $this->post("/api/marketing/$a/content/$i/publish", $done + ['file' => UploadedFile::fake()->image('proof.png')], ['Accept' => 'application/json'])->assertOk()->assertJson(['status' => 'published', 'files' => [['proof' => false], ['proof' => true]]]);
        $this->putJson("/api/marketing/$a/content/$i", $body)->assertStatus(422);
        $this->deleteJson("/api/marketing/$a/content/$i")->assertStatus(422);
        $file = DB::table('documents')->where('title', 'like', 'Proof%')->value('id');
        $this->get("/api/marketing/$a/content/$i/files/$file")->assertOk();
    }

    public function test_the_client_approves_on_a_private_page(): void
    {
        $boss = $this->as('management');
        $c = $this->client();
        $contact = $c->contacts()->create(['name' => 'Owner', 'email' => 'owner@example.test', 'is_primary' => true]);
        $stranger = $this->client('Other')->contacts()->create(['name' => 'Stranger', 'email' => 's@example.test']);
        $this->postJson('/api/marketing', ['name' => 'X', 'starts_on' => '2026-12-14', 'channels' => ['instagram'], 'client_approves' => true, 'quotas' => []])->assertStatus(422);
        $a = $this->account(['client_id' => $c->id, 'client_approves' => true]);
        [$i, $draft] = [$this->item($a), $this->item($a, ['title' => 'Secret draft'])];
        $this->postJson("/api/marketing/$a/links", ['client_contact_id' => $stranger->id, 'email' => false])->assertStatus(422);
        $this->postJson("/api/marketing/$a/links", ['client_contact_id' => $contact->id, 'email' => false])->assertOk();
        $this->postJson("/api/marketing/$a/content/submit", ['ids' => [$i]])->assertOk();
        app()->terminate();
        Notification::assertSentOnDemand(MarketingMail::class, fn ($m) => $m->waiting === 1);
        $token = MarketingLink::sole()->token;
        $url = "/api/public/marketing/$token";
        $this->actingAs($boss, 'web')->postJson("$url/content/$i/decide", ['decision' => 'approved'])->assertStatus(422);
        // Staff may record an answer given another way, but must say whose it was.
        $this->postJson("/api/marketing/$a/content/$i/decide", ['decision' => 'approved'])->assertStatus(422)->assertJsonValidationErrors('client_contact_id');
        auth()->forgetGuards();
        $page = $this->getJson($url)->assertOk();
        $this->assertSame([$i], collect($page->json('items'))->pluck('id')->all());
        $this->assertStringNotContainsString('Secret draft', $page->content());
        $this->postJson("$url/content/$draft/decide", ['decision' => 'approved'])->assertStatus(422);
        $this->postJson("$url/content/$i/decide", ['decision' => 'changes'])->assertStatus(422);
        $this->postJson("$url/content/$i/decide", ['decision' => 'changes', 'note' => 'Use our new logo'])->assertOk();
        $this->postJson("$url/content/$i/decide", ['decision' => 'approved'])->assertStatus(422);
        $this->assertSame(['changes', $contact->id, null], [($x = ContentItem::find($i))->status, $x->client_contact_id, $x->decided_by]);
        $this->assertStringNotContainsString($token, DB::table('activity_logs')->get()->toJson());
        $this->getJson('/api/public/marketing/'.str_repeat('a', 43))->assertNotFound();
        // Erasing the contact stops the page and removes their words.
        $c->contacts()->create(['name' => 'Second', 'is_primary' => false]);
        app(PersonalData::class)->erase($contact->refresh(), 'Asked');
        $this->getJson($url)->assertNotFound();
        $this->assertNull(ContentItem::find($i)->decision_note);
    }

    public function test_people_only_reach_the_accounts_they_work_on(): void
    {
        $mine = $this->activeConsultant();
        $other = $this->activeConsultant();
        $this->as('management');
        $a = $this->account(['consultant_id' => $mine->id]);
        $b = $this->account(['name' => 'Theirs', 'consultant_id' => $other->id]);
        $staff = $this->user('operations');
        $this->postJson('/api/marketing', ['name' => 'X', 'starts_on' => '2026-12-14', 'channels' => ['instagram'], 'client_approves' => false, 'quotas' => [], 'consultant_id' => $mine->id, 'user_id' => $staff->id])->assertStatus(422);
        $foreign = $this->item($b);
        $this->actingAs($mine->user);
        $this->assertSame([$a], collect($this->getJson('/api/marketing')->json('data'))->pluck('id')->all());
        $i = $this->item($a);
        $this->getJson("/api/marketing/$a")->assertOk()->assertJson(['can_manage' => false, 'links' => [], 'contacts' => []]);
        foreach (["marketing/$b", "marketing/$b/content?from=2026-12-14&to=2026-12-20", "marketing/$b/waiting"] as $path) {
            $this->getJson("/api/$path")->assertNotFound();
        }
        $this->putJson("/api/marketing/$a/content/$foreign", ['channel' => 'instagram', 'kind' => 'post', 'title' => 'Mine now', 'planned_at' => '2026-12-15T10:00', 'quantity' => 1, 'shows_people' => false])->assertNotFound();
        $this->postJson("/api/marketing/$a/content/submit", ['ids' => [$foreign]])->assertStatus(422);
        $this->postJson("/api/marketing/$a/content/$i/decide", ['decision' => 'approved'])->assertForbidden();
        $this->putJson("/api/marketing/$a", [])->assertForbidden();
        $this->getJson('/api/marketing/options')->assertForbidden();
        $this->as('business_development');
        $this->getJson("/api/marketing/$a")->assertOk();
        $this->postJson("/api/marketing/$a/content", [])->assertForbidden();
        $this->as('finance');
        $this->getJson('/api/marketing')->assertForbidden();
        // The marketing team works here and nowhere else.
        $this->as('digital_marketing');
        $this->getJson("/api/marketing/$b")->assertOk();
        foreach (['clients', 'leads', 'invoices', 'projects', 'consultants'] as $path) {
            $this->getJson("/api/$path")->assertForbidden();
        }
    }

    public function test_results_cannot_be_counted_twice_and_reach_the_report(): void
    {
        $this->as('management');
        $a = $this->account();
        $body = ['channel' => 'instagram', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-07', 'reach' => 12000, 'leads' => 14, 'bookings' => 6, 'ad_spend' => 5000, 'ad_income' => 21000];
        $this->postJson("/api/marketing/$a/results", $body)->assertOk();
        $this->postJson("/api/marketing/$a/results", ['starts_on' => '2026-12-07', 'ends_on' => '2026-12-10'] + $body)->assertStatus(422);
        $this->postJson("/api/marketing/$a/results", ['ends_on' => '2026-12-30'] + $body)->assertStatus(422);
        $this->postJson("/api/marketing/$a/results", ['channel' => 'facebook'] + $body)->assertStatus(422);
        $this->postJson("/api/marketing/$a/results", ['channel' => 'tiktok', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-07'])->assertStatus(422);
        $this->postJson("/api/marketing/$a/campaigns", ['name' => 'Festive', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31', 'budget' => 30000])->assertOk();
        $campaign = DB::table('campaigns')->value('id');
        $this->postJson("/api/marketing/$a/results", ['campaign_id' => $campaign, 'ad_spend' => 1000, 'ad_income' => 0, 'reach' => 500] + $body)->assertOk()->assertJson(['spent' => [$campaign => 1000], 'spent_this_month' => 6000]);
        $report = $this->getJson('/api/reports/marketing?from=2026-12-01&to=2026-12-31')->assertOk()->json();
        $f = collect($report['parts'])->flatMap(fn ($p) => $p['figures'] ?? [])->pluck('value', 'name');
        // Two days have passed: six posts and ten stories, and no whole video yet.
        $this->assertEquals([16, 16, 12500, 6000, 3.5], [$f['Promised so far'], $f['Missing'], $f['Reach'], $f['Spent on adverts'], $f['Income for each shilling of adverts']]);
    }

    public function test_missing_content_is_reported_once_each_morning(): void
    {
        $boss = $this->as('management');
        $c = $this->activeConsultant();
        $a = $this->account(['consultant_id' => $c->id]);
        auth()->forgetGuards();
        $this->assertSame(1, app(Marketing::class)->remind());
        $this->assertSame(0, app(Marketing::class)->remind());
        $log = DB::table('activity_logs')->where('action', 'content_due')->sole();
        $this->assertSame('8 pieces of content for Glow Instagram were not published yesterday', $log->description);
        $this->assertEqualsCanonicalizing([$boss->id, $c->user_id], DB::table('alerts')->where('activity_log_id', $log->id)->pluck('user_id')->all());
        $this->actingAs($c->user);
        $this->assertSame("/marketing/$a", $this->getJson('/api/alerts')->json('data.0.link'));
        // Ending the account stops the reminders and the client's page.
        $this->actingAs($boss)->postJson("/api/marketing/$a/status", ['status' => 'ended'])->assertOk();
        $this->travel(1)->days();
        $this->assertSame(0, app(Marketing::class)->remind());
        $this->postJson("/api/marketing/$a/content", ['channel' => 'instagram', 'kind' => 'post', 'title' => 'Late', 'planned_at' => '2026-12-16T10:00', 'quantity' => 1, 'shows_people' => false])->assertStatus(422);
    }
}
