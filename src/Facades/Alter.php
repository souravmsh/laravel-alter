<?php

namespace Souravmsh\LaravelAlter\Facades;

use Illuminate\Support\Facades\Facade;
use Souravmsh\LaravelAlter\Services\AlterManager;

/**
 * @method static \Souravmsh\LaravelAlter\Services\AlterManager date(string $date)
 * @method static \Souravmsh\LaravelAlter\Services\AlterManager add(string $key, string|\Closure $action, string|\Closure|null $rollback = null, ?bool $transaction = null)
 * @method static string path()
 */
class Alter extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return AlterManager::class;
    }
}