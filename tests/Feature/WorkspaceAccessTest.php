<?php

namespace Tests\Feature;

use App\Domain\Workspace\Access;
use App\Models\Company;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class WorkspaceAccessTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sanctum.stateful' => ['localhost']]);
        $this->withHeader('Origin', 'http://localhost');
    }

    public function test_login_rotates_session_and_logout_revokes_access(): void
    {
        [$company, $owner] = $this->workspace('owner');
        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->withSession(['probe' => 'old']);
        $before = session()->getId();
        $this->postJson('/login', ['email' => $owner->email, 'password' => 'Test-only long password 1!'])->assertNoContent();
        $this->assertNotSame($before, session()->getId());
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.company.id', $company->id)->assertJsonPath('data.roles.0', 'owner');
        $this->postJson('/logout')->assertNoContent();
        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $owner->id, 'event' => 'auth.logout']);
    }

    public function test_viewer_cannot_modify_settings_manage_users_or_switch_into_another_company(): void
    {
        [$own, $viewer] = $this->workspace('viewer');
        [$other, $otherOwner] = $this->workspace('owner');
        $this->actingAs($viewer, 'web');
        $this->getJson('/api/v1/settings')->assertOk()->assertJsonPath('data.id', $own->id);
        $this->patchJson('/api/v1/settings', ['display_name' => 'No'])->assertForbidden();
        $this->getJson('/api/v1/users')->assertForbidden();
        $this->patchJson('/api/v1/users/'.$otherOwner->id.'/role', ['role' => 'viewer'])->assertForbidden();
        $this->postJson('/api/v1/company', ['company_id' => $other->id])->assertForbidden();
        $this->withSession(['company_id' => $other->id])->getJson('/api/v1/settings')->assertForbidden();
        $this->assertDatabaseHas('companies', ['id' => $own->id, 'display_name' => $own->display_name]);
    }

    public function test_owner_can_update_company_and_provision_scoped_staff(): void
    {
        [$company, $owner] = $this->workspace('owner');
        [, $external] = $this->workspace('viewer');
        $this->actingAs($owner, 'web');
        $this->patchJson('/api/v1/settings', ['display_name' => 'Updated', 'invoice_prefix' => 'ALMS-INV', 'company_id' => 999])
            ->assertOk()->assertJsonPath('data.display_name', 'Updated')->assertJsonPath('data.id', $company->id);
        $this->assertDatabaseHas('audit_logs', ['company_id' => $company->id, 'actor_id' => $owner->id, 'event' => 'company.settings_updated']);
        $created = $this->postJson('/api/v1/users', [
            'name' => 'Fictional accountant', 'email' => Str::uuid().'@example.test', 'password' => 'Test-only long password 2!', 'role' => 'accountant',
        ])->assertCreated()->assertJsonPath('data.roles.0', 'accountant')->json('data.id');
        $this->getJson('/api/v1/users')->assertOk()->assertJsonPath('meta.total', 2);
        $this->patchJson('/api/v1/users/'.$created.'/role', ['role' => 'staff'])->assertOk()->assertJsonPath('data.roles.0', 'staff');
        $this->patchJson('/api/v1/users/'.$external->id.'/role', ['role' => 'admin'])->assertNotFound();
        $this->patchJson('/api/v1/users/'.$owner->id.'/role', ['role' => 'viewer'])->assertForbidden();
    }

    public function test_role_changes_when_switching_workspace_and_admin_cannot_create_admin(): void
    {
        [$first, $user] = $this->workspace('admin');
        [$second] = $this->workspace('owner');
        $second->users()->attach($user);
        Access::inCompany($second, fn () => $user->assignRole('viewer'));
        Access::clearRoleRelations($user);
        $this->actingAs($user, 'web');
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.company.id', $first->id)->assertJsonPath('data.roles.0', 'admin');
        $this->postJson('/api/v1/users', [
            'name' => 'Fictional admin', 'email' => Str::uuid().'@example.test', 'password' => 'Test-only long password 3!', 'role' => 'admin',
        ])->assertForbidden();
        $this->postJson('/api/v1/company', ['company_id' => $second->id])->assertNoContent();
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.company.id', $second->id)->assertJsonPath('data.roles.0', 'viewer');
        $this->patchJson('/api/v1/settings', ['display_name' => 'No'])->assertForbidden();
    }

    public function test_password_reset_is_opt_in_and_uses_a_single_use_token(): void
    {
        Notification::fake();
        [, $user] = $this->workspace('owner');
        $this->postJson('/forgot-password', ['email' => $user->email])->assertNotFound();
        config(['alms.password_reset' => true]);
        $this->postJson('/forgot-password', ['email' => $user->email])->assertNoContent();
        $token = Notification::sent($user, ResetPassword::class)->sole()->token;
        $payload = ['email' => $user->email, 'token' => $token, 'password' => 'Replacement only 4!', 'password_confirmation' => 'Replacement only 4!'];
        $this->postJson('/reset-password', $payload)->assertNoContent();
        $this->postJson('/reset-password', $payload)->assertUnprocessable();
        $this->postJson('/login', ['email' => $user->email, 'password' => $payload['password']])->assertNoContent();
    }

    public function test_logo_is_canonical_private_and_role_scoped(): void
    {
        Storage::fake('local');
        [$company, $owner] = $this->workspace('owner');
        [, $viewer] = $this->workspace('viewer');
        $this->actingAs($owner, 'web')->withSession(['company_id' => $company->id]);
        $this->postJson('/api/v1/settings/logo', ['logo' => UploadedFile::fake()->createWithContent('bad.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')])->assertUnprocessable();
        $image = imagecreatetruecolor(12, 12);
        ob_start();
        imagepng($image);
        $bytes = ob_get_clean().'TRAILING-METADATA';
        $file = UploadedFile::fake()->createWithContent('logo.png', $bytes);
        $this->postJson('/api/v1/settings/logo', ['logo' => $file])->assertOk();
        $path = $company->refresh()->logo_path;
        $canonical = Storage::disk('local')->get($path);
        $this->assertStringNotContainsString('TRAILING-METADATA', $canonical);
        $this->assertSame('image/png', getimagesizefromstring($canonical)['mime']);
        $this->get('/api/v1/settings/logo')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->postJson('/logout')->assertNoContent();
        $this->postJson('/login', ['email' => $viewer->email, 'password' => 'Test-only long password 1!'])->assertNoContent();
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.user.id', $viewer->id);
        $this->getJson('/api/v1/settings/logo')->assertNotFound();
        $this->postJson('/api/v1/settings/logo', ['logo' => $file])->assertForbidden();
    }

    public function test_language_header_localizes_validation_without_changing_english_default(): void
    {
        $this->withHeader('X-ALMS-Language', 'ur')
            ->postJson('/login', ['email' => '', 'password' => ''])
            ->assertUnprocessable()->assertJsonPath('errors.email.0', 'ای میل درج کرنا ضروری ہے۔');
        $this->withHeader('X-ALMS-Language', 'en')
            ->postJson('/login', ['email' => '', 'password' => ''])
            ->assertUnprocessable()->assertJsonPath('errors.email.0', 'The email field is required.');
    }

    private function workspace(string $role): array
    {
        $company = Company::create(['display_name' => 'Fixture '.Str::uuid()]);
        $user = User::factory()->create(['password' => 'Test-only long password 1!']);
        $company->users()->attach($user);
        Access::inCompany($company, function () use ($user, $role): void {
            Access::seedRoles();
            $user->assignRole($role);
        });
        Access::clearRoleRelations($user);

        return [$company, $user];
    }
}
