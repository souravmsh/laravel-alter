<?php

namespace Souravmsh\LaravelAlter;

use Illuminate\Support\ServiceProvider;
use Souravmsh\LaravelAlter\Services\AlterManager;
use Souravmsh\LaravelAlter\Services\AlterRepository;
use Souravmsh\LaravelAlter\Services\AlterStatementService;
use Souravmsh\LaravelAlter\Services\AlterTypeDetector;

class AlterServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AlterManager::class);

        $this->app->singleton(AlterTypeDetector::class, function ($app) {
            return new AlterTypeDetector;
        });

        $this->app->singleton(AlterStatementService::class, function ($app) {
            return new AlterStatementService(
                $app->make(AlterManager::class),
                $app->make(AlterRepository::class),
            );
        });
    }

    public function boot(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/alter.php', 'alter');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/config/alter.php' => config_path('alter.php'),
            ], 'alter-config');

            $this->commands([
                Commands\\RunCommand::class,
                Commands\\MakeCommand::class,
                Commands\\StatusCommand::class,
                Commands\\SkipCommand::class,
                Commands\\InstallCommand::class,
                Commands\\HelpCommand::class,
            ]);
        }
    }
}