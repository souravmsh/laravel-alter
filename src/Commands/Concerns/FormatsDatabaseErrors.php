<?php

namespace Souravmsh\LaravelAlter\Commands\Concerns;

use Illuminate\Database\QueryException;
use Throwable;

trait FormatsDatabaseErrors
{
    private function formatError(Throwable $e): string
    {
        $query = $e;
        while ($query !== null && ! $query instanceof QueryException) {
            $query = $query->getPrevious();
        }

        if (! $query instanceof QueryException) {
            return $e->getMessage();
        }

        $code = (string) $query->getCode();
        $message = $query->getMessage();
        $hint = '';

        if ($code === '23000' || stripos($message, 'foreign key') !== false || stripos($message, 'integrity constraint') !== false) {
            $hint = 'Hint: an integrity constraint blocked this statement (foreign key or unique). Check referencing/existing rows; delete child rows first where relevant. Foreign-key checks are never disabled automatically.';
        } elseif (in_array($code, ['40001', '40P01', '55P03'], true)
            || stripos($message, 'deadlock') !== false
            || stripos($message, 'lock wait') !== false
            || stripos($message, 'lock timeout') !== false
            || stripos($message, 'could not obtain lock') !== false
            || stripos($message, 'database is locked') !== false
            || stripos($message, 'database table is locked') !== false) {
            $hint = 'Hint: the database reported a deadlock or lock timeout. The failed statement was not recorded where a transaction applied; wait and re-run the command.';
        } elseif ($code === '42S02' || stripos($message, 'no such table') !== false || stripos($message, "doesn't exist") !== false) {
            $hint = 'Hint: a table is missing. The alters tracking table is created automatically by php artisan alter; otherwise check the statement.';
        }

        return $hint === '' ? $e->getMessage() : "{$e->getMessage()} {$hint}";
    }
}
