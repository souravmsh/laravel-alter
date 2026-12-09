<?php

namespace Souravmsh\LaravelAlter\Commands;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Souravmsh\LaravelAlter\Services\AlterRepository;
use Souravmsh\LaravelAlter\Services\AlterRunner;
use Souravmsh\LaravelAlter\Services\AlterStatementService;
use Throwable;

class RunCommand extends Command
{
    use ConfirmableTrait;

    protected $signature = 'alter
        {--pretend : Show the SQL without running it}
        {--force : Run in production without asking}';

    protected $description = 'Run the pending alters';

    public function handle(
        AlterStatementService $statementService,
        AlterRepository $repository,
        AlterRunner $runner,
    ): int {
        if ($this->option('pretend')) {
            foreach ($statementService->pending() as $item) {
                $this->line($item['id']);

                foreach ($runner->preview($item) as $query) {
                    $this->line('  '.$query);
                }
            }

            return self::SUCCESS;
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
            $pending = $statementService->pending();

            if ($pending === []) {
                $this->components->info('Nothing to alter.');

                return self::SUCCESS;
            }

            $this->components->info('Running alters.');
            $batch = $repository->nextBatch();

            foreach ($pending as $item) {
                $this->components->task($item['id'], fn () => $runner->run($item, $batch));
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}