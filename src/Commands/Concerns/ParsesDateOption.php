<?php

namespace Souravmsh\LaravelAlter\Commands\Concerns;

use Souravmsh\LaravelAlter\Services\AlterManager;

trait ParsesDateOption
{
    /**
     * Resolve the --date option to a canonical Y-m-d date.
     *
     * @return array{0: string|null, 1: string|null} [date, error]
     */
    private function parseDateOption(): array
    {
        $raw = $this->option('date');

        if ($raw === null) {
            return [null, null];
        }

        $normalized = AlterManager::normalizeDate((string) $raw);

        if ($normalized === null) {
            return [null, 'The --date option must be a date such as 2026-12-09.'];
        }

        return [$normalized, null];
    }
}
