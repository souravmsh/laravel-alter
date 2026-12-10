<?php

namespace Souravmsh\LaravelAlter\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class AlterRepository
{
    public function ensure(): void
    {
        $table = config('alter.table', 'alters');

        if (Schema::hasTable($table)) {
            $this->assertValidShape($table);

            return;
        }

        try {
            Schema::create($table, function ($tableBuilder) {
                $tableBuilder->increments('id');
                $tableBuilder->string('file');
                $tableBuilder->string('key');
                $tableBuilder->string('type')->nullable();
                $tableBuilder->integer('batch');
                $tableBuilder->unique(['file', 'key'], 'alters_file_key_unique');
                $tableBuilder->index('file', 'alters_file_index');
                $tableBuilder->index('key', 'alters_key_index');
                $tableBuilder->index('batch', 'alters_batch_index');
            });
        } catch (QueryException $e) {
            // Another process may have created the table between the check
            // above and this create; accept it if its shape is valid.
            if (! $this->hasValidShape($table)) {
                throw $e;
            }
        }
    }

    private function hasValidShape(string $table): bool
    {
        return Schema::hasTable($table) && $this->shapeIsValid($table);
    }

    private function assertValidShape(string $table): void
    {
        if (! $this->shapeIsValid($table)) {
            throw new RuntimeException(
                "The [{$table}] table exists but does not have the expected shape (columns id, file, key, type, batch and a unique index on file+key). "
                .'Back it up, drop it, and re-run php artisan alter to recreate it.'
            );
        }
    }

    private function shapeIsValid(string $table): bool
    {
        if (! Schema::hasColumns($table, ['id', 'file', 'key', 'type', 'batch'])) {
            return false;
        }

        try {
            foreach (Schema::getIndexes($table) as $index) {
                if (($index['unique'] ?? false) && ($index['columns'] ?? []) === ['file', 'key']) {
                    return true;
                }
            }
        } catch (Throwable) {
            // Index introspection is unavailable on some drivers; the
            // column check above is the fallback guarantee there.
            return true;
        }

        return false;
    }

    public function done(): array
    {
        $table = config('alter.table', 'alters');

        if (Schema::hasTable($table)) {
            $this->assertValidShape($table);
        }

        return Schema::hasTable($table)
            ? DB::table($table)->select(['id', 'file', 'key', 'type', 'batch'])->get()->keyBy(fn ($row) => $row->file.'::'.$row->key)->map(fn ($row) => [
                'id' => (int) $row->id,
                'file' => $row->file,
                'key' => $row->key,
                'batch' => $row->batch,
                'type' => $row->type,
            ])->all()
            : [];
    }

    public function nextBatch(): int
    {
        $table = config('alter.table', 'alters');

        if (! Schema::hasTable($table)) {
            return 1;
        }

        $this->assertValidShape($table);

        return (int) DB::table($table)->max('batch') + 1;
    }

    public function delete(string $file, string $key): void
    {
        $table = config('alter.table', 'alters');

        DB::table($table)->where('file', $file)->where('key', $key)->delete();
    }

    public function log(string $file, string $key, int $batch, ?string $type = null): void
    {
        $table = config('alter.table', 'alters');

        DB::table($table)->insert([
            'file' => $file,
            'key' => $key,
            'type' => $type,
            'batch' => $batch,
        ]);
    }
}