<?php

namespace Souravmsh\LaravelAlter\Services;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Souravmsh\LaravelAlter\Services\AlterTypeDetector;
use Throwable;
use WeakMap;

class AlterRunner
{
    private bool $watching = false;
    private bool $opened = false;
    private WeakMap $hooked;
    private ?string $detectedType = null;

    public function __construct(
        private AlterRepository $repository,
        private AlterTypeDetector $typeDetector,
    ) {
        $this->hooked = new WeakMap;
    }

    public function run(array $item, int $batch): void
    {
        $this->detectedType = null;

        $work = function () use ($item, $batch) {
            $type = $this->detectTypeFromAction($item['action']);
            $this->execute($item['action']);
            $this->watching = false; // the tracking insert must not be detected
            $this->repository->log($item['file'], $item['key'], $batch, $type ?? $this->detectedType);
        };

        match ($item['transaction']) {
            true => DB::transaction($work),
            false => $work(),
            null => $this->detect($work),
        };
    }

    /** SQL the statement would send, without changing anything. */
    public function preview(array $item): array
    {
        return array_column(DB::pretend(fn () => $this->execute($item['action'])), 'query');
    }

    private function execute(string|Closure $action): void
    {
        is_string($action) ? DB::unprepared($action) : $action();
    }

    /**
     * Detect the query type from a raw SQL string. Returns null for closures
     * so the type can be captured from the first query executed during the run.
     */
    private function detectTypeFromAction(string|Closure $action): ?string
    {
        if (! is_string($action)) {
            return null;
        }

        return $this->typeDetector->detect($action);
    }

    private function detect(Closure $work): void
    {
        $connection = DB::connection();
        $this->hook($connection);
        $this->watching = true;
        $this->opened = false;

        try {
            $work();

            if ($this->opened) {
                $connection->commit();
            }
        } catch (Throwable $e) {
            if ($this->opened) {
                $connection->rollBack();
            }

            throw $e;
        } finally {
            $this->watching = false;
            $this->opened = false;
            $this->detectedType = null;
        }
    }

    private function hook(Connection $connection): void
    {
        if (isset($this->hooked[$connection])) {
            return;
        }

        $this->hooked[$connection] = true;

        $pattern = '/^(?:\s|[(]|--[^\n]*\n|#[^\n]*\n|[/][*].*?[*][/])*(\w+)/s';

        $connection->beforeExecuting(function (string $query, array $bindings, Connection $connection) use ($pattern) {
            if (! $this->watching || $connection->pretending()) {
                return;
            }

            // Capture the query type from the first executed statement (for closures).
            if ($this->detectedType === null) {
                preg_match($pattern, $query, $match);
                $verb = strtolower($match[1] ?? '');
                $this->detectedType = $this->mapVerbToType($verb);
            }

            // Determine the verb for transaction control logic.
            preg_match($pattern, $query, $match);
            $verb = strtolower($match[1] ?? '');

            if (in_array($verb, ['insert', 'update', 'delete', 'replace'], true)) {
                if (! $this->opened && $connection->transactionLevel() === 0) {
                    $connection->beginTransaction();
                    $this->opened = true;
                }
            } elseif ($this->opened && in_array($verb, ['create', 'alter', 'drop', 'truncate', 'rename'], true)) {
                $this->opened = false;
                $connection->commit();
            }
        });
    }

    private function mapVerbToType(string $verb): string
    {
        return $this->typeDetector->mapVerbToType($verb);
    }
}