<?php

declare(strict_types=1);

namespace Liberu\Foundation\Identity\Tests;

use Liberu\PackageTestbench\PackageTestCase;
use Liberu\PackageTestbench\TestUser;
use Liberu\PackageTestbench\UsesTestUser;

abstract class TestCase extends PackageTestCase
{
    use UsesTestUser;

    protected function packageRoot(): string
    {
        return dirname(__DIR__);
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('auth.providers.users.model', TestUser::class);
    }
}
