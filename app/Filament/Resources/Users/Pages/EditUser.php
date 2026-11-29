<?php

namespace App\Filament\Resources\Users\Pages;

use App\Actions\SaveStaff;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var User $actor */
        $actor = auth()->user();
        /** @var User $record */
        $data['email'] = $record->email;

        return app(SaveStaff::class)->execute($actor, $record, $data);
    }
}
