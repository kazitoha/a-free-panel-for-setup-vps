<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Models\User;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Account')
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(120),

                        TextInput::make('email')
                            ->label('Email address')
                            ->email()
                            ->required()
                            ->maxLength(190)
                            ->unique(ignoreRecord: true),

                        TextInput::make('password')
                            ->password()
                            ->revealable()
                            ->maxLength(255)
                            ->required(fn (string $operation): bool => $operation === 'create')
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->helperText('Leave blank to keep the current password.'),

                        Select::make('role')
                            ->options([
                                User::ROLE_ADMIN => 'Administrator — full access, can change the server',
                                User::ROLE_OPERATOR => 'Operator — read-only monitoring access',
                            ])
                            ->default(User::ROLE_OPERATOR)
                            ->required()
                            ->helperText('Operators cannot change files, firewall, packages, settings or users.'),
                    ])->columns(2),
            ]);
    }
}
