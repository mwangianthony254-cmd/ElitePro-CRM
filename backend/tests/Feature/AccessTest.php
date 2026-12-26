<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Document;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AccessTest extends TestCase
{
    private const SPA = ['Origin' => 'http://127.0.0.1:5173'];

    public function test_every_data_route_rejects_guests(): void
    {
        foreach (['me', 'dashboard', 'lookups', 'clients', 'leads', 'projects', 'consultants', 'documents', 'documents/1/download', 'invoices', 'admin/users', 'admin/audit'] as $path) {
            $this->getJson("/api/$path")->assertUnauthorized();
        }
    }

    public function test_a_forwarded_address_is_believed_only_with_the_shared_key(): void
    {
        $this->app['router']->get('/api/_address', fn (\Illuminate\Http\Request $r) => [$r->ip(), $r->isSecure(), $r->headers->has('X-Sak-Proxy-Key')])->middleware('api');
        $from = fn (array $more) => $this->getJson('http://localhost/api/_address', $more + ['X-Forwarded-For' => '41.90.1.2', 'X-Forwarded-Proto' => 'https']);
        $from([])->assertExactJson(['127.0.0.1', false, false]);
        $from(['X-Sak-Proxy-Key' => ''])->assertExactJson(['127.0.0.1', false, false]);
        config(['sak.proxy_key' => str_repeat('k', 40)]);
        $from(['X-Sak-Proxy-Key' => 'wrong'])->assertExactJson(['127.0.0.1', false, false]);
        $from(['X-Sak-Proxy-Key' => str_repeat('k', 40)])->assertExactJson(['41.90.1.2', true, false]);
        $from([])->assertExactJson(['127.0.0.1', false, false]);
    }

    public function test_answers_and_downloads_are_never_stored(): void
    {
        $never = fn ($r) => $this->assertEqualsCanonicalizing(['no-store', 'private'], explode(', ', $r->headers->get('Cache-Control')));
        $never($this->getJson('/api/me')->assertUnauthorized());
        $this->as('management');
        $never($this->getJson('/api/me')->assertOk());
        $never($this->get('/api/reports/weekly/pdf?from=2026-12-14&to=2026-12-20')->assertOk());
    }

    public function test_roles_only_reach_their_own_modules(): void
    {
        $matrix = [
            'business_development' => ['leads' => 200, 'clients' => 200, 'consultants' => 403, 'invoices' => 403, 'admin/users' => 403, 'admin/audit' => 403],
            'operations' => ['leads' => 200, 'projects' => 200, 'consultants' => 200, 'invoices' => 403, 'admin/users' => 403],
            'finance' => ['invoices' => 200, 'leads' => 403, 'consultants' => 403, 'admin/roles' => 403],
            'management' => ['dashboard' => 200, 'invoices' => 200, 'admin/audit' => 200, 'admin/users' => 403],
            'consultant' => ['projects' => 200, 'clients' => 200, 'dashboard' => 403, 'leads' => 403, 'consultants' => 403, 'engagements' => 403, 'assessments' => 403, 'invoices' => 403, 'admin/lists/departments' => 403],
            'super_admin' => ['dashboard' => 200, 'admin/users' => 200, 'admin/audit' => 200, 'invoices' => 200],
        ];
        foreach ($matrix as $role => $paths) {
            $this->as($role);
            foreach ($paths as $path => $status) {
                $this->assertSame($status, $this->getJson("/api/$path")->status(), "$role on $path");
            }
        }
    }

    public function test_view_rights_do_not_allow_changes(): void
    {
        $client = $this->client();
        $project = $this->project($client);
        $this->as('finance');
        $this->deleteJson("/api/clients/{$client->id}")->assertForbidden();
        $this->patchJson("/api/projects/{$project->id}/status", ['status' => 'cancelled'])->assertForbidden();
        $this->as('business_development');
        $this->postJson("/api/projects/{$project->id}/tasks", ['title' => 'x', 'priority' => 'low'])->assertForbidden();
    }

    public function test_consultant_sees_only_assigned_projects_clients_and_files(): void
    {
        Storage::fake('local');
        $mine = $this->project($this->client('Mine'));
        $other = $this->project($this->client('Other'));
        $c = $this->activeConsultant();
        $this->assign($mine, $c);

        $this->as('operations');
        $file = fn () => UploadedFile::fake()->createWithContent('plan.txt', 'hello');
        $upload = fn (array $d) => $this->postJson('/api/documents', $d + ['title' => 'Plan', 'category' => 'project_report', 'file' => $file()])->assertCreated()->json('id');
        $mineDoc = $upload(['project_id' => $mine->id]);
        $otherDoc = $upload(['project_id' => $other->id]);
        $clientDoc = $upload(['client_id' => $mine->client_id]);
        $contract = $upload(['project_id' => $mine->id, 'category' => 'client_contract']);

        $this->actingAs($c->user);
        $this->getJson('/api/projects')->assertJsonCount(1, 'data')->assertJsonMissing(['contract_value' => 500000]);
        $this->getJson("/api/projects/{$mine->id}")->assertOk()->assertJsonMissingPath('contract_value')->assertJsonMissingPath('budget');
        $this->getJson("/api/projects/{$other->id}")->assertNotFound();
        $this->postJson("/api/projects/{$other->id}/comments", ['body' => 'hi'])->assertNotFound();
        $this->getJson('/api/clients')->assertJsonCount(1, 'data');
        $this->getJson("/api/clients/{$mine->client_id}")->assertOk()->assertJsonMissingPath('invoices')->assertJsonMissingPath('projects.0.contract_value');
        $this->getJson("/api/clients/{$other->client_id}")->assertNotFound();

        $this->getJson('/api/documents')->assertJsonCount(1, 'data');
        $this->get("/api/documents/$mineDoc/download")->assertOk();
        foreach ([$otherDoc, $clientDoc, $contract] as $id) {
            $this->getJson("/api/documents/$id/download")->assertNotFound();
        }
        $this->getJson('/api/lookups')->assertJsonPath('staff', []);
    }

    public function test_leaving_a_project_ends_access(): void
    {
        $p = $this->project();
        $c = $this->activeConsultant();
        $this->assign($p, $c);
        $this->actingAs($c->user)->getJson("/api/projects/{$p->id}")->assertOk();
        $this->as('operations');
        $this->deleteJson("/api/projects/{$p->id}/team/{$p->assignments()->first()->id}")->assertOk();
        $this->actingAs($c->user)->getJson("/api/projects/{$p->id}")->assertNotFound();
    }

    public function test_consultant_can_only_update_own_tasks(): void
    {
        $p = $this->project();
        $c = $this->activeConsultant();
        $this->assign($p, $c);
        $own = $p->tasks()->create(['title' => 'Own', 'assignee_id' => $c->user_id]);
        $not = $p->tasks()->create(['title' => 'Not own']);
        $foreign = $this->project()->tasks()->create(['title' => 'Foreign', 'assignee_id' => $c->user_id]);
        $this->actingAs($c->user);
        $this->patchJson("/api/projects/{$p->id}/tasks/{$own->id}", ['status' => 'done', 'title' => 'Hacked'])->assertOk();
        $this->assertSame(['Own', 'done', 100], array_values($own->fresh()->only('title', 'status', 'progress')));
        $this->patchJson("/api/projects/{$p->id}/tasks/{$not->id}", ['status' => 'done'])->assertForbidden();
        $this->patchJson("/api/projects/{$p->id}/tasks/{$foreign->id}", ['status' => 'done'])->assertNotFound();
        $this->putJson("/api/projects/{$p->id}/tasks/{$own->id}", ['title' => 'x', 'priority' => 'low'])->assertForbidden();
    }

    public function test_personal_consultant_data_is_encrypted_and_restricted(): void
    {
        $c = $this->activeConsultant();
        $this->assertStringNotContainsString('12345678', $c->getRawOriginal('national_id') ?? $c->getAttributes()['national_id']);
        $this->as('operations');
        $this->getJson("/api/consultants/{$c->id}")->assertJsonPath('national_id', '12345678');
        $this->getJson('/api/consultants')->assertJsonMissingPath('data.0.national_id');

        $role = Role::firstWhere('key', 'operations');
        $role->permissions()->detach($role->permissions()->where('key', 'consultants.view_sensitive')->value('permissions.id'));
        $this->as('operations');
        $this->getJson("/api/consultants/{$c->id}")->assertOk()->assertJsonMissingPath('national_id');
        $c->update(['national_id' => '87654321']);
        $this->assertStringNotContainsString('87654321', json_encode(ActivityLog::where('subject_type', 'consultant')->get()));
    }

    public function test_sign_in_two_factor_and_replay_protection(): void
    {
        $g = new Google2FA;
        $secret = $g->generateSecretKey(32);
        $user = $this->user('super_admin', ['two_factor_secret' => $secret, 'two_factor_recovery_codes' => [hash('sha256', 'abcde-12345')]]);
        $login = fn (string $p = 'Correct-horse-1') => $this->withHeaders(self::SPA)->postJson('/api/login', ['email' => $user->email, 'password' => $p]);

        $login('wrong')->assertUnprocessable();
        $login()->assertOk()->assertExactJson(['two_factor' => true]);
        $this->assertGuest('web');
        $code = $g->getCurrentOtp($secret);
        $this->postJson('/api/login/challenge', ['code' => '000000'])->assertUnprocessable();
        $this->postJson('/api/login/challenge', ['code' => $code])->assertOk()->assertJsonPath('email', $user->email);
        $this->postJson('/api/logout')->assertNoContent();

        $this->app['auth']->forgetGuards();
        $login()->assertOk();
        $this->postJson('/api/login/challenge', ['code' => $code])->assertUnprocessable();
        $this->postJson('/api/login/challenge', ['code' => 'ABCDE-12345'])->assertOk();
        $this->assertSame([], $user->fresh()->two_factor_recovery_codes);
        $this->assertTrue(ActivityLog::where('action', 'login_failed')->exists());
    }

    public function test_privileged_roles_must_enrol_two_factor_first(): void
    {
        config(['sak.enforce_two_factor' => true]);
        $user = $this->user('finance', ['two_factor_confirmed_at' => null]);
        $this->actingAs($user);
        $this->getJson('/api/invoices')->assertForbidden()->assertJsonPath('code', 'two_factor_setup');
        $secret = $this->postJson('/api/two-factor/setup')->assertOk()->json('secret');
        $this->postJson('/api/two-factor/confirm', ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertOk()->assertJsonCount(8, 'recovery_codes');
        $this->getJson('/api/invoices')->assertOk();
        $this->postJson('/api/two-factor/setup')->assertConflict();
    }

    public function test_sign_in_attempts_are_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->withHeaders(self::SPA)->postJson('/api/login', ['email' => 'a@example.test', 'password' => 'x'])->assertUnprocessable();
        }
        $this->postJson('/api/login', ['email' => 'a@example.test', 'password' => 'x'])->assertTooManyRequests();
    }

    public function test_deactivated_people_lose_access_and_passwords_can_be_set_by_link(): void
    {
        $user = $this->user('finance');
        $this->withHeaders(self::SPA)->postJson('/api/reset-password', ['token' => Password::createToken($user), 'email' => $user->email, 'password' => 'short', 'password_confirmation' => 'short'])->assertUnprocessable();
        $this->postJson('/api/reset-password', ['token' => Password::createToken($user), 'email' => $user->email, 'password' => 'A-much-longer-1', 'password_confirmation' => 'A-much-longer-1'])->assertOk();
        $user->fresh()->update(['active' => false]);
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'A-much-longer-1'])->assertUnprocessable();
        $this->withHeaders(self::SPA)->actingAs($user->fresh())->getJson('/api/invoices')->assertUnauthorized();
    }

    public function test_last_super_admin_is_protected_and_role_changes_are_logged(): void
    {
        $admin = $this->as('super_admin');
        $finance = Role::firstWhere('key', 'finance');
        $this->putJson("/api/admin/users/{$admin->id}", ['name' => 'A', 'email' => $admin->email, 'role_id' => $finance->id, 'active' => true])->assertUnprocessable();
        $this->putJson('/api/admin/roles/'.$admin->role_id, ['requires_two_factor' => false, 'permission_ids' => []])->assertUnprocessable();
        $this->putJson("/api/admin/roles/{$finance->id}", ['requires_two_factor' => true, 'permission_ids' => []])->assertOk();
        $this->assertTrue(ActivityLog::where('action', 'permissions_changed')->where('user_id', $admin->id)->exists());
        $this->assertFalse(User::find($this->user('finance')->id)->hasPermission('finance.view'));
    }

    public function test_uploads_reject_unsafe_files_and_store_privately(): void
    {
        Storage::fake('local');
        $this->as('operations');
        $client = $this->client();
        $send = fn ($file) => $this->postJson('/api/documents', ['title' => 'T', 'category' => 'other', 'client_id' => $client->id, 'file' => $file]);
        $send(UploadedFile::fake()->createWithContent('x.php', '<?php echo 1;'))->assertUnprocessable();
        $send(UploadedFile::fake()->create('big.pdf', 21000, 'application/pdf'))->assertUnprocessable();
        $id = $send(UploadedFile::fake()->createWithContent('ok.txt', 'v1'))->assertCreated()->assertJsonMissingPath('latest_version.path')->json('id');
        $this->postJson("/api/documents/$id/versions", ['file' => UploadedFile::fake()->createWithContent('ok.txt', 'v2')])->assertOk()->assertJsonCount(2, 'versions');
        $this->assertSame('v2', $this->get("/api/documents/$id/download")->streamedContent());
        $this->assertSame('v1', $this->get("/api/documents/$id/download/1")->streamedContent());
        $this->assertStringStartsWith('documents/', Document::find($id)->latestVersion->path);
        $this->assertSame(2, ActivityLog::where('action', 'downloaded')->count());
    }
}
