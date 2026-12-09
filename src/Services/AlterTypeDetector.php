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
        $pattern = '/^(?:\s|[(]|--[^\n]*\n|#[^\n]*\n|[/][*].*?[*][/])*(\w+)/s';

        if (! preg_match($pattern, $sql, $match)) {
            return 'MIX';
        }

        $verb = strtolower($match[1] ?? '');

        return $this->mapVerbToType($verb);
    }

    private function mapVerbToType(string $verb): string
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