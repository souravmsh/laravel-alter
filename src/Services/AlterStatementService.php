<?php

namespace Souravmsh\LaravelAlter\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AlterStatementService
{
    public function __construct(
        private AlterManager $manager,
        private AlterRepository $repository,
    ) {}

    /**
     * Return statements that have not yet been executed, optionally
     * restricted to one file (full name or timestamp-stripped) and/or one
     * key. Already-run statements are always excluded.
     *
     * @return list<array{id: string, file: string, key: string, date: string, action: string|Closure, rollback: string|Closure|null, transaction: ?bool}>
     */
    public function pending(?string $file = null, ?string $key = null, ?string $date = null): array
    {
        $items = $this->manager->load();
        $done = $this->repository->done();

        $pending = array_values(array_filter($items, fn ($item) => ! isset($done[$item['id']])));

        if ($date !== null) {
            $pending = array_values(array_filter($pending, fn ($item) => $this->matchesDate($item, $date)));
        }

        if ($file === null) {
            return $pending;
        }

        $matchesFile = function (array $item) use ($file) {
            return $item['file'] === $file
                || preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', $item['file']) === $file;
        };

        $matchedFiles = array_values(array_unique(array_filter(array_map(
            fn ($item) => $matchesFile($item) ? $item['file'] : null,
            $items,
        ))));

        if (count($matchedFiles) > 1) {
            throw new InvalidArgumentException('More than one file matches. Use the full file name.');
        }

        $pending = array_values(array_filter($pending, $matchesFile));

        if ($key !== null && $key !== '*') {
            $pending = array_values(array_filter($pending, fn ($item) => $item['key'] === $key));
        }

        return $pending;
    }

    /**
     * Return all statements with their completion status.
     *
     * @return list<array{file: string, key: string, date: string, type: string|null, batch: int|null, rollback: bool, status: string}>
     */
    public function status(?string $date = null): array
    {
        $items = $this->manager->load();
        $done = $this->repository->done();

        // The stored date (date at execution) wins over the file date
        // for statements that already ran; pending ones use the file.
        $effectiveDate = function (array $item) use ($done): string {
            $stored = trim((string) (($done[$item['id']]['date'] ?? null) ?? ''));

            return $stored !== '' ? $stored : (string) ($item['date'] ?? '');
        };

        if ($date !== null) {
            $items = array_values(array_filter($items, fn ($item) => $this->matchesDateValue($effectiveDate($item), $date)));
        }

        return array_map(function ($item) use ($done, $effectiveDate) {
            $row = $done[$item['id']] ?? null;

            return [
                'file'     => $item['file'],
                'key'      => $item['key'],
                'date'     => $effectiveDate($item),
                'type'     => $row['type'] ?? null,
                'batch'    => $row['batch'] ?? null,
                'rollback' => ! empty($item['rollback'] ?? null),
                'status'   => $row === null ? 'Pending' : (($row['type'] ?? null) === 'SKIPPED' ? 'Skipped' : 'Done'),
            ];
        }, $items);
    }

    /**
     * Tracking row ids (file::key) whose alter file no longer exists.
     *
     * @return list<string>
     */
    public function orphans(?string $date = null): array
    {
        $done = $this->repository->done();

        $loadedIds = [];
        foreach ($this->manager->load() as $item) {
            $loadedIds[$item['id']] = true;
        }

        $orphans = array_filter(array_keys($done), fn ($id) => ! isset($loadedIds[$id]));

        if ($date !== null) {
            // Only the stored date can identify an orphan's date group;
            // legacy rows without one are excluded when filtering.
            $orphans = array_filter($orphans, fn ($id) => $this->matchesDateValue((string) (($done[$id]['date'] ?? null) ?? ''), $date));
        }

        return array_values($orphans);
    }

