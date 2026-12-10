<?php

namespace Souravmsh\LaravelAlter\Commands;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use RuntimeException;
use Souravmsh\LaravelAlter\Commands\Concerns\FormatsDatabaseErrors;
use Souravmsh\LaravelAlter\Services\AlterStatementService;

class SkipCommand extends Command
{
    use ConfirmableTrait, FormatsDatabaseErrors;

    protected $signature = 'alter:skip
        {--file= : File name, with or without the timestamp (required)}
        {--key= : Statement key (omit, or "*", to skip the whole file)}
        {--force : Run in production without asking}';

    protected $description = 'Mark alters as done without running them';

    public function handle(AlterStatementService $statementService): int
    {
        $file = $this->option('file');

        if ($file === null || trim((string) $file) === '') {
            $this->components->error('The --file option is required.');

            return self::FAILURE;
        }

        $name = basename((string) $file, '.php');
        $key = $this->option('key');
        $key = ($key === null || trim((string) $key) === '') ? null : (string) $key;

        try {
            $count = $statementService->skippableCount($name, $key);
        } catch (InvalidArgumentException|RuntimeException $e) {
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

        $lockKey = Config::get('alter.lock.key', 'laravel-alter');
        $lockTtl = Config::get('alter.lock.ttl', 3600);

        $lock = Cache::lock($lockKey, $lockTtl);

        if (! $lock->get()) {
            $this->components->error('Another alter run is in progress.');

            return self::FAILURE;
        }

        try {
            $count = $statementService->skip($name, $key);
        } catch (QueryException $e) {
            // QueryException extends RuntimeException, so it must be caught
            // before the RuntimeException branch to keep its error hint.
            $this->components->error($this->formatError($e));

            return self::FAILURE;
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        } finally {
            $lock->release();
        }

        $this->components->info("Skipped $count statement(s).");

        return self::SUCCESS;
    }
}
