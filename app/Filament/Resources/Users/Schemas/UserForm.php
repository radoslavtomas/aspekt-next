<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Enums\StaffRole;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')->required()->maxLength(255),
                TextInput::make('email')->email()->required()->maxLength(255)->unique(ignoreRecord: true)
                    ->disabledOn('edit')->dehydrated(fn (string $operation): bool => $operation === 'create'),
                Select::make('role')->options(collect(StaffRole::cases())->mapWithKeys(fn (StaffRole $role): array => [$role->value => $role->label()])->all())->required(),
                Toggle::make('is_active')->required()->default(false),
                TextInput::make('password')->password()->required()->minLength(14)->maxLength(255)->visibleOn('create'),
            ]);
    }
}
