<?php

namespace Tests\Feature;

use App\Models\BusinessTier;
use App\Models\Client;
use App\Models\Consent;
use App\Models\Consultant;
use App\Models\Document;
use App\Models\Lead;
use App\Models\PrivacyNotice;
use App\Models\ServiceCategory;
use App\Models\Specialisation;
use App\Support\Kenya;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class NationalTest extends TestCase
{
    private function form(array $extra = []): array
    {
        return $extra + ['business_name' => 'Nakuru Glow', 'category' => 'salon', 'county' => 'Nakuru', 'town' => 'Naivasha', 'contact_name' => 'Ann', 'phone' => '0711 222 333',
            'email' => 'ann@example.test', 'service_ids' => [ServiceCategory::value('id')], 'challenges' => 'Staff turnover', 'source' => 'instagram', 'wants_contact' => true,
            'notice_read' => true, 'marketing_phone' => true];
    }

    public function test_a_public_enquiry_becomes_one_profile_from_prospect_to_client(): void
    {
        $busy = $this->user('business_development');
        Lead::create(['business_name' => 'Old', 'contact_name' => 'Old', 'source' => 'phone', 'assigned_to' => $busy->id]);
        $seller = $this->user('business_development');
        $this->postJson('/api/public/business', $this->form())->assertCreated()->assertExactJson(['message' => 'Received']);

        $client = Client::firstOrFail();
        $lead = Lead::latest('id')->first();
        $this->assertSame(['prospect', 'Naivasha', null], [$client->status, $client->town, $client->client_since]);
        $this->assertSame([$client->id, null, 'instagram', $seller->id], [$lead->business_id, $lead->client_id, $lead->source, $lead->assigned_to]);
        $this->assertSame(0, $client->onboardingSteps()->count());
        $this->assertEqualsCanonicalizing(['privacy_notice', 'marketing_phone'], Consent::where('subject_type', 'client_contact')->pluck('purpose')->all());

        $this->actingAs($seller);
        $this->getJson('/api/alerts')->assertJsonPath('data.0.text', 'New enquiry from Nakuru Glow, Nakuru')->assertJsonPath('data.0.link', "/leads?view=list&open={$lead->id}");
        $this->getJson('/api/dashboard')->assertJsonPath('kpis.total_clients', 0);
        $this->postJson("/api/leads/{$lead->id}/convert", ['category' => 'salon'])->assertCreated()->assertJsonPath('id', $client->id)->assertJsonPath('status', 'onboarding');
        $this->assertSame([1, 1, 11], [Client::count(), $client->contacts()->count(), $client->onboardingSteps()->count()]);
        $this->assertNotNull($client->fresh()->client_since);
        $this->getJson('/api/dashboard')->assertJsonPath('kpis.total_clients', 1);
        $this->assertDatabaseMissing('alerts', ['user_id' => $busy->id]);
    }

    public function test_public_forms_never_change_or_reveal_existing_records(): void
    {
        $client = $this->client('Real Name');
        $client->contacts()->create(['name' => 'Ann', 'phone' => '+254711222333', 'is_primary' => true]);
        $first = $this->postJson('/api/public/business', $this->form(['business_name' => 'Changed Name']))->assertCreated();
        $this->assertSame('Real Name', $client->fresh()->name);
        $this->assertSame([1, $client->id], [Client::count(), Lead::first()->business_id]);
        $new = $this->postJson('/api/public/business', $this->form(['phone' => '0799 000 111', 'email' => null, 'wants_contact' => false]))->assertCreated();
        $this->assertSame($first->json(), $new->json());
        $this->assertSame([2, 1], [Client::count(), Lead::count()]);

        $this->postJson('/api/public/business', $this->form(['phone' => '0799 000 222', 'company_fax' => 'spam']))->assertCreated();
        $this->assertSame(2, Client::count());
        $this->postJson('/api/public/business', $this->form(['notice_read' => false, 'county' => 'Atlantis']))->assertJsonValidationErrors(['notice_read', 'county']);
        $this->getJson('/api/clients')->assertUnauthorized();
        $this->postJson('/api/public/business', $this->form())->assertCreated();
        $this->postJson('/api/public/business', $this->form())->assertTooManyRequests();
    }

    public function test_forms_stay_closed_in_production_until_a_notice_is_published(): void
    {
        $this->app['env'] = 'production';
        $this->getJson('/api/public/options')->assertOk()->assertJsonPath('notices.clients', null);
        $this->postJson('/api/public/business', $this->form())->assertStatus(503);
        PrivacyNotice::where('audience', 'clients')->update(['version' => 1, 'published_at' => now()]);
        $this->postJson('/api/public/business', $this->form())->assertCreated();
        $this->assertNotNull(Consent::first()->privacy_notice_id);
    }

    public function test_consultants_apply_online_and_can_be_found_by_county(): void
    {
        Storage::fake('local');
        $ops = $this->user('operations');
        $skill = Specialisation::where('name', 'Advanced Facials')->value('id');
        $form = fn (array $extra = []) => $extra + ['name' => 'Zawadi', 'email' => 'zawadi@example.test', 'phone' => '+254700111222', 'title' => 'Facial trainer', 'county' => 'Kilifi',
            'counties_served' => ['Mombasa', 'Kilifi'], 'specialisation_ids' => [$skill], 'years_experience' => 6, 'experience' => 'Spa trainer', 'expected_fee' => 8000, 'fee_unit' => 'day',
            'cv' => UploadedFile::fake()->create('cv.pdf', 20, 'application/pdf'), 'source' => 'tiktok', 'notice_read' => '1', 'future_roles' => '1'];
        $json = ['Accept' => 'application/json'];
        $this->post('/api/public/consultant', $form(['cv' => UploadedFile::fake()->create('cv.exe', 5)]), $json)->assertJsonValidationErrors('cv');
        $a = $this->post('/api/public/consultant', $form(), $json)->assertCreated();
        $b = $this->post('/api/public/consultant', $form(['email' => 'ZAWADI@example.test', 'name' => 'Someone else']), $json)->assertCreated();
        $this->assertSame($a->json(), $b->json());

        $c = Consultant::sole();
        $this->assertSame(['Zawadi', 'applicant', 1], [$c->name, $c->status, Document::where('consultant_id', $c->id)->count()]);
        $this->assertEqualsCanonicalizing(['registration', 'application'], $c->onboardingSteps()->whereNotNull('completed_at')->pluck('key')->all());
        $this->actingAs($ops);
        $this->assertSame('New consultant application from Zawadi, Kilifi', $this->getJson('/api/alerts')->json('data.1.text'));
        $this->getJson('/api/consultants?county=Mombasa')->assertJsonPath('total', 1);
        $this->getJson('/api/consultants?county=Kisii')->assertJsonPath('total', 0);

        $body = ['specialisation_ids' => [$skill]] + $c->only('name', 'email', 'phone', 'title', 'county');
        $this->putJson("/api/consultants/{$c->id}", $body + ['kra_pin' => 'nonsense'])->assertJsonValidationErrors('kra_pin');
        $this->putJson("/api/consultants/{$c->id}", $body + ['kra_pin' => 'A123456789Z'])->assertOk()->assertJsonPath('kra_pin', 'A123456789Z');
        $this->assertDatabaseMissing('consultants', ['kra_pin' => 'A123456789Z']);
        $this->assertStringNotContainsString('A123456789Z', $this->getJson('/api/consultants')->content());
        $this->assertDatabaseMissing('activity_logs', ['subject_type' => 'consultant', 'description' => 'A123456789Z']);
        $this->as('super_admin');
        $this->assertStringNotContainsString('A123456789Z', $this->getJson('/api/admin/audit')->content());
    }

    public function test_businesses_are_mapped_tiered_and_counted_by_county(): void
    {
        $this->as('business_development');
        $base = ['name' => 'Kisii Cuts', 'category' => 'barbershop', 'status' => 'prospect', 'county' => 'Kisii'];
        $id = $this->postJson('/api/clients', $base + ['contact' => ['phone' => '0700000009'], 'map_location' => 'https://www.google.com/maps/place/X/@-0.70,34.70,17z/data=!3d-0.6817!4d34.7667'])
            ->assertCreated()->assertJsonPath('latitude', -0.6817)->json('id');
        $this->getJson("/api/clients/$id")->assertJsonPath('contacts.0.name', 'Name not known yet')->assertJsonPath('tier_suggestion.score', null)->assertJsonCount(0, 'onboarding_steps');
        $this->postJson('/api/clients', $base + ['map_location' => 'https://evil.test/@-0.7,34.7'])->assertJsonValidationErrors('map_location');
        $this->postJson('/api/clients', ['status' => 'onboarding'] + $base)->assertJsonValidationErrors('contact.name');

        $facts = ['employees' => 30, 'branches' => 6, 'price_level' => 'luxury', 'revenue_range' => 'over_3m'];
        $this->putJson("/api/clients/$id", $base + $facts)->assertOk();
        $s = $this->getJson("/api/clients/$id")->assertJsonPath('tier_suggestion.score', 100)->assertJsonPath('tier_id', null)->json('tier_suggestion');
        $this->assertSame('Tier 1', $s['tier']['name']);
        $this->putJson("/api/clients/$id", $base + ['tier_id' => $s['tier']['id']])->assertOk();

        $c = $this->activeConsultant();
        $c->update(['county' => 'Kisumu', 'counties_served' => ['Kisii', 'Kisumu']]);
        $d = $this->getJson('/api/businesses/coverage')->assertOk()->assertJsonCount(47, 'counties')->assertJsonPath('totals.prospects', 1)->assertJsonPath('totals.counties', 1)->json();
        $this->assertSame(['name' => 'Kisii', 'prospects' => 1, 'clients' => 0, 'consultants' => 1, 'businesses' => 1], collect($d['counties'])->firstWhere('name', 'Kisii'));
        $this->assertSame(1, collect($d['tiers'])->firstWhere('name', 'Tier 1')['value']);
        $this->getJson('/api/clients?kind=clients')->assertJsonPath('total', 0);
        $this->getJson('/api/clients?kind=prospects&county=Kisii&tier_id='.$s['tier']['id'])->assertJsonPath('total', 1);
        $this->putJson('/api/admin/tiers/'.$s['tier']['id'], [])->assertForbidden();

        $this->assign($this->project(Client::find($id)), $c);
        $this->actingAs($c->user);
        $this->getJson('/api/businesses/coverage')->assertForbidden();
        foreach (['/api/clients', "/api/clients/$id"] as $url) {
            $this->assertStringNotContainsString('revenue_range', $this->getJson($url)->assertOk()->content());
        }
        $this->as('super_admin');
        $tier = BusinessTier::where('name', 'Tier 2')->first();
        $this->putJson("/api/admin/tiers/{$tier->id}", ['name' => 'Premium', 'min_score' => 80, 'active' => true])->assertJsonValidationErrors('min_score');
        $this->putJson("/api/admin/tiers/{$tier->id}", ['name' => 'Premium', 'min_score' => 65, 'active' => true])->assertOk()->assertJsonPath('1.name', 'Premium');
    }

    public function test_map_locations_are_read_or_refused(): void
    {
        $this->assertSame([-1.2921, 36.8219], array_values(array_slice(Kenya::location('-1.2921, 36.8219'), 0, 2)));
        $this->assertSame('https://maps.app.goo.gl/abc', Kenya::location('https://maps.app.goo.gl/abc')['map_url']);
        $this->assertNull(Kenya::location('36.8219, -1.2921'));
        $this->assertNull(Kenya::location('javascript:alert(1)'));
        $this->assertNull(Kenya::location('http://www.google.com/maps'));
        $this->assertCount(47, array_unique(Kenya::COUNTIES));
    }
}