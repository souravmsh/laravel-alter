# Laravel Alter Documentation

Laravel Alter (`souravmsh/laravel-alter`) runs small database changes once each, from timestamped files, and records them in an `alters` table shaped like Laravel's `migrations` table. It complements migrations and does not replace them: run `php artisan migrate` first, then `php artisan alter`. It has been tested on Laravel 12 with SQLite and MariaDB 10.11.

## How it works
- **Files:** `database/alters/<timestamp>_<name>.php`, created by `alter:make`.
- **Statements:** each file chains `Alter::date(...)->add(key, sql or function)`. The key is unique inside its file.
- **Identity:** file name + key. Never rename either after the statement has run.
- **Order:** files by name, then statements top to bottom.
- **Batches:** statements run together share one batch number.
- **Failure:** the run stops at the first error. The failed statement is not recorded, so the next run retries it unless you skip it.
- **Transactions:** inserts, updates and deletes are wrapped automatically. Schema changes never are.
- **No rollback:** to undo a change, add a new statement.

### Multiple dates and keys in a single file
You can use multiple dates and multiple keys within one alter file. Each `->add()` call uses the most recently set date via `Alter::date(...)`. Statements run top-to-bottom, and files run in name order.
```php
Alter::date('2026-12-09')
    ->add('create-column-users-phone', fn () => Schema::table('users', fn ($t) => $t->string('phone')))
Alter::date('2026-12-10')
    ->add('update-users-status', "UPDATE users SET status = 'active'")
Alter::date('2026-12-11')
    ->add('drop-column-users-nickname', fn () => Schema::table('users', fn ($t) => $t->dropColumn('nickname')))
```
Each statement is uniquely identified by **file name + key**. If you reuse the same key within the same file, the package throws a duplicate key error. You can safely reuse the same key across different files.

## Naming
| Item | Name |
| --- | --- |
| Package | `souravmsh/laravel-alter` |
| Namespace | `Souravmsh\LaravelAlter` |
| Facade | `Alter` |
| Commands | `php artisan alter` and `alter:` subcommands |
| Folder | `database/alters` |
| Tracking table | `alters` |

## Installation and usage
The package name is `souravmsh/laravel-alter`, with the namespace `Souravmsh\LaravelAlter`. Until it is published, add it to your app as a Composer path repository.
```bash
composer config repositories.alter path ../laravel-alter
composer require souravmsh/laravel-alter:@dev
php artisan alter:install
php artisan alter:make user_changes
```
This creates a file such as `database/alters/2026_12_08_233800_user_changes.php`:
```php
<?php
use Souravmsh\LaravelAlter\Facades\Alter;
use Illuminate\Support\Facades\Schema;
Alter::date('2026-12-09')
    ->add('create-column-users-phone', fn () => Schema::table('users', function ($t) {
        $t->string('phone', 20)->nullable();
    }))
    ->add('drop-column-users-nickname', fn () => Schema::table('users', function ($t) {
        $t->dropColumn('nickname');
    }))
    ->add('update-users-status', "UPDATE users SET status = 'active' WHERE status IS NULL");
```
Every statement uses `add()`, with one statement in each.

### Transactions
A transaction saves a data change and its tracking row together, or neither. You normally don't need to set anything.
| What you pass | Behaviour |
| --- | --- |
| Nothing | Starts a transaction at the first `INSERT`, `UPDATE` or `DELETE`, in raw SQL or a function |
| `transaction: true` | Wraps the whole statement from the start |
| `transaction: false` | Never starts one |
Detection checks each query just before it runs, using Laravel's `beforeExecuting` hook. Schema changes and `TRUNCATE` do not start a transaction. If one follows a data change, the package commits first, so the two are not saved as one unit.
Set `transaction: false` for large chunked updates, to avoid holding locks for a long time. Make those safe to repeat.
```php
->add('update-users-email-lowercase', 'UPDATE users SET email = LOWER(email)', transaction: false)
```
You can add to an existing date at any time. The next run executes only the new keys, as a new batch.

