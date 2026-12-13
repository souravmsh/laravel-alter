# Laravel Alter Documentation

Laravel Alter (`souravmsh/laravel-alter`) runs small database changes once each, from timestamped files, and records them in an `alters` table shaped like Laravel's `migrations` table. It complements migrations and does not replace them: run `php artisan migrate` first, then `php artisan alter`.

## Requirements
- PHP 8.1 or newer
- Laravel 10.x, 11.x, 12.x, or 13.x

## How it works
- **Files:** `database/alters/<timestamp>_<name>.php`, created by `alter:make`.
- **Statements:** each file chains `Alter::date(...)->add(key, sql or function, rollback, transaction)`. The key is unique inside its file.
- **Identity:** file name + key. Never rename either after the statement has run.
- **Order:** files by name, then statements top to bottom.
- **Batches:** statements run together share one batch number.
- **Failure:** the run stops at the first error (exit failure, with a hint for recognised database errors such as foreign-key, deadlock/lock-timeout, and missing-table). The failed forward statement is not recorded, so the next run retries it unless you skip it; a failed rollback keeps its tracking row. Statements already completed in the batch stay completed.
- **Transactions:** controlled globally by `alter.default_transaction` (shipped as `true`) and per statement by the 4th `add()` parameter. In auto mode transactions are only started for data commands (`INSERT`, `REPLACE`, `UPDATE`, `DELETE`); schema changes and `SELECT`s are ignored. An explicit `transaction: true` wraps the whole statement (unless the global switch is `false`).
- **Rollback:** a statement can carry an optional inverse SQL string or function as its 3rd parameter. `alter:rollback` runs it and removes the statement's tracking row. Statements without a rollback are skipped (reported, tracking row kept). Statements with no inverse and no later corrective alter cannot be undone.
- **Date:** each statement's `Alter::date(...)` value is stored (normalized to `Y-m-d`) in the `date` column of its tracking row. `alter`, `alter:status`, `alter:skip`, and `alter:rollback` accept `--date=YYYY-MM-DD` to scope by that date. For statements that already ran, the stored date (date at execution) wins over the file's current date; legacy rows without a stored date are backfilled from their files on the next write run. Existing tracking tables gain the `date` column automatically on `alter`/`alter:skip` — read-only commands never add it.

### Multiple dates and keys in a single file
You can call `Alter::date(...)` multiple times in one alter file; each `->add()` uses the most recently set date. Statements run top-to-bottom, and files run in name order. Each statement is uniquely identified by **file name + key** — reusing a key in the same file throws a duplicate-key error, while the same key in different files is fine. Use `--date=YYYY-MM-DD` on `alter`, `alter:status`, `alter:skip`, or `alter:rollback` to scope an operation to one date; separators (`/`, `_`) and a time suffix are normalized to the calendar day.

### `add()` parameters

```php
Alter::date('2026-12-09')
    ->add('key', 'SQL')                                                                // 1 key, 2 SQL — the basic form
    ->add('key-with-rollback', 'SQL', 'Rollback SQL')                                  // + 3 rollback SQL
    ->add('key-force-tx', 'SQL', 'Rollback SQL', true)                                 // + 4 transaction: true (force)
    ->add('key-no-tx', 'SQL', 'Rollback SQL', false)                                   // + 4 transaction: false (off)
    ->add('key-named', 'SQL', rollback: 'Rollback SQL', transaction: false);           // named form
```

| # | Parameter | Type | Default | Meaning |
| --- | --- | --- | --- | --- |
| 1 | `key` | `string` (required) | — | Unique statement key inside the file |
| 2 | `action` | `string\|Closure` (required) | — | Forward SQL, or a function using `DB`/`Schema` |
| 3 | `rollback` | `string\|Closure\|null` | `null` | Optional inverse SQL/function used by `alter:rollback`; empty string is treated as none |
| 4 | `transaction` | `?bool` | `null` | `null` = follow global (auto by command), `true` = force-wrap whole statement, `false` = never wrap. Global `default_transaction: false` vetoes `true` |

