<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase;

require __DIR__ . '/application.php';

$loader = new ClassLoader;
$loader->addPsr4('App\\', __DIR__ . '/../app');
$loader->register(true);

abstract class GeneratedCrudTestCase extends TestCase
{
    public function createApplication(): Application
    {
        $this->traitsUsedByTest = class_uses_recursive(static::class);

        return bootCrudFixture(dirname(__DIR__));
    }
}

uses(GeneratedCrudTestCase::class)->in('Feature', 'Browser');
