<?php

namespace Souravmsh\LaravelAlter\Services;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class AlterManager
{
    private array $items = [];
    private string $file = '';
    private string $date = '';

    public function path(): string
    {
        $directory = (string) config('alter.directory', 'alters');

        if (preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $directory) || preg_match('#^[a-zA-Z]:#', $directory)) {
            throw new InvalidArgumentException("Invalid alter directory [{$directory}].");
        }

        return database_path($directory);
    }

    public function date(string $date): static
    {
        if (trim($date) === '') {
            throw new InvalidArgumentException('Alter date cannot be empty.');
        }

        $this->date = $date;

        return $this;
    }

    /**
     * Normalize a date label to Y-m-d (day granularity), accepting
     * -, / or _ separators and an optional time suffix. Returns null
     * for anything that is not a valid calendar date in that shape.
     */
    public static function normalizeDate(string $date): ?string
    {
        $date = trim($date);

        if (preg_match('/^(\d{4})[-\/_](\d{1,2})[-\/_](\d{1,2})(?:[\sTt,].*)?$/', $date, $matches) !== 1) {
            return null;
        }

        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $day = (int) $matches[3];

        return checkdate($month, $day, $year)
            ? sprintf('%04d-%02d-%02d', $year, $month, $day)
            : null;
    }

    public function add(string $key, string|Closure $action, string|Closure|null $rollback = null, ?bool $transaction = null): static
    {
        $id = $this->file.'::'.$key;

        if (isset($this->items[$id])) {
            throw new InvalidArgumentException("Duplicate key [$key] in {$this->file}.");
        }

        if (trim($key) === '' || $key === '*' || strlen($id) > 255) {
            throw new InvalidArgumentException("Invalid or too long key [$key] in {$this->file}.");
        }

        if (is_string($rollback) && trim($rollback) === '') {
            $rollback = null;
        }

        $this->items[$id] = [
            'id' => $id,
            'file' => $this->file,
            'key' => $key,
            'date' => $this->date,
            'action' => $action,
            'rollback' => $rollback,
            'transaction' => $transaction,
        ];

        return $this;
    }

    /** All statements, in file name order and then top to bottom. */
    public function load(): array
    {
        $this->items = [];
        $files = glob($this->path().'/*.php') ?: [];
        sort($files);

        foreach ($files as $path) {
            $this->file = basename($path, '.php');
            $this->date = '';

            try {
                require $path;
            } catch (Throwable $e) {
                throw new RuntimeException("Failed to load alter file [{$path}]: {$e->getMessage()}", 0, $e);
            }
        }

        return array_values($this->items);
    }
}