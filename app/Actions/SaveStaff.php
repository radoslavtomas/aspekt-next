<?php

namespace App\Actions;

use App\Enums\StaffRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class SaveStaff
{
    /** @param array{name: string, email: string, role: string, is_active: bool, password?: string} $data */
    public function execute(User $actor, ?User $record, array $data): User
    {
        return DB::transaction(function () use ($actor, $record, $data): User {
            // Serialize privilege changes on the administrator set on both supported engines.
            $admins = User::query()->where('role', StaffRole::Administrator)->orderBy('id')->lockForUpdate()->get();
            $actor = User::query()->lockForUpdate()->findOrFail($actor->getKey());
            $record = $record ? User::query()->lockForUpdate()->findOrFail($record->getKey()) : new User;
            Gate::forUser($actor)->authorize($record->exists ? 'update' : 'create', $record->exists ? $record : User::class);
            $role = StaffRole::from($data['role']);
            $active = $data['is_active'];
            $losesAdmin = $record->role === StaffRole::Administrator && $record->is_active
                && ($role !== StaffRole::Administrator || ! $active);
            if (($record->is($actor) && ($role !== $actor->role || ! $active))
                || ($losesAdmin && $admins->where('is_active', true)->count() <= 1)) {
                throw ValidationException::withMessages(['data.role' => 'You cannot remove your own access or the last active administrator.']);
            }
            $record->fill(['name' => $data['name'], 'email' => $data['email']]);
            $record->role = $role;
            $record->is_active = $active;
            if (! $record->exists) {
                $record->password = $data['password'] ?? throw new \LogicException('Initial password required.');
            }
            $record->save();
            Log::notice('staff.saved', ['actor_id' => $actor->id, 'subject_id' => $record->id, 'role' => $role->value, 'active' => $active]);

            return $record;
        }, 3);
    }
}
