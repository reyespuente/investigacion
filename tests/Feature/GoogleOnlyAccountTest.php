<?php

namespace Tests\Feature;

use App\Models\Researcher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use Tests\TestCase;

class GoogleOnlyAccountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config([
            'catalogue.domains' => ['staff.example.edu'],
            'catalogue.turnstile_enabled' => false,
            'filesystems.default' => 'local',
            'services.google.client_id' => 'test-client',
            'services.google.client_secret' => 'test-secret',
            'services.google.redirect' => route('auth.google.callback'),
        ]);
    }

    public function test_admin_can_register_a_google_only_admin_with_email_and_no_initial_password(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $email = 'directora@staff.example.edu';
        $data = ['email' => strtoupper($email), 'role' => 'admin', 'login_method' => 'google'];

        $this->actingAs($admin)->get(route('admin.users.index'))->assertOk()->assertSee('Solo Google');
        $this->post(route('admin.users'), $data)->assertSessionHasErrors([
            'current_password' => 'Escribe tu contraseña actual de administrador para autorizar el alta o la vinculación. No es una contraseña para la nueva cuenta.',
        ]);
        $this->post(route('admin.users'), [...$data, 'email' => 'directora@staff.example.edu.example.org', 'current_password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->post(route('admin.users'), $data + ['current_password' => 'password'])->assertSessionHas('success');
        $invited = User::where('email', $email)->firstOrFail();
        $this->assertTrue($invited->google_only);
        $this->assertFalse($invited->must_change_password);
        $this->assertNull($invited->google_id);

        $this->post(route('logout'));
        Socialite::fake('google', GoogleUser::fake(['email' => $email, 'id' => 'verified-admin', 'email_verified' => true, 'name' => 'Directora de prueba']));
        $this->get(route('auth.google.callback'))->assertRedirect(route('account'));
        $this->assertAuthenticatedAs($invited);
        $this->assertSame('admin', $invited->fresh()->role);
        $this->assertSame('Directora de prueba', $invited->fresh()->name);
        $this->assertSame('verified-admin', $invited->fresh()->google_id);
        $this->get(route('admin.users.index'))->assertOk();
    }

    public function test_google_only_account_cannot_sign_in_or_recover_access_using_a_local_password(): void
    {
        Notification::fake();
        $user = User::factory()->create(['google_only' => true]);
        $token = Password::createToken($user);
        $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post(route('password.email'), ['email' => $user->email])->assertSessionHas('success');
        Notification::assertNothingSent();
        $this->post(route('password.store'), [
            'email' => $user->email, 'token' => $token, 'password' => 'NuevaClave9012', 'password_confirmation' => 'NuevaClave9012',
        ])->assertSessionHasErrors('email');
        $this->actingAs($user)->get(route('password.change'))->assertForbidden();
    }

    public function test_only_a_recent_confirmation_with_the_same_google_account_unlocks_sensitive_actions(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email' => 'directora@staff.example.edu', 'google_only' => true, 'google_id' => 'original-id']);
        $account = User::factory()->create();
        $profile = Researcher::create(['name' => 'Ana Pérez', 'original_name' => 'Ana Pérez']);
        $url = route('admin.user.role', $account);
        $confirmationUrl = route('auth.google.confirm', ['volver' => 'usuarios']);
        $this->actingAs($admin)->get(route('admin.users.index'))->assertOk()->assertSee($confirmationUrl);
        $this->patch($url, ['role' => 'admin', 'current_password' => 'password'])->assertSessionHasErrors('google_confirmation');

        $this->get($confirmationUrl)->assertRedirect()->assertSessionHas('state');
        $this->get(route('auth.google.callback', ['state' => 'invalid']))->assertRedirect(route('admin.users.index'))
            ->assertSessionHasErrors('google_confirmation')->assertSessionMissing('admin_google_confirmed');

        Socialite::fake('google', GoogleUser::fake(['email' => $admin->email, 'id' => 'other-id', 'email_verified' => true]));
        $this->get($confirmationUrl)->assertRedirect();
        $this->get(route('auth.google.callback'))->assertRedirect(route('admin.users.index'))
            ->assertSessionHasErrors('google_confirmation')->assertSessionMissing('admin_google_confirmed');
        $this->assertAuthenticatedAs($admin);
        $this->assertSame('member', $account->fresh()->role);

        Socialite::fake('google', GoogleUser::fake(['email' => $admin->email, 'id' => 'original-id', 'email_verified' => true]));
        $this->get($confirmationUrl)->assertRedirect();
        $this->get(route('auth.google.callback'))->assertRedirect(route('admin.users.index'))->assertSessionHas('admin_google_confirmed');
        $this->patch($url, ['role' => 'admin'])->assertSessionHas('success');
        $this->patch(route('admin.user.profile.assign', $account), ['researcher_id' => $profile->id])
            ->assertRedirect(route('admin.researchers.edit', $profile));
        $this->post(route('admin.system.update'), [
            'app_url' => 'http://localhost',
            'domains' => 'staff.example.edu',
            'mail_mode' => 'log',
            'mail_scheme' => 'smtp',
            'mail_from_address' => 'repositorio@staff.example.edu',
            'mail_from_name' => 'Repositorio',
            'storage_mode' => 'local',
            'turnstile_enabled' => '0',
        ])->assertSessionHas('success');
        $this->assertSame('admin', $account->fresh()->role);
        $this->assertSame($account->id, $profile->fresh()->user_id);

        $this->travel(6)->minutes();
        $this->patch($url, ['role' => 'member'])->assertSessionHasErrors('google_confirmation');
        $this->assertSame('admin', $account->fresh()->role);
        $this->assertDatabaseCount('users', 2);
    }

    public function test_existing_password_account_creation_still_works(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post(route('admin.users'), [
            'name' => 'Cuenta de prueba', 'email' => 'local@example.org', 'role' => 'member', 'login_method' => 'password',
            'password' => 'Temporal9012', 'password_confirmation' => 'Temporal9012',
        ])->assertSessionHas('success');

        $account = User::where('email', 'local@example.org')->firstOrFail();
        $this->assertFalse($account->google_only);
        $this->assertTrue($account->must_change_password);
    }

    public function test_profile_assignment_uses_the_current_sign_in_method_for_an_admin_with_both_options(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email' => 'directora@staff.example.edu', 'google_id' => 'verified-admin']);
        $account = User::factory()->create();
        $otherAccount = User::factory()->create();
        $profile = Researcher::create(['name' => 'Ana Pérez', 'original_name' => 'Ana Pérez']);
        $otherProfile = Researcher::create(['name' => 'Laura Pérez', 'original_name' => 'Laura Pérez']);
        $editUrl = route('admin.user.profile.edit', $account);
        $assignUrl = route('admin.user.profile.assign', $account);
        $confirmUrl = route('auth.google.confirm', ['volver' => 'perfil', 'usuario' => $account->id]);
        Socialite::fake('google', GoogleUser::fake(['email' => $admin->email, 'id' => $admin->google_id, 'email_verified' => true]));

        $this->get(route('auth.google.callback'))->assertRedirect(route('account'))->assertSessionMissing('admin_google_confirmed');
        $this->assertAuthenticatedAs($admin);
        $this->get($editUrl)->assertOk()->assertSee($confirmUrl)->assertDontSee('name="current_password"', false);
        $this->patch($assignUrl, ['researcher_id' => $profile->id])->assertSessionHasErrors('google_confirmation');
        $this->get($confirmUrl)->assertRedirect();
        $this->get(route('auth.google.callback'))->assertRedirect($editUrl);
        $this->patch($assignUrl, ['researcher_id' => $profile->id])->assertRedirect(route('admin.researchers.edit', $profile));
        $this->assertSame($account->id, $profile->fresh()->user_id);

        $this->post(route('logout'));
        $this->post(route('login'), ['email' => $admin->email, 'password' => 'password'])->assertRedirect(route('account'));
        $this->get(route('admin.user.profile.edit', $otherAccount))->assertOk()->assertSee('name="current_password"', false);
        $this->get(route('auth.google.confirm', ['volver' => 'perfil', 'usuario' => $otherAccount->id]))->assertForbidden();
        $this->patch(route('admin.user.profile.assign', $otherAccount), ['researcher_id' => $otherProfile->id])
            ->assertSessionHasErrors('current_password');
        $this->assertNull($otherProfile->fresh()->user_id);
    }

    public function test_account_creation_explains_missing_fields_and_weak_temporary_passwords_in_spanish(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->from(route('admin.users.index'))->post(route('admin.users'), ['login_method' => 'google'])
            ->assertSessionHasErrors(['email' => 'Escribe el correo de la nueva cuenta.', 'role' => 'Selecciona el rol de la nueva cuenta.']);
        $this->post(route('admin.users'), [
            'name' => 'Cuenta de prueba', 'email' => 'local@example.org', 'role' => 'member', 'login_method' => 'password',
            'password' => 'muycorta', 'password_confirmation' => 'muycorta',
        ])->assertSessionHasErrors(['password' => 'La contraseña temporal debe tener al menos 12 caracteres.']);
        $this->assertDatabaseCount('users', 1);
    }
}
