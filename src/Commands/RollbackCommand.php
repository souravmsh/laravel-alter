<?php

namespace Souravmsh\LaravelAlter\Commands;

use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use RuntimeException;
use Souravmsh\LaravelAlter\Commands\Concerns\FormatsDatabaseErrors;
use Souravmsh\LaravelAlter\Commands\Concerns\ParsesDateOption;
use Souravmsh\LaravelAlter\Services\AlterRunner;
use Souravmsh\LaravelAlter\Services\AlterStatementService;
use Throwable;

class RollbackCommand extends Command
{
    use FormatsDatabaseErrors, ParsesDateOption;

    protected $signature = 'alter:rollback
        {--step= : Number of the most recent executed batches to roll back (default: 1)}
        {--file= : File name, with or without the timestamp}
        {--key= : Statement key, requires --file}
        {--date= : Only completed statements whose date matches this date (YYYY-MM-DD); cannot be combined with --step}';

    protected $description = 'Roll back completed alters that define a rollback';

    public function handle(AlterStatementService $statementService, AlterRunner $runner): int
    {
        $step = $this->option('step');
        $file = $this->option('file') !== null ? basename((string) $this->option('file'), '.php') : null;
        $key = $this->option('key');

        [$date, $dateError] = $this->parseDateOption();

        if ($dateError !== null) {
            $this->components->error($dateError);

            return self::FAILURE;
        }

        if ($step !== null && (! ctype_digit((string) $step) || (int) $step < 1)) {
            $this->components->error('The --step option must be a positive integer.');

            return self::FAILURE;
        }

        if ($step !== null && ($file !== null || $date !== null)) {
            $this->components->error('Use either --step or --date/--file/--key, not both.');

            return self::FAILURE;
        }

        if ($key !== null && $file === null) {
            $this->components->error('The --key option requires --file.');

            return self::FAILURE;
        }

        $targeted = $file !== null && $key !== null;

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
            // Fetch targets only after locking, so the snapshot cannot go
            // stale while waiting on the confirmation prompt or the lock.
            ['candidates' => $candidates, 'orphans' => $orphans] = $statementService->rollbackTargets(
                $step !== null ? (int) $step : null,
                $file,
                $key !== null ? (string) $key : null,
                $date,
            );

            if ($orphans !== []) {
                $this->components->error('Cannot roll back, the alter file no longer exists for:');
                foreach ($orphans as $orphan) {
                    $this->line('  '.$orphan);
                }

                return self::FAILURE;
            }

            $rollbackable = array_values(array_filter($candidates, fn ($item) => $this->hasRollback($item)));
            $irreversible = array_values(array_filter($candidates, fn ($item) => ! $this->hasRollback($item)));

            if ($candidates === []) {
                if ($targeted) {
                    $this->components->error('No completed statement found. Check alter:status.');

                    return self::FAILURE;
                }

                $this->components->info($date !== null
                    ? "Nothing to roll back for date [{$date}]."
                    : 'Nothing to roll back.');

                return self::SUCCESS;
            }

            if ($targeted && $rollbackable === []) {
                $this->components->error("No rollback defined for [{$candidates[0]['id']}].");

                return self::FAILURE;
            }

            if ($rollbackable === []) {
                $this->reportSkipped($irreversible);
                $this->components->info('Nothing rolled back.');

                return self::SUCCESS;
            }

            $this->components->info('Rolling back alters.');

            foreach ($rollbackable as $item) {
                $this->extendExecutionLock($lock, $lockTtl);

                $this->components->task($item['id'], fn () => $runner->rollback($item));
            }

            if ($irreversible !== []) {
                $this->reportSkipped($irreversible);
            }

            $this->components->info(count($rollbackable).' statement(s) rolled back. Statements stay pending and will run again on the next alter run unless skipped.');
        } catch (QueryException $e) {
            // QueryException extends RuntimeException, so it must be caught
            // before the RuntimeException branch to keep its error hint.
            $this->components->error($this->formatError($e));

            return self::FAILURE;
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->components->error($this->formatError($e));

            return self::FAILURE;
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }

    /**
     * Rollback has no --force bypass: in production it always asks.
     * Local environments proceed without prompting (Laravel convention);
     * non-interactive runs get the default "No" and cancel.
     */
    private function confirmToProceed(): bool
    {
        $laravel = $this->getLaravel();

        if ($laravel !== null && $laravel->environment() === 'local') {
            return true;
        }

        return $this->confirm('Application In Production! Are you sure you want to roll back alters?', false);
    }

    private function extendExecutionLock(object $lock, int $ttl): void
    {
        if (! method_exists($lock, 'extend')) {
            return;
        }

        if ($lock->extend($ttl) === false) {
            throw new RuntimeException('Execution lock was lost during rollback; re-run the command to resume.');
        }
    }

    private function hasRollback(array $item): bool
    {
        $rollback = $item['rollback'] ?? null;

        return $rollback instanceof Closure || (is_string($rollback) && trim($rollback) !== '');
    }

    private function reportSkipped(array $irreversible): void
    {
        $this->components->warn('Skipped '.count($irreversible).' statement(s) — no rollback defined (still done):');

        foreach ($irreversible as $item) {
            $this->line('  '.$item['id']);
        }
    }
}
