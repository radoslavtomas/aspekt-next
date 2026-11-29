<?php

namespace Tests\Feature;

use App\Actions\SaveStaff;
use App\Enums\StaffRole;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Pages\SetUpRequiredMultiFactorAuthentication;
use Filament\Auth\Notifications\ResetPassword;
use Filament\Auth\Pages\Login;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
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

    public function test_old_sessions_and_remember_tokens_stay_revoked_after_reactivation(): void
    {
        $user = $this->staff();
        $provider = AppAuthentication::make()->recoverable();
        $provider->saveSecret($user, $provider->generateSecret());
        $user->setRememberToken('synthetic-old-token');
        $user->save();
        $this->actingAs($user)->get('/admin')->assertOk();
        $version = session('staff_auth_version');
        $user->is_active = false;
        $user->save();
        $user->is_active = true;
        $user->save();
        $this->assertNotSame($version, $user->staff_auth_version);
        $this->assertNull(auth()->getProvider()->retrieveByToken($user->id, 'synthetic-old-token'));
        $this->get('/admin')->assertForbidden();
        auth()->login($user->fresh());
        $this->assertSame($user->staff_auth_version, session('staff_auth_version'));
        $this->get('/admin')->assertOk();
    }

    public function test_role_password_and_email_changes_invalidate_existing_sessions(): void
    {
        foreach (['role', 'password', 'email'] as $field) {
            $user = $this->staff($field === 'role' ? StaffRole::Editor : StaffRole::Administrator);
            $provider = AppAuthentication::make();
            $provider->saveSecret($user, $provider->generateSecret());
            $this->actingAs($user)->get('/admin')->assertOk();
            $user->{$field} = match ($field) {
                'role' => StaffRole::Administrator,
                'password' => 'synthetic-new-password-123',
                'email' => 'changed-'.$user->id.'@example.test',
            };
            $user->save();
            $this->assertContains($this->get('/admin')->status(), [302, 403]);
        }
    }

    /** @return array<string, mixed> */
    private function privilegedUpdatePayload(User $target): array
    {
        $html = $this->get('/admin/users/'.$target->id.'/edit')->assertOk()->getContent();
        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);
        foreach ($matches[1] as $encoded) {
            $snapshot = html_entity_decode($encoded, ENT_QUOTES);
            $decoded = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);
            if ($decoded['memo']['name'] === EditUser::class) {
                return ['components' => [[
                    'snapshot' => $snapshot, 'updates' => ['data.name' => 'Unauthorized changed name'],
                    'calls' => [['path' => '', 'method' => 'save', 'params' => []]],
                ]]];
            }
        }
        $this->fail('Expected a signed staff edit component snapshot.');
    }

    public function test_real_http_livewire_update_rechecks_revocation_and_mfa(): void
    {
        $admin = $this->staff();
        $target = $this->staff(StaffRole::Editor);
        $provider = AppAuthentication::make();
        $provider->saveSecret($admin, $provider->generateSecret());
        $this->actingAs($admin);
        $payload = $this->privilegedUpdatePayload($target);
        $authorized = $payload;
        $authorized['components'][0]['updates']['data.name'] = 'Authorized HTTP change';
        $this->updateHttp($authorized)->assertOk();
        $this->assertSame('Authorized HTTP change', $target->fresh()->name);
        $provider->saveSecret($admin, null);
        $response = $this->updateHttp($payload);
        $response->assertRedirect(Filament::getSetUpRequiredMultiFactorAuthenticationUrl());
        $this->assertNotSame('Unauthorized changed name', $target->fresh()->name);
        $provider->saveSecret($admin, $provider->generateSecret());
        $admin->is_active = false;
        $admin->save();
        $this->updateHttp($payload)->assertForbidden();
        $this->assertNotSame('Unauthorized changed name', $target->fresh()->name);
        $admin->is_active = true;
        $admin->save();
        $this->updateHttp($payload)->assertForbidden();
        $this->assertSame('Authorized HTTP change', $target->fresh()->name);
    }

    private function updateHttp(array $payload): TestResponse
    {
        // Standard PHP requests discard these caches; feature tests reuse the container.
        Livewire::flushState();

        return $this->postJson(route('default-livewire.update'), $payload, ['X-Livewire' => '']);
    }

    public function test_invalid_enrollment_does_not_save_secret_and_valid_enrollment_unlocks_panel(): void
    {
        $user = $this->staff();
        $this->actingAs($user);
        $component = Livewire::test(SetUpRequiredMultiFactorAuthentication::class)
            ->mountAction(TestAction::make('setUpAppAuthentication')->schemaComponent(true, 'content'));
        $arguments = $component->instance()->getMountedAction()->getArguments();
        $secret = decrypt($arguments['encrypted'])['secret'];
        $component->fillForm(['code' => 'invalid', 'password' => 'password'])
            ->callMountedAction()->assertHasFormErrors();
        $this->assertNull($user->fresh()->getAppAuthenticationSecret());
        $this->get('/admin')->assertRedirect(Filament::getSetUpRequiredMultiFactorAuthenticationUrl());
        $component->fillForm(['code' => AppAuthentication::make()->getCurrentCode($user, $secret), 'password' => 'password'])
            ->callMountedAction()->assertHasNoFormErrors();
        $this->assertTrue(filled($user->fresh()->getAppAuthenticationSecret()));
        $this->assertCount(8, $user->fresh()->getAppAuthenticationRecoveryCodes());
        $this->get('/admin')->assertOk();
    }

    public function test_recovery_login_is_single_use_and_password_reset_preserves_mfa(): void
    {
        $user = $this->staff();
        $provider = AppAuthentication::make()->recoverable();
        $provider->saveSecret($user, $provider->generateSecret());
        $provider->saveRecoveryCodes($user, ['synthetic-login-recovery', 'synthetic-spare-recovery']);
        $originalSecret = $user->getAppAuthenticationSecret();
        $token = Password::broker()->createToken($user);
        Livewire::test(\Filament\Auth\Pages\PasswordReset\ResetPassword::class, ['email' => $user->email, 'token' => $token])
            ->fillForm(['password' => 'synthetic-reset-password-123', 'passwordConfirmation' => 'synthetic-reset-password-123'])
            ->call('resetPassword')->assertHasNoFormErrors();
        $this->assertTrue(hash_equals($originalSecret, $user->fresh()->getAppAuthenticationSecret()));
        $this->assertGuest();
        $component = Livewire::test(Login::class)
            ->fillForm(['email' => $user->email, 'password' => 'synthetic-reset-password-123'])
            ->call('authenticate');
        $this->assertGuest();
        $component->set('data.multiFactor.app.useRecoveryCode', true)
            ->set('data.multiFactor.app.recoveryCode', 'synthetic-login-recovery')->call('authenticate');
        $this->assertAuthenticatedAs($user);
        auth()->logout();
        Livewire::test(Login::class)
            ->fillForm(['email' => $user->email, 'password' => 'synthetic-reset-password-123'])
            ->call('authenticate')
            ->set('data.multiFactor.app.useRecoveryCode', true)
            ->set('data.multiFactor.app.recoveryCode', 'synthetic-login-recovery')->call('authenticate');
        $this->assertGuest();
    }

    public function test_error_responses_have_the_expected_status_and_no_store(): void
    {
        Route::middleware('web')->get('/testing-private-status/{status}', fn (int $status) => abort($status));
        foreach ([403, 419, 422, 500] as $status) {
            $response = $this->get('/testing-private-status/'.$status)->assertStatus($status);
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control', ''));
        }
    }

    public function test_reset_email_is_faked_and_points_only_to_the_admin_reset_flow(): void
    {
        Notification::fake();
        $user = $this->staff();
        Livewire::test(RequestPasswordReset::class)
            ->fillForm(['email' => $user->email])->call('request')->assertHasNoFormErrors();
        Notification::assertSentTo($user, ResetPassword::class,
            fn ($notification): bool => parse_url($notification->url, PHP_URL_PATH) === '/admin/password-reset/reset');
    }
}
