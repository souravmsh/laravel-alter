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