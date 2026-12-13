<?php

namespace Souravmsh\LaravelAlter\Commands;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Souravmsh\LaravelAlter\Commands\Concerns\FormatsDatabaseErrors;
use Souravmsh\LaravelAlter\Commands\Concerns\ParsesDateOption;
use Souravmsh\LaravelAlter\Services\AlterRepository;
use Souravmsh\LaravelAlter\Services\AlterRunner;
use Souravmsh\LaravelAlter\Services\AlterStatementService;
use Throwable;

class RunCommand extends Command
{
    use ConfirmableTrait, FormatsDatabaseErrors, ParsesDateOption;

    protected $signature = 'alter
        {--file= : File name, with or without the timestamp (only pending statements in this file run)}
        {--key= : Statement key, requires --file (only this pending statement runs)}
        {--date= : Only pending statements whose Alter::date() matches this date (YYYY-MM-DD); may be combined with --file/--key}
        {--force : Run in production without asking}';

    protected $description = 'Run the pending alters';

    public function handle(
        AlterStatementService $statementService,
        AlterRepository $repository,
        AlterRunner $runner,
    ): int {
        $fileOption = $this->option('file');
        $keyOption = $this->option('key');
        $file = ($fileOption === null || trim((string) $fileOption) === '') ? null : basename((string) $fileOption, '.php');
        $key = ($keyOption === null || trim((string) $keyOption) === '') ? null : (string) $keyOption;

        [$date, $dateError] = $this->parseDateOption();

        if ($dateError !== null) {
            $this->components->error($dateError);

            return self::FAILURE;
        }

        if ($key !== null && $file === null) {
            $this->components->error('The --key option requires --file.');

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
            $repository->ensure();
            $statementService->backfillDates();
            $pending = $statementService->pending($file, $key, $date);

            if ($pending === []) {
                if ($key !== null && $key !== '*' && $file !== null) {
                    $this->components->error("No pending statement found for [{$file}::{$key}]. It may already have run. Check alter:status.");

                    return self::FAILURE;
                }

                if ($file !== null && $date !== null) {
                    $this->components->error("No pending statements found in file [{$file}] for date [{$date}]. Check alter:status.");

                    return self::FAILURE;
                }

                if ($file !== null) {
                    $this->components->error("No pending statements found in file [{$file}]. Check alter:status.");

                    return self::FAILURE;
                }

                if ($date !== null) {
                    $this->components->error("No pending statements found for date [{$date}]. It may already have run. Check alter:status.");

                    return self::FAILURE;
                }

                $this->components->info('Nothing to alter.');

                return self::SUCCESS;
            }

            $this->components->info('Running alters.');
            $batch = $repository->nextBatch();

            foreach ($pending as $item) {
                $this->extendExecutionLock($lock, $lockTtl);

                $this->components->task($item['id'], fn () => $runner->run($item, $batch));
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->components->error($this->formatError($e));

            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }

    private function extendExecutionLock(object $lock, int $ttl): void
    {
        if (! method_exists($lock, 'extend')) {
            return;
        }

        if ($lock->extend($ttl) === false) {
            throw new \RuntimeException('Execution lock was lost during the run; re-run php artisan alter to resume.');
        }
    }
}