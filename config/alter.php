<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Alter Tracking Table
    |--------------------------------------------------------------------------
    |
    | The name of the database table used to track executed alter statements.
    |
    */

    'table' => 'alters',

    /*
    |--------------------------------------------------------------------------
    | Alter Files Directory
    |--------------------------------------------------------------------------
    |
    | The directory where alter files are stored. Relative to database_path().
    |
    */

    'directory' => 'alters',

    /*
    |--------------------------------------------------------------------------
    | Run Lock
    |--------------------------------------------------------------------------
    |
    | The lock key and TTL (in seconds) used to prevent concurrent alter runs.
    |
    */

    'lock' => [
        'key' => 'laravel-alter',
        'ttl' => 3600,
    ],

    /*
    |--------------------------------------------------------------------------
    | Auto Detect Query Types
    |--------------------------------------------------------------------------
    |
    | When enabled, the package will attempt to detect the SQL type (INSERT,
    | UPDATE, CREATE, etc.) of each statement and store it in the `type`
    | column of the alters table.
    |
    */

    'detect_types' => true,

    /*
    |--------------------------------------------------------------------------
    | Global Transaction Switch
    |--------------------------------------------------------------------------
    |
    | The global transaction behaviour for every statement, combined with the
    | per-statement transaction parameter (4th add() argument):
    |
    |   true  - Transactions enabled by default for data commands
    |           (INSERT/REPLACE/UPDATE/DELETE). A statement may opt out
    |           individually with transaction: false.
    |   false - Transactions disabled application-wide. Even a statement
    |           passing transaction: true will not start one.
    |   null  - Auto-detect by command (same effect as true for data
    |           commands; kept for backwards compatibility).
    |
    | Transactions are never started for schema changes or SELECTs,
    | regardless of these settings.
    |
    */

    'default_transaction' => true,

];