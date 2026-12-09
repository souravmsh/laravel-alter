<?php

namespace Souravmsh\LaravelAlter\Commands;

use Illuminate\Console\Command;
use Souravmsh\LaravelAlter\Services\AlterStatementService;

class StatusCommand extends Command
{
    protected $signature = 'alter:status';

    protected $description = 'Show pending and completed alters';

    public function handle(AlterStatementService $statementService): int
    {
        $rows = $statementService->status();

        $this->table(['File', 'Key', 'Date', 'Type', 'Batch', 'Status'], array_map(fn ($row) => [
            $row['file'],
            $row['key'],
            $row['date'],
            $row['type'] ?? '',
            $row['batch'] ?? '',
            $row['status'],
        ], $rows));

        return self::SUCCESS;
    }
}