The simple 2-parameter form `->add('key', 'SQL')` is all most statements need; add the 3rd/4th parameters only where rollback or transaction behaviour must differ.

## Installation and usage
The package name is `souravmsh/laravel-alter`, with the namespace `Souravmsh\LaravelAlter`. Until it is published, add it to your app as a Composer path repository.
```bash
composer config repositories.alter path ../laravel-alter
composer require souravmsh/laravel-alter:@dev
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
    }), fn () => Schema::table('users', function ($t) {
        $t->dropColumn('phone');
    }))
    ->add('drop-column-users-nickname', fn () => Schema::table('users', function ($t) {
        $t->dropColumn('nickname');
    }))
    ->add('update-users-status', "UPDATE users SET status = 'active' WHERE status IS NULL", "UPDATE users SET status = NULL WHERE status = 'active'");
```
Each `->add(...)` call is one statement, tracked separately by file + key.

### Transactions
A transaction saves a data change and its tracking row together, or neither. The 4th `add()` parameter controls it per statement, and the global `default_transaction` option in `config/alter.php` (shipped as `true`) controls it for the whole application.

**Command decides whether a transaction is needed.** Detection checks each query just before it runs, using Laravel's `beforeExecuting` hook:

| Command (first verb) | Transaction in auto mode |
| --- | --- |
| `INSERT`, `REPLACE`, `UPDATE`, `DELETE` (including `WITH … INSERT/UPDATE/DELETE`) | Started at the first such query, when enabled (below) |
| `CREATE`, `ALTER`, `DROP`, `TRUNCATE`, `RENAME`, `SELECT`, anything else | **Ignored** — runs directly, no transaction |

**Global and per-statement settings combine as follows** (`add(key, action, rollback = null, ?bool $transaction = null)`):

| Global `alter.default_transaction` | 4th `add()` param | Data commands (`INSERT`/`UPDATE`/`DELETE`) |
| --- | --- | --- |
| `true` (shipped default) | omitted | Auto (above): data commands transactional, others ignored |
| `true` | `true` | Whole statement wrapped in a transaction from the start |
| `true` | `false` | No transaction (per-statement opt-out) |
| `false` | `true` | **No transaction** — the global switch vetoes the per-statement `true` |
| `false` | `false` or omitted | No transaction |
| `null` | omitted | Auto (above); explicit `true` still forces, `false` still opts out |

In auto mode, if a schema change follows a data change inside one function, the package commits the data change first, so the two are not saved as one unit. Set `transaction: false` for large chunked updates, to avoid holding locks for a long time; make those safe to repeat.
```php
->add('update-users-email-lowercase', 'UPDATE users SET email = LOWER(email)', transaction: false)
// Positional form (rollback 3rd, transaction 4th):
->add('update-users-status', "UPDATE users SET status = 'active'", "UPDATE users SET status = NULL", true)
->add('update-users-status', "UPDATE users SET status = 'active'", "UPDATE users SET status = NULL", false)
```
The same global/per-statement rules apply to rollback execution: the rollback SQL is judged by its own verb, and deleting the statement's tracking row happens in the same transaction where one is used.
You can add to an existing date at any time. The next run executes only the new keys, as a new batch.

### Rollback
Only statements **with** a rollback parameter (3rd `add()` argument — raw SQL or a function, see `add()` parameters above) can be rolled back. Run inverses with `php artisan alter:rollback`, optionally scoped by `--step=N` (last N executed batches, default 1), `--date=YYYY-MM-DD` (all executed statements of that date, any batch), or `--file=x` / `--file=x --key=y` — `--date` may be combined with `--file`/`--key` as an intersection, `--step` cannot be combined with `--date`/`--file`/`--key`, and `--key` requires `--file`. See the Commands table below.

Rollback semantics:

