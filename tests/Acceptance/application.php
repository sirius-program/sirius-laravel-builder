<?php

declare(strict_types=1);

use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Livewire\LivewireServiceProvider;
use Sirius\Ui\SiriusUiServiceProvider;

function bootCrudFixture(string $root): Application
{
    $app = Application::configure(basePath: $root)
        ->withRouting(web: $root . '/routes/web.php')
        ->withProviders([
            BladeIconsServiceProvider::class,
            BladeHeroiconsServiceProvider::class,
            LivewireServiceProvider::class,
            SiriusUiServiceProvider::class,
        ])
        ->withMiddleware()
        ->withExceptions()
        ->create();

    // This disposable application receives its complete test configuration below.
    $app->instance(LoadEnvironmentVariables::class, new class
    {
        public function bootstrap(Application $app): void
        {
            $app->detectEnvironment(static fn (): string => 'testing');
        }
    });

    $app->make(Kernel::class)->bootstrap();
    $app->instance('env', 'testing');

    config([
        'app.key'                   => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
        'database.default'          => 'sqlite',
        'database.connections'      => array_fill_keys(['sqlite', 'catalog'], ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']),
        'session.driver'            => 'array',
        'cache.default'             => 'array',
        'hashing.bcrypt.rounds'     => 4,
        'livewire.component_layout' => 'layout',
    ]);

    Http::preventStrayRequests();

    Schema::connection('catalog')->create('products', static function (Blueprint $table): void {
        $table->id('product_key');
        $table->string('title')->unique();
        $table->string('secret')->nullable();
        $table->integer('owner_id')->nullable();
        $table->softDeletes();
    });

    // SQLite preserves a quoted declared type. Exercise enum discovery without an external server.
    DB::statement(<<<'SQL'
        CREATE TABLE listings (id INTEGER PRIMARY KEY AUTOINCREMENT, name VARCHAR NOT NULL,
            availability "enum('online','offline')" NOT NULL CHECK (availability IN ('online','offline')))
        SQL);

    Route::get('/fixture-ui.js', static fn () => response()->file(base_path('fixture-ui.js'), ['Content-Type' => 'application/javascript']));
    Route::get('/owners', static fn (): array => [['value' => '1', 'label' => 'Example']]);

    return $app;
}
