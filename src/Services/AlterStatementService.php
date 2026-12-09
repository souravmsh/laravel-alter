<?php

namespace Souravmsh\LaravelAlter\Services;

use Souravmsh\LaravelAlter\Services\AlterManager;
use Souravmsh\LaravelAlter\Services\AlterRepository;

class AlterStatementService
{
    public function __construct(
        private AlterManager $manager,
        private AlterRepository $repository,
    ) {}

    /**
     * Return all statements that have not yet been executed.
     *
     * @return list<array{id: string, file: string, key: string, date: string, action: string|Closure, transaction: ?bool}>
     */
    public function pending(): array
    {
        $items = $this->manager->load();
        $done = $this->repository->done();

        return array_values(array_filter($items, fn ($item) => ! isset($done[$item['id']])));
    }

    /**
     * Return all statements with their completion status.
     *
     * @return list<array{file: string, key: string, date: string, type: string|null, batch: int|null, status: string}>
     */
    public function status(): array
    {
        $items = $this->manager->load();
        $done = $this->repository->done();

        return array_map(fn ($item) => [
            'file'   => $item['file'],
            'key'    => $item['key'],
            'date'   => $item['date'],
            'type'   => $done[$item['id']]['type'] ?? null,
            'batch'  => $done[$item['id']]['batch'] ?? null,
            'status' => isset($done[$item['id']]) ? 'Done' : 'Pending',
        ], $items);
    }

    /**
     * Mark matching statements as done without executing them.
     *
     * @param string $name      File name (with or without timestamp prefix)
     * @param string $key       Statement key, or "*" for the whole file
     * @return int Number of statements marked as done
     */
    public function skip(string $name, string $key): int
    {
        $items = array_filter($this->manager->load(), fn ($item) => $item['file'] === $name
            || preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', $item['file']) === $name);

        if (count(array_unique(array_column($items, 'file'))) > 1) {
            throw new \InvalidArgumentException('More than one file matches. Use the full file name.');
        }

        if ($key !== '*') {
            $items = array_filter($items, fn ($item) => $item['key'] === $key);
        }

        $done = $this->repository->done();
        $batch = $this->repository->nextBatch();
        $count = 0;

        foreach ($items as $item) {
            if (! isset($done[$item['id']])) {
                $this->repository->log($item['file'], $item['key'], $batch, null);
                $count++;
            }
        }

        return $count;
    }

    /**
     * Get the full file path pattern for alter files.
     */
    public function altersPath(): string
    {
        return $this->manager->path();
    }
}