- Each rollback runs its inverse SQL (or function), then deletes that statement's row from the `alters` table — inside the same transaction where one applies. Unlike `alter`, `alter:rollback` has **no `--force` bypass**: in production it always asks for confirmation (local environments proceed without prompting; non-interactive runs default to No and cancel). A deleted row means the statement is **pending again**: the next `php artisan alter` will run it forward once more. To undo permanently, skip it afterwards with `alter:skip`, or remove the statement from its file.
- Statements run newest-first (reverse execution order), and the run stops at the first error. Statements already rolled back stay rolled back; the failed statement keeps its tracking row, so re-running `alter:rollback` resumes there.
- Statements **without** a rollback parameter are skipped in batch/step mode: nothing runs for them, their tracking row is kept (still `Done`), and they are listed in the command output. In targeted `--key` mode, asking for a statement without a rollback is an error.
- Statements marked done with `alter:skip` never ran, so they are not rollback targets.
- The alter file must still exist — rollback SQL lives only in the file, never in the database. A row whose file was deleted is reported as orphaned and cannot be rolled back. With `--date`, orphans are matched by their stored `date` column, so an orphan from another date does not block the rollback; legacy orphans without a stored date are excluded in date-only scope (and block conservatively in `--file` + `--date` scope).
- If the `alters` table does not exist, rollback finds nothing done and reports "Nothing to roll back" without creating the table — the table is only (re)created by the write paths `alter` and `alter:skip`, never by read paths (`alter:status` or a no-op rollback).
- Database errors stop the run at the failed statement and are reported with a hint where the package can recognise one (foreign-key/integrity `23000`, deadlock/lock timeout, missing table). Foreign-key checks are never disabled automatically: if the inverse deletes a parent row that child tables still reference, fix the inverse to delete child rows first (or add `ON DELETE CASCADE` to your own constraint) and re-run — the tracking row is kept until the inverse succeeds.
- If the inverse itself succeeded but removing the tracking row failed, the error says so explicitly: the inverse may already be applied while the statement is still marked `Done`. Fix the cause, confirm the inverse is applied, remove that `alters` row manually, and only then retry — otherwise the inverse will run again. (In transactional mode the inverse is rolled back together with the failed delete, so a plain retry is safe.)
- Adding a `rollback:` parameter to an already-run statement works: the forward action is not re-detected (already `Done`), but the rollback is read from the file at rollback time. Keep alter files in Git.

```php
Alter::date('2026-12-09')
    ->add('insert-tag', "INSERT INTO tags (name) VALUES ('news')",
        rollback: "DELETE FROM tags WHERE name = 'news'")                                  // ✅ rollbackable
    ->add('update-users-status', "UPDATE users SET status = 'active'")                     // ❌ no rollback — skipped, stays Done
    ->add('add-phone-column', fn () => Schema::table('users', fn ($t) => $t->string('phone')),
        rollback: fn () => Schema::table('users', fn ($t) => $t->dropColumn('phone')));    // ✅ rollbackable
```

An inverse can only undo what it can reconstruct: `TRUNCATE`, `DROP`, or an `UPDATE`/`DELETE` that overwrote rows without capturing the old values cannot be restored by a hand-written inverse alone. For those, write a new corrective alter statement instead — or capture the data in the rollback itself (for example, re-inserting known rows).

## Examples
Each operation can be written as raw SQL or as a function. Each block below continues from `Alter::date('2026-12-09')` and assumes `DB`, `Schema` and `Alter` are imported. Raw SQL is in MySQL syntax. Pick one way per change. Examples show the forward action only — any of them can additionally take a rollback as the 3rd parameter and a transaction flag as the 4th, as shown in the Rollback and Transactions sections above.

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
// Large tables, in chunks (transaction: false — do not hold locks for the whole chunk loop)
->add('update-users-email-lowercase', fn () => DB::table('users')->chunkById(500, function ($users) {
    foreach ($users as $user) {
        DB::table('users')->where('id', $user->id)->update(['email' => strtolower($user->email)]);
    }
}), transaction: false);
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
Run `php artisan <command> --help` for any command's exact options.