    /**
     * Return completed statements that actually ran (skipped statements,
     * stored with the SKIPPED type marker, are excluded), newest first by
     * tracking row. Each item also carries its tracking row's batch and type.
     * Legacy rows skipped before the SKIPPED marker existed have a null
     * type and are treated as executed — see README.
     */
    public function executed(?array $items = null, ?array $done = null): array
    {
        $done ??= $this->repository->done();

        $result = [];
        foreach ($items ?? $this->manager->load() as $item) {
            if (! isset($done[$item['id']]) || ($done[$item['id']]['type'] ?? null) === 'SKIPPED') {
                continue;
            }

            $item['batch'] = $done[$item['id']]['batch'];
            $item['type'] = $done[$item['id']]['type'];
            // Stored date (at execution) wins over an edited file date.
            $storedDate = trim((string) (($done[$item['id']]['date'] ?? null) ?? ''));
            if ($storedDate !== '') {
                $item['date'] = $storedDate;
            }
            $item['_row_id'] = $done[$item['id']]['id'] ?? 0;
            $result[] = $item;
        }

        usort($result, fn ($a, $b) => $b['_row_id'] <=> $a['_row_id']);

        return $result;
    }

    /**
     * Return the completed statements in rollback scope, newest first, plus
     * any orphaned tracking rows (file deleted) that fall in the same scope.
     *
     * Scope is either the last $step executed batches (default 1) or one
     * file (optionally one key), optionally narrowed to one date.
     * Passing both a step and a file/date is invalid.
     *
     * @return array{candidates: list<array>, orphans: list<string>}
     */
    public function rollbackTargets(?int $step = null, ?string $file = null, ?string $key = null, ?string $date = null): array
    {
        if (($file !== null || $date !== null) && $step !== null) {
            throw new \InvalidArgumentException('Use either --step or --date/--file/--key, not both.');
        }

        if ($key !== null && $file === null) {
            throw new \InvalidArgumentException('The --key option requires --file.');
        }

        $items = $this->manager->load();
        $done = $this->repository->done();
        $executed = $this->executed($items, $done);

        $loadedIds = [];
        foreach ($items as $item) {
            $loadedIds[$item['id']] = true;
        }

        // Only rows for statements that actually ran can block a rollback;
        // skipped rows (SKIPPED marker) in a deleted file are irrelevant.
        $orphans = array_filter($done, fn ($row, $id) => ! isset($loadedIds[$id])
            && (($row['type'] ?? null) !== 'SKIPPED'), ARRAY_FILTER_USE_BOTH);

        $matchesFile = function (array $row) use ($file) {
            return $file === null
                || $row['file'] === $file
                || preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', $row['file']) === $file;
        };

        if ($file !== null || $date !== null) {
            if ($file !== null) {
                $matchedFiles = array_values(array_unique(array_filter(array_map(
                    fn ($row) => $matchesFile($row) ? $row['file'] : null,
                    $done,
                ))));

                if (count($matchedFiles) > 1) {
                    throw new InvalidArgumentException('More than one file matches. Use the full file name.');
                }
            }

            $candidates = array_values(array_filter($executed, fn ($item) => ($file === null || $matchesFile($item))
                && ($key === null || $item['key'] === $key)
                && ($date === null || $this->matchesDate($item, $date))));

            $orphans = array_filter($orphans, function ($row) use ($matchesFile, $file, $key, $date) {
                if ($file !== null && ! $matchesFile($row)) {
                    return false;
                }

                if ($key !== null && $row['key'] !== $key) {
                    return false;
                }

                if ($date === null) {
                    return true;
                }

                // Orphans are identified only by their stored date. In a
                // file+date scope an unknown-date orphan in that file
                // blocks conservatively; in a date-only scope it does not.
                return $file !== null
                    ? $this->matchesDateValueOrUnknown((string) ($row['date'] ?? ''), $date)
                    : $this->matchesDateValue((string) ($row['date'] ?? ''), $date);
            });
        } else {
            // Scope batches come from every row that actually ran, including
            // orphaned ones, so a newer orphan-only batch blocks rolling
            // back an older batch out of order.
            $relevant = array_filter($done, fn ($row) => ($row['type'] ?? null) !== 'SKIPPED');
            $batches = array_values(array_unique(array_map(fn ($row) => $row['batch'], $relevant)));
            rsort($batches);
            $scopeBatches = array_slice($batches, 0, $step ?? 1);

            $candidates = array_values(array_filter($executed, fn ($item) => in_array($item['batch'], $scopeBatches, true)));
            $orphans = array_filter($orphans, fn ($row) => in_array($row['batch'], $scopeBatches, true));
        }

        return [
            'candidates' => $candidates,
            'orphans' => array_values(array_keys($orphans)),
        ];
    }

