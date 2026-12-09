<?php

namespace Souravmsh\LaravelAlter\Commands;

use Illuminate\Console\Command;

class HelpCommand extends Command
{
    protected $signature = 'alter:help';

    protected $description = 'List all alter commands and options';

    public function handle(): int
    {
        $this->table(['Command', 'What it does'], [
            ['php artisan alter:install', 'Install the alters table and database/alters directory'],
            ['php artisan alter', 'Run pending alters'],
            ['php artisan alter --pretend', 'Show the SQL without running it'],
            ['php artisan alter --force', 'Run in production without asking'],
            ['php artisan alter:make user_changes', 'Create a new alter file'],
            ['php artisan alter:status', 'Show pending and completed alters'],
            ['php artisan alter:skip user_changes add-phone', 'Mark one statement as done'],
            ['php artisan alter:skip user_changes "*"', 'Mark the whole file as done'],
            ['php artisan alter:skip ... --force', 'Skip in production without asking'],
            ['php artisan alter:help', 'Show this list'],
        ]);

        return self::SUCCESS;
    }
}