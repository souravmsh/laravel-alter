<?php

namespace Souravmsh\LaravelAlter\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use RuntimeException;
use Souravmsh\LaravelAlter\Commands\Concerns\FormatsDatabaseErrors;
use Souravmsh\LaravelAlter\Commands\Concerns\ParsesDateOption;
use Souravmsh\LaravelAlter\Services\AlterStatementService;
use Throwable;

class StatusCommand extends Command
{
    use FormatsDatabaseErrors, ParsesDateOption;

    protected $signature = 'alter:status
        {--date= : Only show statements whose date matches this date (YYYY-MM-DD)}';

    protected $description = 'Show pending and completed alters';

    public function handle(AlterStatementService $statementService): int
    {
        [$date, $dateError] = $this->parseDateOption();

        if ($dateError !== null) {
            $this->components->error($dateError);

            return self::FAILURE;
        }

        try {
            $rows = $statementService->status($date);
            $orphans = $statementService->orphans($date);
        } catch (QueryException $e) {
            $this->components->error($this->formatError($e));

            return self::FAILURE;
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->components->error($this->formatError($e));

            return self::FAILURE;
        }

        $this->table(['File', 'Key', 'Date', 'Type', 'Batch', 'Rollback', 'Status'], array_map(fn ($row) => [
            $row['file'],
            $row['key'],
            $row['date'],
            $row['type'] ?? '',
            $row['batch'] ?? '',
            $row['rollback'] ? 'Yes' : 'No',
            $row['status'],
        ], $rows));

        if ($orphans !== []) {
            $this->components->warn('Orphaned tracking rows (alter file missing):');
            foreach ($orphans as $orphan) {
                $this->line('  '.$orphan);
            }
        }

        return self::SUCCESS;
    }
}
