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
use Souravmsh\LaravelAlter\Commands\Concerns\ParsesDateOption;
use Souravmsh\LaravelAlter\Services\AlterStatementService;

class SkipCommand extends Command
{
    use ConfirmableTrait, FormatsDatabaseErrors, ParsesDateOption;

    protected $signature = 'alter:skip
        {--file= : File name, with or without the timestamp (required unless --date is given)}
        {--key= : Statement key, requires --file (omit, or "*", to skip the whole scope)}
        {--date= : Only pending statements whose Alter::date() matches this date (YYYY-MM-DD); may be combined with --file/--key}
        {--force : Run in production without asking}';

    protected $description = 'Mark alters as done without running them';

    public function handle(AlterStatementService $statementService): int
    {
        [$date, $dateError] = $this->parseDateOption();

        if ($dateError !== null) {
            $this->components->error($dateError);

            return self::FAILURE;
        }

        $file = $this->option('file');
        $name = ($file === null || trim((string) $file) === '') ? null : basename((string) $file, '.php');

        if ($name === null && $date === null) {
            $this->components->error('The --file option is required when --date is not given.');

            return self::FAILURE;
        }

        $key = $this->option('key');
        $key = ($key === null || trim((string) $key) === '') ? null : (string) $key;

        if ($key !== null && $name === null) {
            $this->components->error('The --key option requires --file.');

            return self::FAILURE;
        }

        try {
            $count = $statementService->skippableCount($name, $key, $date);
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
            $count = $statementService->skip($name, $key, $date);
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