    /**
     * Count matching statements that have not been marked done yet,
     * without writing anything. Lets callers confirm before skipping.
     *
     * @param string      $name File name (with or without timestamp prefix)
     * @param string|null $key  Statement key, or null/"*" for the whole file
     */
    public function skippableCount(?string $name, ?string $key, ?string $date = null): int
    {
        $done = $this->repository->done();

        return count(array_filter(
            $this->matchingItems($name, $key, $date),
            fn ($item) => ! isset($done[$item['id']]),
        ));
    }

    /**
     * Mark matching statements as skipped without executing them.
     *
     * @param string      $name File name (with or without timestamp prefix)
     * @param string|null $key  Statement key, or null/"*" for the whole file
     * @return int Number of statements marked as skipped
     */
    public function skip(?string $name, ?string $key, ?string $date = null): int
    {
        $items = $this->matchingItems($name, $key, $date);

        if ($items === []) {
            return 0;
        }

        $this->repository->ensure();
        $this->backfillDates();

        $done = $this->repository->done();
        $batch = $this->repository->nextBatch();
        $count = 0;

        DB::transaction(function () use ($items, $done, $batch, &$count) {
            foreach ($items as $item) {
                if (! isset($done[$item['id']])) {
                    $this->repository->log($item['file'], $item['key'], $batch, 'SKIPPED', $this->storedDateValue($item));
                    $count++;
                }
            }
        });

        return $count;
    }

    /**
     * Fill missing dates on legacy tracking rows from their alter files.
     * Write-path only: callers must have ensured the table exists;
     * this never creates the table or the date column by itself.
     */
    public function backfillDates(): int
    {
        $done = $this->repository->done();

        if ($done === []) {
            return 0;
        }

        $datesById = [];

        foreach ($this->manager->load() as $item) {
            $row = $done[$item['id']] ?? null;

            if ($row === null || trim((string) ($row['date'] ?? '')) !== '') {
                continue;
            }

            $date = $this->storedDateValue($item);

            if ($date !== null) {
                $datesById[$item['id']] = $date;
            }
        }

        $this->repository->fillMissingDates($datesById);

        return count($datesById);
    }

    private function matchingItems(?string $name, ?string $key, ?string $date = null): array
    {
        if ($name === null && $date === null) {
            throw new InvalidArgumentException('A file name or a date is required.');
        }

        $items = $this->manager->load();

        if ($name !== null) {
            $items = array_filter($items, fn ($item) => $item['file'] === $name
                || preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', $item['file']) === $name);

            if (count(array_unique(array_column($items, 'file'))) > 1) {
                throw new InvalidArgumentException('More than one file matches. Use the full file name.');
            }
        }

        if ($date !== null) {
            $items = array_filter($items, fn ($item) => $this->matchesDate($item, $date));
        }

        if ($key !== null && $key !== '*') {
            $items = array_filter($items, fn ($item) => $item['key'] === $key);
        }

        return array_values($items);
    }

    private function matchesDate(array $item, string $date): bool
    {
        return $this->matchesDateValue((string) ($item['date'] ?? ''), $date);
    }

    private function matchesDateValue(string $stored, string $date): bool
    {
        $stored = trim($stored);
        $date = trim($date);

        $normalizedStored = $stored !== '' ? AlterManager::normalizeDate($stored) : null;
        $normalizedDate = $date !== '' ? AlterManager::normalizeDate($date) : null;

        if ($normalizedStored !== null && $normalizedDate !== null) {
            return $normalizedStored === $normalizedDate;
        }

        return $stored === $date;
    }

    private function matchesDateValueOrUnknown(string $stored, string $date): bool
    {
        return trim($stored) === '' || $this->matchesDateValue($stored, $date);
    }

    private function storedDateValue(array $item): ?string
    {
        $raw = trim((string) ($item['date'] ?? ''));

        return $raw === '' ? null : (AlterManager::normalizeDate($raw) ?? $raw);
    }

    /**
     * Get the full file path pattern for alter files.
     */
    public function altersPath(): string
    {
        return $this->manager->path();
    }
}