<?php

declare(strict_types=1);

use App\Actions\Product\BulkAction;
use App\Actions\Product\CreateAction;
use App\Actions\Product\DeleteAction;
use App\Actions\Product\RestoreAction;
use App\Actions\Product\UpdateAction;
use App\Models\Product;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Sirius\LaravelBuilder\Commands\MakeCrudCommand;
use Symfony\Component\Console\Tester\CommandTester;

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

config([
    'app.key'                              => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
    'database.default'                     => 'sqlite',
    'database.connections.sqlite.database' => __DIR__ . '/database.sqlite',
    'session.driver'                       => 'array',
    'cache.default'                        => 'array',
    'livewire.component_layout'            => 'layout',
]);

if ($argv[1] === 'generate') {
    $app->instance('env', 'testing');
    Schema::create('products', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->text('description');
        $table->timestamps();
        $table->softDeletes();
    });

    $wizard = new CommandTester(app(Kernel::class)->all()['make:crud']);
    $wizard->setInputs(['CatalogItem', '', 'no', 'yes', '', 'text', '', '', '', 'no', 'no', 'no', 'no', 'pages', '', '', '', 'no', 'no', 'no', 'Generate']);
    if ($wizard->execute(['--model' => 'Product']) !== 0 || !is_file(__DIR__ . '/app/Traits/DisplaysFields.php')) {
        throw new RuntimeException($wizard->getDisplay());
    }

    $wizard = new CommandTester(app(Kernel::class)->all()['make:crud']);
    $wizard->setInputs(['Product', '', 'no', 'yes', '', 'text', '', '', '', 'yes', '', 'richtext', '', '', '', 'no', 'no', 'no', 'pages', '', '', '', 'no', 'no', 'no', 'Generate']);
    if ($wizard->execute(['--model' => 'Product']) !== 0 || !is_file(__DIR__ . '/app/Actions/Product/CreateAction.php')) {
        throw new RuntimeException($wizard->getDisplay());
    }

    echo "Development generation passed.\n";
    exit;
}

if (class_exists(MakeCrudCommand::class) || isset(app(Kernel::class)->all()['make:crud'])) {
    throw new RuntimeException('Builder is present in the production application.');
}

try {
    (new CreateAction)->handle([]);
    throw new RuntimeException('Expected invalid input to be rejected.');
} catch (ValidationException $error) {
    if (!isset($error->errors()['name'])) {
        throw $error;
    }
}

$product = (new CreateAction)->handle(['name' => 'Example product', 'description' => '<strong>Description</strong><script>bad()</script>']);
if (str_contains($product->description, '<script')) {
    throw new RuntimeException('Rich text was not sanitized.');
}
foreach (['products.index', 'products.show'] as $route) {
    $request = Request::create(route($route, $route === 'products.show' ? [$product] : []));
    $response = app(Illuminate\Contracts\Http\Kernel::class)->handle($request);
    if ($response->getStatusCode() !== 200 || !str_contains($response->getContent(), 'Example product')) {
        throw new RuntimeException($route . ' failed with status ' . $response->getStatusCode());
    }
}

if (__('sirius-crud.completed.delete', ['resource' => 'product']) !== 'Product deleted.') {
    throw new RuntimeException('Application translations did not load.');
}

$key = $product->getKey();

(new UpdateAction)->handle($key, ['name' => 'Updated', 'description' => 'Updated description']);
if ($product->fresh()->name !== 'Updated') {
    throw new RuntimeException('Update failed.');
}

(new DeleteAction)->handle($key);
if (!Product::onlyTrashed()->whereKey($key)->exists()) {
    throw new RuntimeException('Delete failed.');
}

(new RestoreAction)->handle($key);
if (!Product::query()->whereKey($key)->exists()) {
    throw new RuntimeException('Restore failed.');
}

(new DeleteAction)->handle($key);
(new BulkAction)->handle('forceDelete', [$key]);
if (Product::withTrashed()->whereKey($key)->exists()) {
    throw new RuntimeException('Permanent deletion failed.');
}

echo "Production CRUD passed.\n";
