<?php

namespace Souravmsh\LaravelAlter\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Souravmsh\LaravelAlter\Services\AlterManager;

class MakeCommand extends Command
{
    protected $signature = 'alter:make {name : For example user_changes}';

    protected $description = 'Create a new alter file';

    public function handle(AlterManager $manager): int
    {
        if (! is_dir($manager->path())) {
            @mkdir($manager->path(), 0755, true);
        }

        if (! is_dir($manager->path())) {
            $this->components->error('Could not create the alters directory.');

            return self::FAILURE;
        }

        $slug = Str::slug($this->argument('name'), '_');
        $file = date('Y_m_d_His').'_'.($slug !== '' ? $slug : 'alter').'.php';
        $path = $manager->path().'/'.$file;

        $handle = @fopen($path, 'x');

        if ($handle === false) {
            $this->components->error(file_exists($path)
                ? "Alter [{$file}] already exists."
                : "Could not create alter [{$file}].");

            return self::FAILURE;
        }

        $contents = <<<'PHP'
        <?php

        use Illuminate\Support\Facades\DB;
        use Illuminate\Support\Facades\Schema;
        use Souravmsh\LaravelAlter\Facades\Alter;

        // Alter::date('YYYY-MM-DD')
        //     ->add('unique-key', 'SQL statement', 'Rollback SQL');
        //     ->add('unique-key', 'SQL statement', 'Rollback SQL', transaction: false);

        PHP;

        $written = fwrite($handle, $contents);
        fclose($handle);

        if ($written === false) {
            @unlink($path);
            $this->components->error("Could not write alter [{$file}].");

            return self::FAILURE;
        }

        $directory = Config::get('alter.directory', 'alters');
        $this->components->info("Alter [database/{$directory}/$file] created successfully.");

        return self::SUCCESS;
    }
}