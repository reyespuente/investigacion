<?php

namespace Tests\Feature;

use App\Models\Researcher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminUserManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_user_directory_links_to_the_existing_public_profile_editor_and_role_form(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $account = User::factory()->create();
        $researcher = Researcher::create(['name' => 'Ana Pérez', 'original_name' => 'Ana Pérez', 'user_id' => $account->id]);
        $this->actingAs($admin)->get(route('admin.users.index'))->assertOk()
            ->assertSee(route('admin.researchers.edit', $researcher))
            ->assertSee('Editar perfil')
            ->assertSee('Sin perfil vinculado')
            ->assertSee(route('admin.user.profile.edit', $admin))
            ->assertSee(route('admin.user.role', $account))
            ->assertDontSee(route('admin.user.role', $admin));
        $this->get(route('admin.researchers.edit', $researcher))->assertOk()->assertSee('Editar perfil de Ana Pérez');
    }

    public function test_admin_can_create_a_public_researcher_profile_without_creating_or_linking_an_account(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->get(route('admin.users.index'))->assertOk()->assertSee(route('admin.researchers.create'));
        $this->get(route('admin.researchers.create'))->assertOk()->assertSee('Crear perfil de investigador');
        $this->from(route('admin.researchers.create'))->post(route('admin.researchers.store'))
            ->assertSessionHasErrors(['name' => 'Escribe el nombre público del investigador.']);
        $response = $this->post(route('admin.researchers.store'), [
            'name' => 'Ana Pérez', 'department' => 'Sistemas', 'user_id' => $admin->id, 'legacy_id' => 10001,
        ]);

        $profile = Researcher::sole();
        $response->assertRedirect(route('admin.researchers.edit', $profile));
        $this->assertSame('Ana Pérez', $profile->original_name);
        $this->assertSame('manual', $profile->origin);
        $this->assertNull($profile->user_id);
        $this->assertNull($profile->legacy_id);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('audit_events', [
            'user_id' => $admin->id, 'entity' => 'researcher', 'entity_id' => $profile->id, 'action' => 'created',
        ]);
        auth()->logout();
        $this->get(route('researchers.show', $profile))->assertOk()->assertSee('Ana Pérez')->assertSee('Sistemas');
    }

    public function test_regular_accounts_cannot_create_public_researcher_profiles(): void
    {
        $this->actingAs(User::factory()->create())->get(route('admin.researchers.create'))->assertForbidden();
        $this->post(route('admin.researchers.store'), ['name' => 'Ana Pérez'])->assertForbidden();
        $this->assertDatabaseCount('researchers', 0);
    }

    public function test_admin_can_link_a_free_profile_to_an_existing_account_without_using_the_claim_roster(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $account = User::factory()->create(['email' => 'investigacion@itcelaya.edu.mx']);
        $takenBy = User::factory()->create();
        $profile = Researcher::create(['name' => 'Ana Pérez', 'original_name' => 'Ana Pérez', 'claim_email_hash' => Researcher::emailHash('anterior@example.edu')]);
        Researcher::create(['name' => 'Perfil ya ocupado', 'original_name' => 'Perfil ya ocupado', 'user_id' => $takenBy->id]);

        $this->actingAs($admin)->get(route('admin.user.profile.edit', $account))->assertOk()
            ->assertSee($account->email)->assertSee($profile->name)->assertDontSee('Perfil ya ocupado');
        $this->patch(route('admin.user.profile.assign', $account), ['researcher_id' => $profile->id, 'current_password' => 'password'])
            ->assertRedirect(route('admin.researchers.edit', $profile))->assertSessionHas('success');
        $this->assertSame($account->id, $profile->fresh()->user_id);
        $this->assertSame($profile->claim_email_hash, $profile->fresh()->claim_email_hash);
        $this->assertSame('member', $account->fresh()->role);
        $this->assertDatabaseHas('audit_events', [
            'user_id' => $admin->id, 'entity' => 'researcher', 'entity_id' => $profile->id, 'action' => 'admin_assignment',
        ]);
        $this->actingAs($account->refresh())->get(route('profile.edit'))->assertOk()->assertSee($profile->name);
    }

    public function test_admin_can_link_their_own_account_but_cannot_replace_existing_links(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $other = User::factory()->create();
        $profile = Researcher::create(['name' => 'Ana Pérez', 'original_name' => 'Ana Pérez']);
        $free = Researcher::create(['name' => 'Luisa Ruiz', 'original_name' => 'Luisa Ruiz']);
        $ownUrl = route('admin.user.profile.assign', $admin);
        $data = ['researcher_id' => $profile->id, 'current_password' => 'password'];

        $this->actingAs($other)->get(route('admin.user.profile.edit', $other))->assertForbidden();
        $this->patch(route('admin.user.profile.assign', $other), $data)->assertForbidden();
        $this->actingAs($admin)->patch($ownUrl, [...$data, 'current_password' => 'incorrecta'])
            ->assertSessionHasErrors('current_password');
        $this->assertNull($profile->fresh()->user_id);
        $this->patch($ownUrl, $data)->assertRedirect(route('admin.researchers.edit', $profile));
        $this->patch($ownUrl, [...$data, 'researcher_id' => $free->id])->assertSessionHasErrors('researcher_id');
        $this->patch(route('admin.user.profile.assign', $other), $data)->assertSessionHasErrors('researcher_id');

        $this->assertSame($admin->id, $profile->fresh()->user_id);
        $this->assertNull($free->fresh()->user_id);
        $this->assertDatabaseCount('audit_events', 1);
    }

    public function test_admin_can_promote_and_demote_another_account_with_auditing(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $account = User::factory()->create();
        $url = route('admin.user.role', $account);

        $this->actingAs($admin)->patch($url, ['role' => 'admin', 'current_password' => 'password'])
            ->assertSessionHas('success', 'Rol actualizado.');
        $this->assertSame('admin', $account->fresh()->role);
        $this->assertDatabaseHas('audit_events', [
            'user_id' => $admin->id, 'entity' => 'user', 'entity_id' => $account->id, 'action' => 'role_changed',
            'before' => '{"role":"member"}', 'after' => '{"role":"admin"}',
        ]);
        $this->actingAs($account->refresh())->get(route('admin.users.index'))->assertOk();

        $this->actingAs($admin)->patch($url, ['role' => 'member', 'current_password' => 'password'])
            ->assertSessionHas('success', 'Rol actualizado.');
        $this->assertSame('member', $account->fresh()->role);
        $this->actingAs($account->refresh())->get(route('admin.users.index'))->assertForbidden();
    }

    public function test_role_changes_require_an_administrator_their_password_and_a_valid_role(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $member = User::factory()->create();
        $url = route('admin.user.role', $member);

        $this->actingAs($member)->patch($url, ['role' => 'admin', 'current_password' => 'password'])->assertForbidden();
        $this->actingAs($admin)->from(route('admin.users.index'))
            ->patch($url, ['role' => 'otro', 'current_password' => 'incorrecta'])
            ->assertSessionHasErrors(['role', 'current_password'], null, 'userRole'.$member->id)
            ->assertSessionMissing('_old_input.current_password');
        $this->assertSame('member', $member->fresh()->role);
        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_administrator_cannot_change_their_own_role_or_demote_the_primary_account(): void
    {
        $primary = User::factory()->create(['role' => 'admin', 'email' => 'principal@example.edu']);
        config(['catalogue.admin_email' => 'PRINCIPAL@example.edu']);
        $admin = User::factory()->create(['role' => 'admin']);
        $data = ['role' => 'member', 'current_password' => 'password'];

        $this->actingAs($admin)->patch(route('admin.user.role', $admin), $data)->assertUnprocessable();
        $this->patch(route('admin.user.role', $primary), $data)->assertUnprocessable();
        $this->assertSame('admin', $admin->fresh()->role);
        $this->assertSame('admin', $primary->fresh()->role);
        $this->assertDatabaseCount('audit_events', 0);
    }
}
