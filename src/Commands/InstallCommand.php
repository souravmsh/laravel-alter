<?php

namespace Souravmsh\LaravelAlter\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;
use Souravmsh\LaravelAlter\Services\AlterRepository;

class InstallCommand extends Command
{
    protected $signature = 'alter:install';

    protected $description = 'Install the alters tracking table and the database/alters directory';

    public function handle(AlterRepository $repository): int
    {
        $table = Config::get('alter.table', 'alters');
        $directory = Config::get('alter.directory', 'alters');

        // Ensure the tracking table exists with the configured name.
        if (! Schema::hasTable($table)) {
            Schema::create($table, function ($tableBuilder) {
                $tableBuilder->increments('id');
                $tableBuilder->string('alteration');
                $tableBuilder->string('type')->nullable();
                $tableBuilder->integer('batch');
            });
            $this->components->info("Created table: {$table}");
        } else {
            $this->components->info("Table already exists: {$table}");
        }

        // Ensure the alters directory exists.
        $altersDir = database_path($directory);
        if (! is_dir($altersDir)) {
            mkdir($altersDir, 0755, true);
            $this->components->info("Created directory: database/{$directory}");
        } else {
            $this->components->info("Directory already exists: database/{$directory}");
        }

        $this->components->info('Laravel Alter installed successfully.');

        return self::SUCCESS;
    }
}