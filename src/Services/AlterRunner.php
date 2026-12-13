<?php

namespace Souravmsh\LaravelAlter\Services;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use WeakMap;

class AlterRunner
{
    private bool $watching = false;
    private bool $opened = false;
    private bool $transactional = false;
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

            try {
                $detectTypes = config('alter.detect_types', true) !== false;
                $storedType = $detectTypes ? ($type ?? $this->detectedType ?? 'MIX') : null;
                $rawDate = trim((string) ($item['date'] ?? ''));
                $storedDate = $rawDate === '' ? null : (AlterManager::normalizeDate($rawDate) ?? $rawDate);
                $this->repository->log($item['file'], $item['key'], $batch, $storedType, $storedDate);
            } catch (Throwable $e) {
                $hint = $e instanceof QueryException && (string) $e->getCode() === '23000'
                    ? ' A tracking row for this statement may already exist.'
                    : '';

                throw new RuntimeException(
                    "Running [{$item['id']}] succeeded, but recording it in the alters table failed: {$e->getMessage()}."
                    ." If a transaction was used, the change was rolled back with it; otherwise the change is applied but unrecorded — check alter:status and the database before re-running.{$hint}",
                    0,
                    $e
                );
            }
        };

        $this->executeWithTransaction($work, $item['transaction'] ?? null);
    }

    public function rollback(array $item): void
    {
        $rollback = $item['rollback'] ?? null;

        if ($rollback === null || $rollback === '') {
            throw new InvalidArgumentException("No rollback defined for [{$item['id']}].");
        }

        $this->detectedType = null;

        $work = function () use ($item, $rollback) {
            $this->execute($rollback);
            $this->watching = false; // the tracking delete must not be detected

            try {
                $this->repository->delete($item['file'], $item['key']);
            } catch (Throwable $e) {
                throw new RuntimeException(
                    "Rollback SQL for [{$item['id']}] ran, but removing its alters row failed: {$e->getMessage()}."
                    .' The inverse may already be applied (unless a transaction rolled it back) while the statement is still marked Done — fix the cause, then remove the alters row manually only once the inverse is confirmed applied, before retrying; otherwise the inverse will run again.',
                    0,
                    $e
                );
            }
        };

        $this->executeWithTransaction($work, $item['transaction'] ?? null);
    }

    /**
     * Combine the global alter.default_transaction switch with the
     * per-statement transaction parameter into a mode:
     *
     *   off   - never start a transaction (global false veto, or explicit false)
     *   force - wrap the whole statement in a transaction from the start
     *           (explicit transaction: true, unless the global veto applies)
     *   auto  - start a transaction at the first data-modifying query
     *           (no explicit statement value; global true or null)
     *
     * @return string 'off'|'force'|'auto'
     */
    private function resolveTransaction(?bool $statement): string
    {
        $global = config('alter.default_transaction', true);

        if (is_string($global)) {
            $global = filter_var($global, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
        }

        if ($global === false || $statement === false) {
            return 'off';
        }

        if ($statement === true) {
            return 'force';
        }

        return 'auto';
    }

    private function executeWithTransaction(Closure $work, ?bool $transaction): void
    {
        match ($this->resolveTransaction($transaction)) {
            'off' => $this->runUnwrapped($work),
            'force' => $this->runForced($work),
            default => $this->detect($work),
        };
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

    /**
     * Run with the whole statement wrapped in a transaction from the start
     * (explicit transaction: true). The hook still captures closure types.
     */
    private function runForced(Closure $work): void
    {
        $this->hookAll();
        $this->watching = true;
        $this->transactional = false;
        $this->opened = false;

        try {
            DB::transaction($work);
        } finally {
            $this->watching = false;
            $this->transactional = false;
            $this->opened = false;
            $this->detectedType = null;
        }
    }

    /**
     * Run without transaction control. The hook is still watching so the
     * query type of closures is captured for the tracking row.
     */
    private function runUnwrapped(Closure $work): void
    {
        $this->hookAll();
        $this->watching = true;
        $this->transactional = false;
        $this->opened = false;

        try {
            $work();
        } finally {
            $this->watching = false;
            $this->transactional = false;
            $this->opened = false;
            $this->detectedType = null;
        }
    }

    private function detect(Closure $work): void
    {
        $connection = DB::connection();
        $this->hookAll();
        $this->watching = true;
        $this->transactional = true;
        $this->opened = false;

        try {
            $work();

            if ($this->opened && $connection->transactionLevel() === 1) {
                $connection->commit();
                $this->opened = false;
            }
        } catch (Throwable $e) {
            if ($this->opened) {
                $this->opened = false;

                try {
                    while ($connection->transactionLevel() > 0) {
                        $connection->rollBack();
                    }
                } catch (Throwable) {
                    // Preserve the original exception; a failed rollback
                    // here usually means the connection is already gone.
                }
            }

            throw $e;
        } finally {
            $this->watching = false;
            $this->transactional = false;
            $this->opened = false;
            $this->detectedType = null;
        }
    }

    /**
     * Register the hook on every configured connection. Type capture works
     * on all of them; transaction control only applies to the default
     * connection, which is where tracking rows are written.
     */
    private function hookAll(): void
    {
        $default = config('database.default');
        $names = array_keys(config('database.connections', []) ?: []);

        if (! in_array($default, $names, true)) {
            $names[] = $default;
        }

        foreach ($names as $name) {
            try {
                $this->hook(DB::connection($name), $name === $default);
            } catch (Throwable) {
                // An unconfigured or unavailable connection simply is not watched.
            }
        }
    }

    private function hook(Connection $connection, bool $controlTransaction = true): void
    {
        if (isset($this->hooked[$connection])) {
            return;
        }

        $this->hooked[$connection] = $controlTransaction ? 1 : 0;

        $connection->beforeExecuting(function (string $query, array $bindings, Connection $connection) use ($controlTransaction) {
            if (! $this->watching || $connection->pretending()) {
                return;
            }

            $verb = $this->typeDetector->verb($query);

            // Capture the query type from the first executed statement (for closures).
            if ($this->detectedType === null) {
                $this->detectedType = $this->mapVerbToType($verb);
            }

            // Transaction control only applies to the default connection in
            // auto mode; schema changes and selects never start one.
            if (! $this->transactional || ! $controlTransaction) {
                return;
            }

            $needsTransaction = in_array($verb, ['insert', 'update', 'delete', 'replace'], true)
                || ($verb === 'select' && (bool) preg_match('/\b(insert|update|delete|replace)\b/i', $query));

            if ($needsTransaction) {
                if (! $this->opened && $connection->transactionLevel() === 0) {
                    $connection->beginTransaction();
                    $this->opened = true;
                }
            } elseif ($this->opened && $connection->transactionLevel() === 1
                && in_array($verb, ['create', 'alter', 'drop', 'truncate', 'rename'], true)) {
                $connection->commit();
                $this->opened = false;
            }
        });
    }

    private function mapVerbToType(string $verb): string
    {
        return $this->typeDetector->mapVerbToType($verb);
    }
}
