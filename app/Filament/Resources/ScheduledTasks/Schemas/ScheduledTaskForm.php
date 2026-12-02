<?php

namespace App\Filament\Resources\ScheduledTasks\Schemas;

use App\Rules\ValidCronExpression;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ScheduledTaskForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Task')
                    ->description('Commands run as the web server user (www-data), not as root.')
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(120),

                        Textarea::make('command')
                            ->required()
                            ->rows(3)
                            ->columnSpanFull()
                            ->helperText('Example: php /var/www/smaitbd.com/artisan schedule:run'),

                        TextInput::make('cron_expression')
                            ->label('Cron expression')
                            ->required()
                            ->default('* * * * *')
                            ->rule(new ValidCronExpression)
                            ->helperText('* * * * * = every minute · */15 * * * * = every 15 min · 0 3 * * * = daily 03:00'),

                        TextInput::make('timezone')
                            ->required()
                            ->default('Asia/Dhaka')
                            ->rule('timezone')
                            ->helperText('e.g. Asia/Dhaka, UTC'),

                        Toggle::make('is_active')
                            ->label('Enabled')
                            ->default(true),
                    ]),
            ]);
    }
}
