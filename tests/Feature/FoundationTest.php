<?php

namespace Tests\Feature;

use App\Enums\StaffCapability;
use App\Enums\StaffRole;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class FoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_shell_has_allowlisted_translated_props(): void
    {
        $this->withoutVite();
        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Foundation')->where('locale', 'sk')
            ->where('shell.title', 'ASPEKT')->missing('auth')->missing('users'));
        $this->withSession(['locale' => 'en'])->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('locale', 'en')->where('shell.status', 'Foundation preview'));
        $this->post('/language/de')->assertNotFound();
        $this->get('/language/de')->assertNotFound();
        $this->get('/language/en')->assertRedirect('/');
        $this->post('/language/en')->assertRedirect('/');
        $this->withSession(['locale' => ['invalid']])->get('/')->assertInertia(fn (Assert $page) => $page->where('locale', 'sk'));
    }

    public function test_public_scaffold_and_diagnostics_do_not_exist(): void
    {
        foreach (['register', 'login', 'dashboard', 'forgot-password', 'mailables', 'mailchimp', 'clear-cache'] as $path) {
            $this->get('/'.$path)->assertNotFound();
        }
        $this->post('/register')->assertNotFound();
    }

    public function test_capability_matrix_is_fail_closed(): void
    {
        $user = User::factory()->create();
        $panel = Filament::getPanel('admin');
        $this->assertFalse($user->canAccessPanel($panel));
        foreach (StaffRole::cases() as $role) {
            $user->role = $role;
            $user->is_active = true;
            $user->save();
            $this->assertTrue($user->canAccessPanel($panel));
            foreach (StaffCapability::cases() as $capability) {
                $expected = $role === StaffRole::Administrator
                    || ($role === StaffRole::Editor && in_array($capability, [StaffCapability::Editorial, StaffCapability::Catalog, StaffCapability::Media], true))
                    || ($role === StaffRole::OrderManager && $capability === StaffCapability::Orders);
                $this->assertSame($expected, $user->hasCapability($capability));
            }
            $user->is_active = false;
            $this->assertFalse($user->canAccessPanel($panel));
        }
    }

    public function test_privilege_and_mfa_fields_cannot_be_mass_assigned(): void
    {
        $user = new User;
        $user->fill(['role' => 'administrator', 'is_active' => true, 'app_authentication_secret' => 'synthetic']);
        $this->assertNull($user->role);
        $this->assertFalse((bool) $user->is_active);
        $this->assertNull($user->getAppAuthenticationSecret());
        $user->fill(['app_authentication_recovery_codes' => ['synthetic']]);
        $this->assertNull($user->getAppAuthenticationRecoveryCodes());
    }

    public function test_staff_require_mfa_and_private_responses(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $user->forceFill(['role' => StaffRole::Administrator, 'is_active' => true])->save();
        $panel = Filament::getPanel('admin');
        $this->assertTrue($panel->isMultiFactorAuthenticationRequired());
        $this->assertTrue($panel->isAuthorizationStrict());
        $response = $this->actingAs($user)->get('/admin');
        $response->assertRedirect($panel->getSetUpRequiredMultiFactorAuthenticationUrl());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $user->is_active = false;
        $user->save();
        $this->get('/admin')->assertForbidden();
    }

    public function test_default_seeder_creates_no_credentials(): void
    {
        $this->seed();
        $this->assertDatabaseCount('users', 0);
    }
}
