<?php

namespace Souravmsh\LaravelAlter\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as OrchestraTestCase;
use Souravmsh\LaravelAlter\AlterServiceProvider;

abstract class TestCase extends OrchestraTestCase
{
    private int $fileCounter = 0;

    protected function getPackageProviders($app): array
    {
        return [AlterServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('alter.table', 'alters');
        $app['config']->set('alter.directory', 'alters-tests');
        $app['config']->set('alter.default_transaction', true);
        $app['config']->set('alter.detect_types', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->cleanAltersDirectory();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('status')->nullable();
            $table->string('email')->nullable();
        });

        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
        });
    }

    protected function tearDown(): void
    {
        $this->cleanAltersDirectory();

        parent::tearDown();
    }

    protected function writeAlter(string $slug, string $statements): string
    {
        $name = sprintf('2026_01_01_%06d_%s', ++$this->fileCounter, $slug);

        $code = <<<'PHP'
<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Souravmsh\LaravelAlter\Facades\Alter;

Alter::date('2026-01-01')
PHP;

        $code .= "\n".$statements."\n";

        if (! is_dir($this->altersPath())) {
            mkdir($this->altersPath(), 0755, true);
        }

        file_put_contents($this->altersPath().'/'.$name.'.php', $code);

        return $name;
    }

    protected function altersPath(): string
    {
        return database_path('alters-tests');
    }

    protected function cleanAltersDirectory(): void
    {
        $path = database_path('alters-tests');

        if (is_dir($path)) {
            foreach (glob($path.'/*.php') ?: [] as $file) {
                unlink($file);
            }
        }
    }

    protected function useLocalEnvironment(): void
    {
        $this->app->instance('env', 'local');
    }
}