| Command | What it does |
| --- | --- |
| `alter` | Runs all pending statements as one batch, creating the tracking table if needed |
| `alter --file=x` | Runs only the pending statements in one file, as one batch |
| `alter --file=x --key=y` | Runs only that one pending statement (already-run statements are never re-run) |
| `alter --date=YYYY-MM-DD` | Runs only the pending statements with that date (combinable with `--file`/`--key`) |
| `alter:make name` | Creates a timestamped file |
| `alter:status` | Shows pending, completed, and skipped statements (with rollback availability), plus orphaned tracking rows whose file was deleted |
| `alter:status --date=YYYY-MM-DD` | Shows only statements of that date (read-only; orphans matched by stored date) |
| `alter:skip --file=x --key=y` | Marks one statement as done without running it |
| `alter:skip --file=x` | Marks every pending statement in the file as done (`--key="*"` also works) |
| `alter:skip --date=YYYY-MM-DD` | Marks every pending statement of that date as done, across files (combinable with `--file`/`--key`) |
| `alter:rollback` | Rolls back the last batch — only statements with a rollback parameter run their inverse; others are skipped and reported |
| `alter:rollback --step=2` | Rolls back the last 2 batches, newest first |
| `alter:rollback --date=YYYY-MM-DD` | Rolls back that date's executed statements, newest first (cannot combine with `--step`) |
| `alter:rollback --file=x --key=y` | Rolls back one statement (or a whole file with `--file=x`) |
`alter:skip` requires `--file` or `--date` (at least one); omitting `--key` skips the whole scope — the file, the date, or their intersection (keep the quotes around `"*"` if you pass it explicitly, or the terminal may replace it with file names). Skipping a whole file or date covers only the statements matching now; ones added later still run.
`alter` and `alter:skip` accept `--force` (run in production without asking); `alter:rollback` deliberately has no `--force` bypass. Targeted runs only ever execute statements that have not run yet — if the requested file/key has nothing pending (for example it already ran), the command fails with a "no pending statement" error instead of silently doing nothing. To undo a completed change, give the statement a rollback parameter (3rd `add()` argument) and run `alter:rollback`; statements without one cannot be rolled back — add a new corrective statement instead.

### Installation
There is no install command and no migration to run for the `alters` tracking table — the package creates it automatically:

1. Create your first alter file (this also creates the `database/alters` directory if needed):
   ```bash
   php artisan alter:make user_changes
   ```
2. Run pending alters:
   ```bash
   php artisan alter
   ```

On the first write command (`alter`, or `alter:skip` when it records a skipped statement) the tracking table is created automatically if missing; read-only commands never create it. Publish `config/alter.php` first if you want to customise the table name, directory, lock, or transaction behaviour (see Configuration below).

