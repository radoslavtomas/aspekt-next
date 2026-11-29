<?php

namespace Tests\Feature;

use App\Actions\SaveStaff;
use App\Enums\StaffRole;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class StaffSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
    }

    private function staff(StaffRole $role = StaffRole::Administrator): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_mfa_material_is_encrypted_hidden_and_recovery_is_single_use(): void
    {
        $user = $this->staff();
        $provider = AppAuthentication::make()->recoverable();
        $provider->saveSecret($user, $provider->generateSecret());
        $provider->saveRecoveryCodes($user, ['synthetic-recovery-one', 'synthetic-recovery-two']);
        $this->assertNotSame($user->getAppAuthenticationSecret(), $user->getRawOriginal('app_authentication_secret'));
        $this->assertStringNotContainsString('synthetic-recovery', $user->getRawOriginal('app_authentication_recovery_codes'));
        $this->assertArrayNotHasKey('app_authentication_secret', $user->toArray());
        $this->assertArrayNotHasKey('app_authentication_recovery_codes', $user->toArray());
        $this->assertTrue($provider->verifyRecoveryCode('synthetic-recovery-one', $user));
        $this->assertFalse($provider->verifyRecoveryCode('synthetic-recovery-one', $user));
        $this->assertFalse($provider->verifyRecoveryCode('invalid', $user));
    }

    public function test_login_requires_a_valid_second_factor(): void
    {
        $user = $this->staff();
        $provider = AppAuthentication::make()->recoverable();
        $provider->saveSecret($user, $provider->generateSecret());
        $component = Livewire::test(Login::class)
            ->fillForm(['email' => $user->email, 'password' => 'password'])
            ->call('authenticate')->assertHasNoFormErrors();
        $this->assertGuest();
        $component->set('data.multiFactor.app.code', 'invalid')->call('authenticate');
        $this->assertGuest();
        $component->set('data.multiFactor.app.code', $provider->getCurrentCode($user))->call('authenticate');
        $this->assertAuthenticatedAs($user);
    }

    public function test_resource_and_server_action_deny_non_administrators(): void
    {
        foreach ([StaffRole::Editor, StaffRole::OrderManager] as $role) {
            $user = $this->staff($role);
            $this->actingAs($user);
            $this->assertFalse(Gate::allows('viewAny', User::class));
            Livewire::test(CreateUser::class)->assertForbidden();
            try {
                app(SaveStaff::class)->execute($user, null, [
                    'name' => 'Synthetic', 'email' => 'synthetic@example.test',
                    'role' => StaffRole::Administrator->value, 'is_active' => true, 'password' => 'synthetic-password-123',
                ]);
                $this->fail('Unauthorized mutation succeeded.');
            } catch (AuthorizationException) {
                $this->assertDatabaseMissing('users', ['email' => 'synthetic@example.test']);
            }
        }
    }

    public function test_administrator_can_create_and_edit_staff_but_cannot_self_demote(): void
    {
        $admin = $this->staff();
        $this->actingAs($admin);
        Livewire::test(CreateUser::class)->fillForm([
            'name' => 'Synthetic Editor', 'email' => 'editor@example.test', 'password' => 'synthetic-password-123',
            'role' => StaffRole::Editor->value, 'is_active' => true,
        ])->call('create')->assertHasNoFormErrors();
        $editor = User::query()->where('email', 'editor@example.test')->firstOrFail();
        $this->assertSame(StaffRole::Editor, $editor->role);
        Livewire::test(EditUser::class, ['record' => $editor->id])->fillForm([
            'name' => 'Synthetic Updated', 'role' => StaffRole::OrderManager->value, 'is_active' => false,
        ])->call('save')->assertHasNoFormErrors();
        $this->assertFalse($editor->fresh()->is_active);
        $this->expectException(ValidationException::class);
        app(SaveStaff::class)->execute($admin, $admin, [
            'name' => $admin->name, 'email' => $admin->email, 'role' => StaffRole::Editor->value, 'is_active' => true,
        ]);
    }

    public function test_unenrolled_staff_can_reach_enrollment_but_not_users_and_revocation_is_immediate(): void
    {
        $user = $this->staff();
        $this->actingAs($user)->get('/admin/multi-factor-authentication/set-up')->assertOk();
        $this->get('/admin/users')->assertRedirect(Filament::getSetUpRequiredMultiFactorAuthenticationUrl());
        $this->get('/admin/users/create')->assertRedirect(Filament::getSetUpRequiredMultiFactorAuthenticationUrl());
        $user->forceFill(['is_active' => false])->save();
        $this->get('/admin/multi-factor-authentication/set-up')->assertForbidden();
    }

    public function test_login_reset_errors_and_logout_are_private(): void
    {
        foreach (['/admin/login', '/admin/password-reset/request', '/admin/password-reset/reset?token=invalid', '/admin/missing'] as $path) {
            $response = $this->get($path);
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control', ''));
        }
        $user = $this->staff();
        $this->actingAs($user)->post('/admin/logout')->assertRedirect();
        $this->assertGuest();
    }

    public function test_operator_command_rejects_noninteractive_invocation(): void
    {
        $this->artisan('staff:provision', ['--no-interaction' => true])->assertFailed();
        $this->assertDatabaseCount('users', 0);
    }
}
