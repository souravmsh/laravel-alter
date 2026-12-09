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
            mkdir($manager->path(), 0755, true);
        }

        $file = date('Y_m_d_His').'_'.Str::slug($this->argument('name'), '_').'.php';
        $path = $manager->path().'/'.$file;

        if (file_exists($path)) {
            $this->components->error("Alter [$file] already exists.");

            return self::FAILURE;
        }

        file_put_contents($path, <<<'PHP'
        <?php

        use Illuminate\Support\Facades\DB;
        use Illuminate\Support\Facades\Schema;
        use Souravmsh\LaravelAlter\Facades\Alter;

        // Alter::date('YYYY-MM-DD')
        //     ->add('unique-key', 'SQL statement');

        PHP);

        $directory = Config::get('alter.directory', 'alters');
        $this->components->info("Alter [database/{$directory}/$file] created successfully.");

        return self::SUCCESS;
    }
}