### Configuration
Publish the config file to customise table name, directory, lock settings, and more:
```bash
php artisan vendor:publish --tag="alter-config"
```
The config file lives at `config/alter.php` in the package root and is publishable to your app's `config/alter.php`.
| Option | Description | Default |
|--------|-------------|---------|
| `table` | Name of the alters tracking table | `alters` |
| `directory` | Folder for alter files (under `database/`) | `alters` |
| `lock.key` | Cache lock key to prevent concurrent runs | `laravel-alter` |
| `lock.ttl` | Lock TTL in seconds | `3600` |
| `detect_types` | Auto-detect and store SQL query type | `true` |
| `default_transaction` | Global transaction switch (`true`/`false`/`null`) — see Transactions section for the full global × per-statement matrix | `true` |
The `alters` table is created automatically by `alter` and `alter:skip`, and its shape (`id`, `file`, `key`, `type`, `batch`, plus the unique `(file, key)` index) is validated whenever it exists. If a table with the configured name exists with a different core shape, commands fail with a clear message to back it up, drop it, and re-run `php artisan alter`. The one exception: a legacy table missing only the `date` column is upgraded in place (nullable column added, nothing dropped) by the next `alter`/`alter:skip` write, and its existing rows are backfilled with dates from their files where the file still exists. Table creation is race-safe if two processes try at once.
| Column | Meaning | Example | Indexed |
|--------|---------|---------|---------|
| `id` | Auto-increment ID | 1 | Yes (primary) |
| `file` | Alter file name (without `.php`) | `2026_12_08_233800_user_changes` | Yes |
| `key` | Statement key | `add-phone` | Yes |
| `batch` | Run group | 1 | Yes |
| `date` | Statement's `Alter::date(...)`, normalized to `Y-m-d` when parseable (raw label otherwise; `null` when unknown) | `2026-12-09` | Yes |
| `type` | Type of executed query | `INSERT`, `CREATE`, `ALTER`, `UPDATE`, `DELETE`, `DROP`, `TRUNCATE`, `RENAME`, `MIX`, `SKIPPED` (via `alter:skip`), or `null` (when `detect_types` is `false`, or a legacy pre-`SKIPPED` row) | No |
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
| Skipped statement (`alter:skip`) | `SKIPPED` (`null` on rows written before this marker existed; those legacy rows are treated as executed by rollback targeting) |
For raw SQL strings, the type is parsed before execution (the main verb is used for `WITH …` statements). For closures, the type is captured from the first query executed via Laravel's `beforeExecuting` hook. If a closure runs multiple different query types, the first one wins. Set `detect_types: false` to store `null` instead.
Completed statements get a row, and `alter:skip` adds a `SKIPPED` row without running the statement. A failed statement is not recorded, so the next run retries it. Errors appear in the console, and edits to a completed statement's forward action are not detected (a `rollback:` parameter edited later *is* read fresh at rollback time).

## Package source
Source code lives under `src/`; the publishable config lives in `config/` at the package root:
```text
laravel-alter/
├── composer.json
├── LICENSE
├── README.md
├── config/
│   └── alter.php                 (publishable configuration)
├── tests/
│   └── smoke.php                 (standalone logic checks: php tests/smoke.php)
└── src/
    ├── AlterServiceProvider.php  (registers config, services, commands)
    ├── Facades/
    │   └── Alter.php
    ├── Services/
    │   ├── AlterManager.php          (loads alter files, collects statements)
    │   ├── AlterRepository.php       (alters table CRUD + shape validation)
    │   ├── AlterRunner.php           (runs/rolls back statements + tracking)
    │   ├── AlterStatementService.php (business logic: pending, status, skip, rollback targets)
    │   └── AlterTypeDetector.php     (SQL verb/type detection)
    └── Commands/
        ├── Concerns/
        │   ├── FormatsDatabaseErrors.php (shared SQLSTATE error hints)
        │   └── ParsesDateOption.php      (shared --date validation/normalization)
        ├── MakeCommand.php       (alter:make)
        ├── RunCommand.php        (alter)
        ├── SkipCommand.php       (alter:skip)
        ├── RollbackCommand.php   (alter:rollback)
        └── StatusCommand.php     (alter:status)
```

## Notes

- Back up the database before running destructive statements.
- MySQL and MariaDB commit schema changes immediately. If a function runs several schema changes and one fails, the earlier ones stay, so keep one schema change per statement.
- If recording a statement fails after its SQL ran (tracking insert on `alter`, tracking-row delete on `alter:rollback`), the error names that stuck state instead of a raw database error: in transactional mode both are rolled back together and a retry is safe; without a transaction the SQL effect may already be applied while the tracking row disagrees — check `alter:status` and the database before re-running, and never blindly re-run a rollback whose inverse already applied.
- The run lock uses the default cache store and is shared by `alter`, `alter:rollback`, and `alter:skip`; where the cache store supports lock extension it is re-extended before each statement so long runs do not lose it at TTL expiry (a lost lock aborts the run; stores without extension support rely on `lock.ttl` exceeding the longest run). In production use a shared store such as the database or Redis, because the `array` store only locks inside one process.
- Statements run on the default database connection (transaction control and tracking use it; closures using other connections still have their first query type captured, but their writes are not wrapped by auto mode).
- File name plus key can be at most 255 characters, and `*` cannot be a key.
- Never put user input into an alter. Write the files in development and commit them to Git.

