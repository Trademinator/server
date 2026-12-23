<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Tests\Support\TestEnvironment;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        TestEnvironment::prepare();
        $app = require dirname(__DIR__).'/bootstrap/app.php';
        if (getenv('F5_ROOT') && getenv('F5_ROOT') === sys_get_temp_dir() && preg_match('/^tm-f5-[0-9a-f]{24}$/D', basename(sys_get_temp_dir()))) {
            $app->useEnvironmentPath(getenv('F5_ROOT'));
            $app->useStoragePath(getenv('F5_ROOT').'/storage');
        }
        $this->traitsUsedByTest = class_uses_recursive(static::class);
        $app->afterBootstrapping(LoadConfiguration::class, function ($app): void {
            TestEnvironment::guard($app['config']);
        });
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        // Keep test credentials local and require explicit fixtures for external APIs.
        Http::preventStrayRequests();
        Http::fake(['api.pwnedpasswords.com/*' => Http::response('', 200)]);
    }
}
