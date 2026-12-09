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
    | Default Transaction Mode
    |--------------------------------------------------------------------------
    |
    | The default transaction behaviour when none is specified on a statement:
    |
    |   null  - Auto-detect (starts a transaction at the first INSERT/UPDATE/DELETE)
    |   true  - Always wrap each statement in a transaction
    |   false - Never start a transaction
    |
    */

    'default_transaction' => null,

];