## Examples
Each operation can be written as raw SQL or as a function. Each block below continues from `Alter::date('2026-12-09')` and assumes `DB`, `Schema` and `Alter` are imported. Raw SQL is in MySQL syntax. Pick one way per change.

### Create table
```php
// Schema builder
->add('create-table-tags', fn () => Schema::create('tags', function ($t) {
    $t->id();
    $t->string('name')->unique();
    $t->timestamps();
}))
// Raw SQL
->add('create-table-labels', 'CREATE TABLE labels (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL)')
// Only if it does not exist
->add('create-table-notes', function () {
    if (! Schema::hasTable('notes')) {
        Schema::create('notes', fn ($t) => $t->id());
    }
});
```

### Columns and indexes
```php
->add('create-column-users-phone', fn () => Schema::table('users', fn ($t) => $t->string('phone', 20)->nullable()))
->add('create-column-users-city', 'ALTER TABLE users ADD city VARCHAR(50) NULL')
->add('change-column-users-phone', fn () => Schema::table('users', fn ($t) => $t->string('phone', 30)->nullable()->change()))
->add('rename-column-users-city', fn () => Schema::table('users', fn ($t) => $t->renameColumn('city', 'town')))
->add('create-index-users-phone', fn () => Schema::table('users', fn ($t) => $t->index('phone')))
->add('drop-index-users-phone', 'ALTER TABLE users DROP INDEX users_phone_index')
->add('drop-column-users-town', fn () => Schema::table('users', fn ($t) => $t->dropColumn('town')))
->add('drop-table-labels', fn () => Schema::dropIfExists('labels'));
```

### Insert
```php
// Raw SQL
->add('insert-tag-news', "INSERT INTO tags (name) VALUES ('news')")
// Parameter binding
->add('insert-tag-sale', fn () => DB::insert('INSERT INTO tags (name) VALUES (?)', ['sale']))
// Query builder, many rows
->add('insert-tags-basic', fn () => DB::table('tags')->insert([
    ['name' => 'new'],
    ['name' => 'popular'],
]))
// Insert or update
->add('upsert-tag-featured', fn () => DB::table('tags')->upsert(
    [['name' => 'featured']], ['name'], ['name']
));
```

### Select
A select on its own shows no result, so use it inside a function to drive another change.
```php
->add('copy-user-names-to-tags', function () {
    $names = DB::table('users')->where('status', 'active')->pluck('name')->unique();
    foreach ($names as $name) {
        DB::table('tags')->updateOrInsert(['name' => $name]);
    }
})
// Raw insert from select
->add('copy-tags-to-labels', 'INSERT INTO labels (name) SELECT name FROM tags');
```
The second example needs the `labels` table, so run it before any statement that drops it.

### Update
```php
// Raw SQL
->add('update-users-status', "UPDATE users SET status = 'active' WHERE status IS NULL")
// Query builder
->add('update-users-phone', fn () => DB::table('users')->where('phone', '')->update(['phone' => null]))
// Large tables, in chunks
->add('update-users-email-lowercase', fn () => DB::table('users')->chunkById(500, function ($users) {
    foreach ($users as $user) {
        DB::table('users')->where('id', $user->id)->update(['email' => strtolower($user->email)]);
    }
}));
```

### Delete
```php
// Raw SQL
->add('delete-tag-news', "DELETE FROM tags WHERE name = 'news'")
// Query builder
->add('delete-tag-sale', fn () => DB::table('tags')->where('name', 'sale')->delete())
// Empty a table
->add('truncate-table-notes', fn () => DB::table('notes')->truncate());
```
Eloquent models also work inside a function. Prefer `DB`, because a model may change or be removed after the statement is written.

