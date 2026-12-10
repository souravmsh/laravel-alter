<?php

namespace Souravmsh\LaravelAlter\Services;

class AlterTypeDetector
{
    /**
     * Detect the query type from a raw SQL string.
     *
     * @return string One of: INSERT, UPDATE, DELETE, CREATE, ALTER, DROP,
     *                TRUNCATE, RENAME, REPLACE, MIX
     */
    public function detect(string $sql): string
    {
        return $this->mapVerbToType($this->verb($sql));
    }

    /**
     * The main verb of a SQL statement, lower-cased. For WITH statements the
     * main verb after the CTE definitions is returned (e.g. INSERT in
     * WITH t AS (...) INSERT ...), falling back to any data-modifying verb
     * present, then SELECT.
     */
    public function verb(string $sql): string
    {
        $pattern = '~^(?:\s|[(]|--[^\n]*\n|#[^\n]*\n|[/][*].*?[*][/])*(\w+)~s';

        if (! preg_match($pattern, $sql, $match)) {
            return '';
        }

        $verb = strtolower($match[1] ?? '');

        if ($verb !== 'with') {
            return $verb;
        }

        if (preg_match_all('/\)\s*(insert|update|delete|replace|select)\b/i', $sql, $matches) && $matches[1] !== []) {
            return strtolower(end($matches[1]));
        }

        if (preg_match('/\b(insert|update|delete|replace)\b/i', $sql, $dml)) {
            return strtolower($dml[1]);
        }

        return preg_match('/\bselect\b/i', $sql) ? 'select' : $verb;
    }

    public function mapVerbToType(string $verb): string
    {
        return match ($verb) {
            'insert', 'replace' => 'INSERT',
            'update' => 'UPDATE',
            'delete' => 'DELETE',
            'create' => 'CREATE',
            'alter' => 'ALTER',
            'drop' => 'DROP',
            'truncate' => 'TRUNCATE',
            'rename' => 'RENAME',
            default => 'MIX',
        };
    }
}
