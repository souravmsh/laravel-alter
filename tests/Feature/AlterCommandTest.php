<?php

namespace Souravmsh\LaravelAlter\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Souravmsh\LaravelAlter\Tests\TestCase;

class AlterCommandTest extends TestCase
{
    public function test_alter_creates_tracking_table_and_runs_each_statement_once(): void
    {
        DB::table('users')->insert(['name' => 'Ada', 'status' => null]);

        $this->writeAlter('tags', <<<'PHP'
    ->add('insert-tag', "INSERT INTO tags (name) VALUES ('news')", "DELETE FROM tags WHERE name = 'news'")
    ->add('update-users-status', "UPDATE users SET status = 'active' WHERE status IS NULL", "UPDATE users SET status = NULL WHERE status = 'active'");
PHP);

        $this->assertSame(0, Artisan::call('alter', ['--force' => true]), Artisan::output());

        $this->assertTrue(Schema::hasTable('alters'));
        $this->assertDatabaseHas('tags', ['name' => 'news']);
        $this->assertDatabaseHas('users', ['name' => 'Ada', 'status' => 'active']);
        $this->assertSame(2, DB::table('alters')->count());
        $this->assertSame([1, 1], DB::table('alters')->pluck('batch')->map(fn ($batch) => (int) $batch)->all());

        // Second run: nothing pending, nothing re-executes.
        $this->assertSame(0, Artisan::call('alter', ['--force' => true]));
        $this->assertSame(1, DB::table('tags')->count());
        $this->assertSame(2, DB::table('alters')->count());
    }

