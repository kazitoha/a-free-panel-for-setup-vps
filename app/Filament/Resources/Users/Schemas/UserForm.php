<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Models\Client;
use App\Models\User;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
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
                                User::ROLE_CLIENT => 'Client — manage only their own domains',
                            ])
                            ->default(User::ROLE_OPERATOR)
                            ->required()
                            ->live()
                            ->helperText('Operators cannot change files, firewall, packages, settings or users. Clients are limited to the domains assigned to their client account.'),

                        Select::make('client_id')
                            ->label('Client account')
                            ->options(fn (): array => Client::query()->orderBy('name')->pluck('name', 'id')->all())
                            ->searchable()
                            ->preload()
                            ->visible(fn (Get $get): bool => $get('role') === User::ROLE_CLIENT)
                            ->required(fn (Get $get): bool => $get('role') === User::ROLE_CLIENT),
                    ])->columns(2),
            ]);
    }
}
