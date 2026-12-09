<?php

namespace Souravmsh\LaravelAlter\Services;

use Closure;
use InvalidArgumentException;

class AlterManager
{
    private array $items = [];
    private string $file = '';
    private string $date = '';

    public function path(): string
    {
        return database_path(config('alter.directory', 'alters'));
    }

    public function date(string $date): static
    {
        $this->date = $date;

        return $this;
    }

    public function add(string $key, string|Closure $action, ?bool $transaction = null): static
    {
        $id = $this->file.'::'.$key;

        if (isset($this->items[$id])) {
            throw new InvalidArgumentException("Duplicate key [$key] in {$this->file}.");
        }

        if ($key === '*' || strlen($id) > 255) {
            throw new InvalidArgumentException("Invalid or too long key [$key] in {$this->file}.");
        }

        $this->items[$id] = [
            'id' => $id,
            'file' => $this->file,
            'key' => $key,
            'date' => $this->date,
            'action' => $action,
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
            require $path;
        }

        return array_values($this->items);
    }
}