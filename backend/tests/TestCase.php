<?php

namespace Tests;

use App\Models\Client;
use App\Models\Consultant;
use App\Models\Project;
use App\Models\Role;
use App\Models\ServiceCategory;
use App\Models\Specialisation;
use App\Models\User;
use App\Services\Onboarding;
use Database\Seeders\ReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected string $seeder = ReferenceSeeder::class;

    protected bool $seed = true;

    protected function user(string $role, array $extra = []): User
    {
        static $n = 0;
        $n++;

        return User::create($extra + ['name' => ucfirst($role)." $n", 'email' => "$role$n@example.test", 'password' => 'Correct-horse-1',
            'role_id' => Role::where('key', $role)->value('id'), 'two_factor_confirmed_at' => now()]);
    }

    protected function as(string $role): User
    {
        $user = $this->user($role);
        $this->actingAs($user);

        return $user;
    }

    protected function client(string $name = 'Test Salon'): Client
    {
        $client = Client::create(['name' => $name, 'category' => 'salon', 'status' => 'onboarding']);
        app(Onboarding::class)->start($client);

        return $client;
    }

    protected function project(?Client $client = null, array $extra = []): Project
    {
        return Project::create($extra + ['client_id' => ($client ?? $this->client())->id, 'name' => 'Test project', 'status' => 'in_progress',
            'service_category_id' => ServiceCategory::value('id'), 'contract_value' => 500000, 'budget' => 300000,
            'start_date' => now(), 'due_date' => now()->addMonth()]);
    }

    protected function activeConsultant(): Consultant
    {
        $user = $this->user('consultant');
        $c = Consultant::create(['name' => $user->name, 'email' => $user->email, 'user_id' => $user->id, 'status' => 'active',
            'availability' => 'available', 'national_id' => '12345678']);
        $c->specialisations()->sync([Specialisation::value('id')]);

        return $c;
    }

    protected function assign(Project $project, Consultant $c, int $allocation = 50): void
    {
        $project->assignments()->create(['consultant_id' => $c->id, 'allocation' => $allocation]);
    }
}