## Commands and tracking
| Command | What it does |
| --- | --- |
| `alter:install` | Installs the `alters` tracking table and creates the `database/alters` directory |
| `alter` | Runs pending statements as one batch, creating the tracking table if needed |
| `alter:make name` | Creates a timestamped file |
| `alter:status` | Shows pending and completed statements |
| `alter:skip file key` | Marks one statement as done without running it |
| `alter:skip file "*"` | Marks every pending statement in the file as done |
| `alter:help` | Lists all commands, arguments and options with examples |
Keep the quotes around `*`, or the terminal may replace it with file names. Skipping a whole file covers only the statements in it now; ones added later still run.
`alter` accepts `--pretend` and `--force`. There is no rollback: to undo a change, add a new statement.

### Installation: `alter:install`
Before running alters for the first time, install the tracking table and the alters directory:
```bash
php artisan alter:install
```
This command:
1. Creates the `alters` table (if it does not already exist) with columns `id`, `file`, `key`, `type`, and `batch`.
2. Creates the `database/alters` directory where your alter files live.
After installation, create your first alter file:
```bash
php artisan alter:make user_changes
```
Then run pending alters:
```bash
php artisan alter
```
The `alters` table is also created automatically when you run `php artisan alter`, but `alter:install` lets you set it up explicitly before writing any alter files.

### Configuration
Publish the config file to customise table name, directory, lock settings, and more:
```bash
php artisan vendor:publish --tag="alter-config"
```
The config file lives at `src/config/alter.php` and is publishable to your app's `config/alter.php`.
| Option | Description | Default |
|--------|-------------|---------|
| `table` | Name of the alters tracking table | `alters` |
| `directory` | Folder for alter files (under `database/`) | `alters` |
| `lock.key` | Cache lock key to prevent concurrent runs | `laravel-alter` |
| `lock.ttl` | Lock TTL in seconds | `3600` |
| `detect_types` | Auto-detect and store SQL query type | `true` |
| `default_transaction` | Default transaction mode (`null`/`true`/`false`) | `null` |
The `alters` table is created automatically.
| Column | Meaning | Example | Indexed |
|--------|---------|---------|---------|
| `id` | Auto-increment ID | 1 | Yes (primary) |
| `file` | Alter file name (without `.php`) | `2026_12_08_233800_user_changes` | Yes |
| `key` | Statement key | `add-phone` | Yes |
| `batch` | Run group | 1 | Yes |
| `type` | Type of executed query | `INSERT`, `CREATE`, `ALTER`, `UPDATE`, `DELETE`, `DROP`, `TRUNCATE`, `RENAME`, `MIX`, or `null` (skipped) | No |
A unique constraint on `(file, key)` prevents the same statement from being recorded twice. Separate indexes on `file`, `key`, and `batch` keep lookups fast as the table grows.
### Query type detection
The `type` column is filled automatically — you do not set it in your alter files. The package detects it from the first word of each SQL statement:
| Detected verb | Stored type |
|---------------|-------------|
| `INSERT`, `REPLACE` | `INSERT` |
| `UPDATE` | `UPDATE` |
| `DELETE` | `DELETE` |
| `CREATE` | `CREATE` |
| `ALTER` | `ALTER` |
| `DROP` | `DROP` |
| `TRUNCATE` | `TRUNCATE` |
| `RENAME` | `RENAME` |
| Anything else / unrecognised | `MIX` |
| Closure with no detectable query | `MIX` |
| Skipped statement (`alter:skip`) | `null` |
For raw SQL strings, the type is parsed before execution. For closures, the type is captured from the first query executed via Laravel's `beforeExecuting` hook. If a closure runs multiple different query types, the first one wins.
Only completed statements get a row. A failed statement is not recorded, so the next run retries it. `alter:skip` adds a row without running the statement. Errors appear in the console, and edits to completed statements are not detected.

