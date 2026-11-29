<?php

namespace App\Console\Commands;

use App\Enums\StaffRole;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class ProvisionStaff extends Command
{
    protected $signature = 'staff:provision';

    protected $description = 'Operator-only interactive provisioning of a new staff identity (no MFA bypass)';

    public function handle(): int
    {
        if (! app()->runningInConsole() || ! $this->input->isInteractive()) {
            $this->error('An interactive operator terminal is required.');

            return self::FAILURE;
        }
        $name = $this->ask('Staff name');
        $email = $this->ask('Staff email');
        $role = $this->choice('Approved role', array_map(fn (StaffRole $role): string => $role->value, StaffRole::cases()));
        $password = $this->secret('Initial password (minimum 14 characters)', false);
        $confirmation = $this->secret('Confirm initial password', false);
        $data = Validator::make(compact('name', 'email', 'password', 'confirmation'), [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', Password::min(14), 'same:confirmation'],
        ])->validate();
        $user = new User(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']]);
        $user->role = StaffRole::from($role);
        $user->is_active = true;
        $user->save();
        Log::notice('staff.provisioned_by_operator', ['subject_id' => $user->id, 'role' => $role]);
        $this->info('Staff provisioned. Mandatory MFA enrollment is required at /admin. No credentials were printed.');

        return self::SUCCESS;
    }
}
