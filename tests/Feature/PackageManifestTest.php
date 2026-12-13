<?php

namespace Souravmsh\LaravelAlter\Tests\Feature;

use Souravmsh\LaravelAlter\Tests\TestCase;

class PackageManifestTest extends TestCase
{
    public function test_composer_laravel_provider_is_a_real_class(): void
    {
        $manifest = json_decode((string) file_get_contents(__DIR__.'/../../composer.json'), true);

        $providers = $manifest['extra']['laravel']['providers'] ?? [];

        $this->assertNotEmpty($providers);

        foreach ($providers as $provider) {
            $this->assertTrue(
                class_exists($provider),
                "Laravel auto-discovery provider [{$provider}] does not exist."
            );
        }
    }
}