## Package source
All source code lives under `src/`:
```text
laravel-alter/
├── composer.json
├── README.md
└── src/
    ├── AlterManager.php          (loads alter files, collects statements)
    ├── AlterRepository.php       (alters table CRUD)
    ├── AlterRunner.php           (runs statements + tracking)
    ├── AlterServiceProvider.php  (registers config, services, commands)
    ├── config/
    │   └── alter.php             (publishable configuration)
    ├── Facades/Alter.php
    ├── Services/
    │   ├── AlterStatementService.php (business logic: pending, status, skip)
    │   └── AlterTypeDetector.php     (SQL query type detection)
    └── Commands/
        ├── InstallCommand.php    (alter:install)
        ├── HelpCommand.php       (alter:help)
        ├── MakeCommand.php       (alter:make)
        ├── RunCommand.php        (alter)
        ├── SkipCommand.php       (alter:skip)
        └── StatusCommand.php     (alter:status)
```

### composer.json

```json
{
  "name": "souravmsh/laravel-alter",
  "description": "Run one-off database changes once each, tracked per statement.",
  "type": "library",
  "license": "MIT",
  "require": {
    "php": "^8.2",
    "illuminate/console": "^11.0|^12.0|^13.0",
    "illuminate/database": "^11.0|^12.0|^13.0",
    "illuminate/support": "^11.0|^12.0|^13.0"
  },
  "autoload": { "psr-4": { "Souravmsh\\\\LaravelAlter\\\\": "src/" } },
  "extra": { "laravel": { "providers": ["Souravmsh\\\\LaravelAlter\\\\AlterServiceProvider"] } }
}
```

### src/Facades/Alter.php

```php
<?php

namespace Souravmsh\LaravelAlter\Facades;

use Illuminate\Support\Facades\Facade;
use Souravmsh\LaravelAlter\Services\AlterManager;

class Alter extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return AlterManager::class;
    }
}
```
- Back up the database before running destructive statements.
- MySQL and MariaDB commit schema changes immediately. If a function runs several schema changes and one fails, the earlier ones stay, so keep one schema change per statement.
- Automatic transactions cover only inserts, updates and deletes. A schema change or `TRUNCATE` after a data change commits that data first.
- `--pretend` shows queries only. A function still runs its PHP, so API calls and file writes happen, and its reads return no rows.
- The run lock uses the default cache store. In production use a shared store such as the database or Redis, because the `array` store only locks inside one process.
- Statements run on the default database connection.
- An edit to a statement after it has run is not detected, and it does not run again.
- File name plus key can be at most 255 characters, and `*` cannot be a key.
- Never put user input into an alter. Write the files in development and commit them to Git.

## Tested
The package was run on Laravel 12 with SQLite and MariaDB 10.11. Every case below passed on both.
| Case | Checked |
| --- | --- |
| `alter`, `--pretend`, `alter:status`, `alter:make`, `alter:install`, `alter:help` | Output and exit codes |
| Failure | The run stops, the failed statement is not recorded, and it runs again after the next attempt |
| `alter:skip` with a key and with `"*"` | Statements are recorded as done and the run continues |
| Duplicate key | Rejected with a clear error |
| Production without `--force` | Asks first, and `-n` cancels |
| Automatic transaction | Two inserts in a function, the second fails, the first is rolled back |
| `transaction: false` | An insert before a failure is kept |
| `transaction: true` | A function's insert is rolled back on failure |
| Schema change between two data changes | Both data changes are kept |
| Query type detection | `type` column populated correctly per statement |
Not tested: Laravel 11 and 13, PostgreSQL, SQL Server, a shared cache lock, and installing through Composer. Packagist could not be reached from the test environment, so Laravel 12's source was loaded directly. In the Examples section only create table, add column by SQL, insert and update were run.

## Before release
- [ ] Install it in a real Laravel app through a Composer path repository
- [ ] Add PHPUnit tests with Orchestra Testbench on SQLite, MySQL and PostgreSQL
- [ ] Test on Laravel 11 and 13
- [ ] Add a README and a LICENSE file
- [ ] Push to GitHub and publish `souravmsh/laravel-alter` on Packagist
