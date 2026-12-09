<?php

namespace Souravmsh\LaravelAlter\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AlterRepository
{
    public function ensure(): void
    {
        $table = config('alter.table', 'alters');

        if (Schema::hasTable($table)) {
            return;
        }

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
    }

    public function done(): array
    {
        $table = config('alter.table', 'alters');

        return Schema::hasTable($table)
            ? DB::table($table)->get()->keyBy(fn ($row) => $row->file.'::'.$row->key)->map(fn ($row) => [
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

        return (int) DB::table($table)->max('batch') + 1;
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