## Tested
Compatible with Laravel 10.x, 11.x, 12.x, and 13.x (PHP 8.1+). The integration suite passes on every major:

| Laravel | Testbench | PHPUnit | Result |
| --- | --- | --- | --- |
| 10.50 | 8.x | 10.5 | 26 tests / 160 assertions |
| 11.57 | 9.x | 11.5 | 26 tests / 160 assertions |
| 12.77 | 10.x | 11.5 | 26 tests / 160 assertions |
| 13.46 | 11.x | 12.5 | 26 tests / 160 assertions |

The package was also run on Laravel 12 with SQLite and MariaDB 10.11. Every case in the following table passed on both (that run predates rollback and the global transaction switch).
| Case | Checked |
| --- | --- |
| `alter`, `alter:status`, `alter:make` | Output and exit codes |
| Failure | The run stops, the failed statement is not recorded, and it runs again after the next attempt |
| `alter:skip --file=x --key=y` and `--file=x` (whole file) | Statements are recorded as skipped (`SKIPPED`) and the run continues |
| Duplicate key | Rejected with a clear error |
| Production without `--force` | Asks first, and `-n` cancels |
| Automatic transaction | Two inserts in a function, the second fails, the first is rolled back |
| `transaction: false` | An insert before a failure is kept |
| `transaction: true` | A function's insert is rolled back on failure |
| Schema change between two data changes | Both data changes are kept |
| Query type detection | `type` column populated correctly per statement |
Not tested: PostgreSQL, SQL Server, a shared cache lock, and installing through Composer. In the Examples section only create table, add column by SQL, insert and update were run.

Rollback / global-transaction / date behaviour verified against in-memory SQLite via Orchestra Testbench (PHP 8.5, Laravel 10–13 — PHPUnit: 26 tests / 160 assertions passing; `php tests/smoke.php`: 49 checks passing, covering detector/CTE verbs, `add()` parameter order, rollback targeting, pending filtering, date normalization/targeting/backfill, and the transaction-resolution matrix without a framework; a MariaDB/MySQL run is still pending):

- `alter --file=x` / `--file=x --key=y` run only matching *pending* statements (already-run statements never re-run; targeted miss fails), as one batch; plain `alter` still runs everything pending
- `alter:rollback` round-trips: raw `UPDATE` ↔ inverse `UPDATE`, `INSERT` ↔ `DELETE`, schema create ↔ drop (raw SQL and closures)
- Default last-batch scope, `--step=2`, `--file`/`--key` targeting, production confirmation, and run-lock conflict
- Statement without a rollback parameter: skipped and reported in batch mode, error in targeted mode; skipped (`alter:skip`) statements never rolled back
- Failed rollback: tracking row kept, re-run resumes; rollback transactions follow the same global/per-statement rules as forward runs
- Global `default_transaction` matrix: `false` vetoes `add(..., true)`; `true` + `add(..., false)` runs without a transaction; explicit `true` wraps the whole statement; schema changes and `SELECT`s never start one in auto mode; closure `type` still recorded under global `true`/`false`
- Missing `alters` table: `alter` and `alter:skip` create it; `alter:status` and `alter:rollback` with nothing done create nothing and succeed as no-ops; a wrong-shape table fails with a clear recreate message
- FK-blocked rollback (`SQLSTATE 23000`): row kept, child-first hint shown, foreign-key checks never disabled automatically; tracking insert/delete failures after the SQL ran report the stuck state instead of a raw database error
- `--date` on `alter`/`alter:status`/`alter:skip`/`alter:rollback`: date-scoped run/preview/skip/rollback with `--file`/`--key` intersections, `--step` conflict and invalid-date rejection; `date` stored on executed and skipped rows; legacy table without `date` works read-only, upgrades and backfills on first write; orphan rollbacks matched by stored date; editing `Alter::date()` after a run does not move the statement's stored date bucket