    public function test_targeted_alter_runs_only_matching_pending_statement(): void
    {
        $fileA = $this->writeAlter('a_tags', <<<'PHP'
    ->add('insert-a', "INSERT INTO tags (name) VALUES ('a-tag')", "DELETE FROM tags WHERE name = 'a-tag'");
PHP);
        $fileB = $this->writeAlter('b_tags', <<<'PHP'
    ->add('insert-b', "INSERT INTO tags (name) VALUES ('b-tag')", "DELETE FROM tags WHERE name = 'b-tag'");
PHP);

        $this->assertSame(0, Artisan::call('alter', ['--force' => true, '--file' => $fileA, '--key' => 'insert-a']));
        $this->assertDatabaseHas('tags', ['name' => 'a-tag']);
        $this->assertDatabaseMissing('tags', ['name' => 'b-tag']);

        // Targeting the same (already-run) statement again fails instead of re-running.
        $exit = Artisan::call('alter', ['--force' => true, '--file' => $fileA, '--key' => 'insert-a']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('No pending statement found', Artisan::output());

        $this->assertSame(0, Artisan::call('alter', ['--force' => true, '--file' => $fileB]));
        $this->assertDatabaseHas('tags', ['name' => 'b-tag']);
    }

    public function test_rollback_only_runs_defined_inverses_and_makes_statements_pending_again(): void
    {
        DB::table('users')->insert(['name' => 'Ada', 'status' => null]);

        $this->writeAlter('mixed', <<<'PHP'
    ->add('insert-tag', "INSERT INTO tags (name) VALUES ('news')", "DELETE FROM tags WHERE name = 'news'")
    ->add('update-users-status', "UPDATE users SET status = 'active' WHERE status IS NULL");
PHP);

        $this->assertSame(0, Artisan::call('alter', ['--force' => true]));

        $this->useLocalEnvironment();
        $exit = Artisan::call('alter:rollback');
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Skipped 1 statement(s)', $output);

        $this->assertDatabaseMissing('tags', ['name' => 'news']);
        $this->assertDatabaseHas('users', ['name' => 'Ada', 'status' => 'active']);
        $this->assertSame(1, DB::table('alters')->count());

        // Rolled-back statement is pending again; the irreversible one is not re-run.
        $this->assertSame(0, Artisan::call('alter', ['--force' => true]));
        $this->assertDatabaseHas('tags', ['name' => 'news']);
        $this->assertSame(2, DB::table('alters')->count());
    }

    public function test_rollback_targeted_statement_without_rollback_fails(): void
    {
        DB::table('users')->insert(['name' => 'Ada', 'status' => null]);

        $file = $this->writeAlter('users', <<<'PHP'
    ->add('update-users-status', "UPDATE users SET status = 'active' WHERE status IS NULL");
PHP);

        $this->assertSame(0, Artisan::call('alter', ['--force' => true]));

        $this->useLocalEnvironment();
        $exit = Artisan::call('alter:rollback', ['--file' => $file, '--key' => 'update-users-status']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('No rollback defined', Artisan::output());
        $this->assertDatabaseHas('users', ['name' => 'Ada', 'status' => 'active']);
        $this->assertSame(1, DB::table('alters')->count());
    }

    public function test_rollback_in_production_requires_confirmation(): void
    {
        $this->writeAlter('tags', <<<'PHP'
    ->add('insert-tag', "INSERT INTO tags (name) VALUES ('news')", "DELETE FROM tags WHERE name = 'news'");
PHP);

        $this->assertSame(0, Artisan::call('alter', ['--force' => true]));

        // Testing environment is not "local", so rollback must ask (no --force bypass exists).
        $this->artisan('alter:rollback')
            ->expectsConfirmation('Application In Production! Are you sure you want to roll back alters?', 'no')
            ->assertExitCode(1);

        $this->assertDatabaseHas('tags', ['name' => 'news']);
    }

    public function test_skip_marks_skipped_without_running(): void
    {
        $file = $this->writeAlter('tags', <<<'PHP'
    ->add('insert-tag', "INSERT INTO tags (name) VALUES ('news')", "DELETE FROM tags WHERE name = 'news'");
PHP);

        $this->assertSame(0, Artisan::call('alter:skip', ['--force' => true, '--file' => $file, '--key' => 'insert-tag']));
        $this->assertDatabaseMissing('tags', ['name' => 'news']);
        $this->assertDatabaseHas('alters', ['file' => $file, 'key' => 'insert-tag', 'type' => 'SKIPPED']);

        $this->assertSame(0, Artisan::call('alter', ['--force' => true]));
        $this->assertDatabaseMissing('tags', ['name' => 'news']);
    }

    public function test_skip_requires_file_option_and_supports_whole_file(): void
    {
        $exit = Artisan::call('alter:skip', ['--force' => true]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--file option is required', Artisan::output());

        $file = $this->writeAlter('tags', <<<'PHP'
    ->add('insert-tag', "INSERT INTO tags (name) VALUES ('news')")
    ->add('insert-other', "INSERT INTO tags (name) VALUES ('other')");
PHP);

        $this->assertSame(0, Artisan::call('alter:skip', ['--force' => true, '--file' => $file]));
        $this->assertSame(2, DB::table('alters')->count());
        $this->assertSame(0, DB::table('tags')->count());
    }

    public function test_global_transaction_false_vetoes_explicit_true(): void
    {
        config(['alter.default_transaction' => false]);

        $this->writeAlter('tags', <<<'PHP'
    ->add('insert-then-fail', function () {
        DB::table('tags')->insert(['name' => 'first-tag']);
        throw new RuntimeException('boom');
    }, null, true);
PHP);

        $exit = Artisan::call('alter', ['--force' => true]);
        $this->assertSame(1, $exit);

        // No transaction: the first insert stays, and nothing is recorded.
        $this->assertDatabaseHas('tags', ['name' => 'first-tag']);
        $this->assertSame(0, DB::table('alters')->count());
    }

    public function test_explicit_transaction_true_rolls_back_closure_on_failure(): void
    {
        $this->writeAlter('tags', <<<'PHP'
    ->add('insert-then-fail', function () {
        DB::table('tags')->insert(['name' => 'first-tag']);
        throw new RuntimeException('boom');
    }, null, true);
PHP);

        $exit = Artisan::call('alter', ['--force' => true]);
        $this->assertSame(1, $exit);

        $this->assertDatabaseMissing('tags', ['name' => 'first-tag']);
        $this->assertSame(0, DB::table('alters')->count());
    }

    public function test_fk_blocked_rollback_keeps_row_and_shows_hint(): void
    {
        Schema::create('parents', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('children', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->constrained('parents');
        });
        DB::statement('PRAGMA foreign_keys = ON');

        $this->writeAlter('parents', <<<'PHP'
    ->add('insert-parent', "INSERT INTO parents (name) VALUES ('parent-one')", "DELETE FROM parents WHERE name = 'parent-one'");
PHP);

        $this->assertSame(0, Artisan::call('alter', ['--force' => true]));

        DB::table('children')->insert(['parent_id' => DB::table('parents')->value('id')]);

        $this->useLocalEnvironment();
        $exit = Artisan::call('alter:rollback');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Foreign-key checks are never disabled automatically', Artisan::output());
        $this->assertDatabaseHas('parents', ['name' => 'parent-one']);
        $this->assertSame(1, DB::table('alters')->count());
    }

    public function test_wrong_shape_alters_table_fails_with_clear_message(): void
    {
        Schema::create('alters', function (Blueprint $table) {
            $table->increments('id');
            $table->string('alteration');
        });

        $this->writeAlter('tags', <<<'PHP'
    ->add('insert-tag', "INSERT INTO tags (name) VALUES ('news')");
PHP);

        $exit = Artisan::call('alter', ['--force' => true]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('expected shape', Artisan::output());
    }

    public function test_status_without_table_shows_pending_and_creates_nothing(): void
    {
        $this->writeAlter('tags', <<<'PHP'
    ->add('insert-tag', "INSERT INTO tags (name) VALUES ('news')", "DELETE FROM tags WHERE name = 'news'");
PHP);

        $exit = Artisan::call('alter:status');
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Pending', $output);
        $this->assertFalse(Schema::hasTable('alters'));
    }

    public function test_status_shows_skipped_and_orphaned_rows(): void
    {
        $doneFile = $this->writeAlter('done_tags', <<<'PHP'
    ->add('insert-tag', "INSERT INTO tags (name) VALUES ('news')", "DELETE FROM tags WHERE name = 'news'");
PHP);
        $this->assertSame(0, Artisan::call('alter', ['--force' => true]));

        $skippedFile = $this->writeAlter('skipped_tags', <<<'PHP'
    ->add('insert-other', "INSERT INTO tags (name) VALUES ('other')");
PHP);
        $this->assertSame(0, Artisan::call('alter:skip', ['--force' => true, '--file' => $skippedFile]));

        // Delete the skipped file: its row becomes an orphan in status output.
        unlink($this->altersPath().'/'.$skippedFile.'.php');

        $exit = Artisan::call('alter:status');
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString($doneFile, $output);
        $this->assertStringContainsString('Orphaned tracking rows', $output);
        $this->assertStringContainsString($skippedFile.'::insert-other', $output);
    }

    public function test_make_creates_timestamped_file_and_directory(): void
    {
        $this->cleanAltersDirectory();
        if (is_dir($this->altersPath())) {
            rmdir($this->altersPath());
        }

        $exit = Artisan::call('alter:make', ['name' => 'user_changes']);
        $this->assertSame(0, $exit, Artisan::output());
        $this->assertCount(1, glob($this->altersPath().'/*_user_changes.php') ?: []);
    }

    public function test_rollback_step_and_file_scopes(): void
    {
        $fileA = $this->writeAlter('a_tags', <<<'PHP'
    ->add('insert-a', "INSERT INTO tags (name) VALUES ('a-tag')", "DELETE FROM tags WHERE name = 'a-tag'");
PHP);
        $this->assertSame(0, Artisan::call('alter', ['--force' => true]));

        $fileB = $this->writeAlter('b_tags', <<<'PHP'
    ->add('insert-b', "INSERT INTO tags (name) VALUES ('b-tag')", "DELETE FROM tags WHERE name = 'b-tag'");
PHP);
        $this->assertSame(0, Artisan::call('alter', ['--force' => true]));

        $this->useLocalEnvironment();

        // File scope rolls back only that file's statement.
        $this->assertSame(0, Artisan::call('alter:rollback', ['--file' => $fileB]));
        $this->assertDatabaseMissing('tags', ['name' => 'b-tag']);
        $this->assertDatabaseHas('tags', ['name' => 'a-tag']);

        // Step scope rolls back the last 2 executed batches (batch 2 is now
        // empty after the file rollback, so this covers the remaining one).
        $exit = Artisan::call('alter:rollback', ['--step' => 2]);
        $this->assertSame(0, $exit, Artisan::output());
        $this->assertDatabaseMissing('tags', ['name' => 'a-tag']);
        $this->assertSame(0, DB::table('alters')->count());
    }

    public function test_local_transaction_false_keeps_partial_closure(): void
    {
        $this->writeAlter('tags', <<<'PHP'
    ->add('insert-then-fail', function () {
        DB::table('tags')->insert(['name' => 'first-tag']);
        throw new RuntimeException('boom');
    }, null, false);
PHP);

        $exit = Artisan::call('alter', ['--force' => true]);
        $this->assertSame(1, $exit);
        $this->assertDatabaseHas('tags', ['name' => 'first-tag']);
        $this->assertSame(0, DB::table('alters')->count());
    }

    public function test_lock_conflict_blocks_alter(): void
    {
        $this->writeAlter('tags', <<<'PHP'
    ->add('insert-tag', "INSERT INTO tags (name) VALUES ('news')");
PHP);

        $lock = \Illuminate\Support\Facades\Cache::lock('laravel-alter', 3600);
        $this->assertTrue($lock->get());

        try {
            $exit = Artisan::call('alter', ['--force' => true]);
            $output = Artisan::output();
            $this->assertSame(1, $exit);
            $this->assertStringContainsString('Another alter run is in progress', $output);
        } finally {
            $lock->release();
        }

        $this->assertDatabaseMissing('tags', ['name' => 'news']);
    }

    public function test_duplicate_key_in_file_fails_with_file_context(): void
    {
        $this->writeAlter('dup', <<<'PHP'
    ->add('same-key', "INSERT INTO tags (name) VALUES ('one')")
    ->add('same-key', "INSERT INTO tags (name) VALUES ('two')");
PHP);

        $exit = Artisan::call('alter', ['--force' => true]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Failed to load alter file', Artisan::output());
    }
}
