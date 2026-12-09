<?php

namespace Souravmsh\LaravelAlter\Commands;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use InvalidArgumentException;
use Souravmsh\LaravelAlter\Services\AlterStatementService;

class SkipCommand extends Command
{
    use ConfirmableTrait;

    protected $signature = 'alter:skip
        {file : File name, with or without the timestamp}
        {key : Statement key, or "*" for the whole file}
        {--force : Run in production without asking}';

    protected $description = 'Mark alters as done without running them';

    public function handle(AlterStatementService $statementService): int
    {
        $name = basename($this->argument('file'), '.php');
        $key = $this->argument('key');

        try {
            $count = $statementService->skip($name, $key);
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if ($count === 0) {
            $this->components->error('No matching statement found. Check alter:status.');

            return self::FAILURE;
        }

        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $this->components->info("Skipped $count statement(s).");

        return self::SUCCESS;
    }
}