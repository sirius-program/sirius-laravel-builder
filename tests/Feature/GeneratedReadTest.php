<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Sirius\LaravelBuilder\Definitions\FieldType;
use Sirius\LaravelBuilder\Definitions\Layout;
use Sirius\LaravelBuilder\Definitions\ModelDefinition;
use Sirius\LaravelBuilder\Definitions\OperationSelection;
use Sirius\LaravelBuilder\Definitions\ResourceDefinition;
use Sirius\LaravelBuilder\Generators\ArtifactWriter;
use Sirius\LaravelBuilder\Generators\ResourceArtifacts;
use Sirius\LaravelBuilder\Inference\FieldPlanner;
use Sirius\LaravelBuilder\Schema\SchemaInspector;
use Sirius\LaravelBuilder\Support\ResourceNamer;
use Tests\Fixtures\ListedEntry;

it('loads scoped index and detail without generating any mutations', function (Layout $layout): void {
    Schema::create('listed_entries', static function (Blueprint $table): void {
        $table->id();
        $table->string('slug');
        $table->string('title');
        $table->string('internal');
        $table->string('__row_number')->default('source number');
        $table->string('_actions')->default('source actions');
        $table->string('secret');
        $table->string('password');
        $table->decimal('price', 8, 2);
        $table->boolean('listed');
        $table->date('opened')->nullable();
        $table->boolean('enabled')->default(false);
        $table->time('opens_at')->nullable();
        $table->dateTime('published_at')->nullable();
        $table->integer('category_id')->nullable();
        $table->softDeletes();
    });

    $definition = new ModelDefinition(ListedEntry::class, 'ListedEntry', true);
    $identity = (new ResourceNamer)->identify($definition, 'listed_entries', $layout === Layout::Pages ? 'User' : 'Admin\ProductCategory');
    $schema = app(SchemaInspector::class)->inspect(new ListedEntry);

    $plans = [];
    foreach ($schema->columns as $column) {
        $type = match ($column->name) {
            'slug','title','internal','secret','__row_number','_actions' => FieldType::Text,
            'opened'                                                     => FieldType::Date,
            'opens_at'                                                   => FieldType::Time,
            'published_at'                                               => FieldType::Datetime,
            'category_id'                                                => FieldType::Select,
            'enabled'                                                    => FieldType::Boolean,
            'password'                                                   => FieldType::Password,
            'price'                                                      => FieldType::Number,
            default                                                      => null,
        };

        if ($type !== null) {
            $plans[] = (new FieldPlanner)->plan($schema, $column, $type, endpoint: $column->name === 'category_id' ? '/categories' : null);
        }
    }

    $resource = new ResourceDefinition($definition, $identity, new OperationSelection(true, []), $layout, fields: array_column($plans, 'field'), fieldPlans: $plans);
    $manifest = (new ResourceArtifacts)->plan($resource, 'slug', false, false);
    expect($manifest->files)->not->toHaveKey($identity->viewPath . '/row-number.blade.php')
        ->not->toHaveKey($identity->viewPath . '/table-layout.blade.php');
    (new ArtifactWriter)->apply($manifest);

    $alias = $layout === Layout::Pages ? 'user' : 'admin.product-category';
    expect(file_get_contents(base_path($identity->viewPath . '/index.blade.php')))
        ->toContain('<livewire:' . $alias . '.resource-table :loading="false" />');

    $tableSource = file_get_contents(app_path('Livewire/' . str_replace('\\', '/', $identity->name) . '/ResourceTable.php'));

    expect(file_get_contents(app_path('Traits/DefaultTableColumns.php')))->toContain('new RowNumberColumn(', "new Column('_actions',")->not->toContain('presentationKey');

    expect(str_replace("\r\n", "\n", $tableSource))->toContain(str_replace("\r\n", "\n", <<<'PHP'
    public const array FIELDS = [
        'slug' => [
            'label' => 'Slug',
            'type' => 'text',
            'searchable' => true,
            'sortable' => true,
        ],
PHP));

    loadGeneratedTableDefaults();

    foreach (glob(app_path('Livewire/' . str_replace('\\', '/', $identity->name) . '/*.php')) as $classFile) {
        require $classFile;
    }

    require base_path('routes/web.php');
    Route::getRoutes()->refreshNameLookups();

    if ($layout === Layout::Pages) {
        expect(Route::getRoutes()->getByName($identity->routes->namePrefix . 'show')->parameterNames())->toBe(['user']);
    }

    config()->set('livewire.component_layout', 'fixture-layout');
    $index = $identity->livewireNamespace . '\\IndexPage';
    $table = $identity->livewireNamespace . '\\ResourceTable';
    $this->actingAs(new GenericUser(['id' => 1]));

    $allowed = false;
    Gate::define('viewAny', static function () use (&$allowed): bool {
        return $allowed;
    });

    Gate::define('view', static fn ($user, ListedEntry $record): bool => $record->slug !== 'entry-12');

    Livewire::test($index)->assertForbidden();
    Livewire::test($table)->assertForbidden();

    $allowed = true;
    Livewire::test($index)->assertSee(__('sirius::sirius-ui.table.empty', ['label' => str(class_basename($identity->name))->headline()->lower()->plural()->toString()]));

    expect(is_file(lang_path('en/sirius-crud.php')))->toBeTrue();
    $directory = lang_path('id');

    (new Filesystem)->ensureDirectoryExists($directory);
    file_put_contents($directory . '/sirius-crud.php', "<?php return ['pages' => ['index' => 'Daftar :Resource']];");
    file_put_contents(lang_path('id.json'), json_encode([str(class_basename($identity->name))->headline()->lower()->toString() => 'produk'], JSON_THROW_ON_ERROR));

    app()->setLocale('id');
    Livewire::test($index)->assertSee('Daftar Produk');
    app()->setLocale('en');

    foreach (range(1, 14) as $i) {
        DB::table('listed_entries')->insert([
            'slug'         => 'entry-' . $i,
            'title'        => sprintf('Product %02d', $i),
            'internal'     => 'internal-value',
            'secret'       => 'hash-value',
            'password'     => 'password-value',
            'price'        => '19.90',
            'listed'       => $i !== 14,
            'opens_at'     => sprintf('08:%02d:30', $i),
            'published_at' => sprintf('2026-01-01 12:%02d:00', $i),
            'category_id'  => $i % 2 + 1,
            'opened'       => sprintf('2026-01-%02d', $i),
            'enabled'      => $i % 2 === 0,
            'deleted_at'   => $i === 13 ? now() : null,
        ]);
    }

    $component = Livewire::test($table)->assertSee('Product 01')->assertDontSee('Product 11')
        ->assertSee('source number')->assertSee('source actions')->assertDontSee('internal-value')->assertDontSee('hash-value')->assertDontSee('password-value');

    $rowNumbers = static function (string $html): array {
        $document = new DOMDocument;
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);

        $numbers = [];
        foreach ((new DOMXPath($document))->query('//tr[@data-table-row]/td[1]') as $cell) {
            $numbers[] = (int) trim($cell->textContent);
        }

        return $numbers;
    };
    $component->call('goToPage', 2)->assertSee('Product 11')->assertDontSee('Product 01');
    expect($rowNumbers($component->html()))->toBe([11, 12]);
    $component->call('sortBy', 'title')->call('sortBy', 'title')->assertSee('Product 12')->assertDontSee('Product 01');
    $component->set('search', 'Product 03')->assertSee('Product 03')->assertDontSee('Product 12');
    expect($rowNumbers($component->html()))->toBe([1]);
    $component->set('search', '')->set('filters.trash', '1')->assertSee('Product 13')->assertDontSee('Product 01');

    $component->set('filters.trash', '')->assertSee('Product 13')->assertDontSee('Product 14')
        ->set('filters.field_enabled', '0')->set('filters.start_opened', '2026-01-03')->set('filters.end_opened', '2026-01-05')
        ->assertSee('Product 03')->assertSee('Product 05')->assertDontSee('Product 04')
        ->set('filters.field_price', '19.90')->set('search', '03')->assertSee('Product 03')->assertDontSee('Product 05')
        ->call('resetFilters')->assertSet('filters.trash', '0');

    $component->set('search', '')->set('filters.end_opens_at', '08:03')->set('filters.start_opens_at', '08:03')
        ->set('filters.start_published_at', '2026-01-01 12:03:00')->set('filters.end_published_at', '2026-01-01 12:03:00')
        ->set('filters.field_category_id', '2')->assertSee('Product 03')->assertDontSee('Product 02')
        ->set('filters.field_category_id', '1')->assertDontSee('Product 03');

    Livewire::test($table)->set('filters.start_opened', '2026-01-07')->set('filters.end_opened', '2026-01-06')->assertStatus(422);
    Livewire::test($table)->set('filters.field_internal', 'secret')->assertStatus(422);

    Livewire::test($table)->call('sortBy', 'internal')->assertStatus(422);

    if ($layout === Layout::Pages) {
        $show = $identity->routes->namePrefix . 'show';
        $this->get(route($show, 'entry-1'))->assertOk()->assertSee('Product 01')->assertSee('19.90')->assertDontSee('internal-value');
        $this->get(route($show, 'entry-12'))->assertForbidden();
        $this->get(route($show, 'entry-13'))->assertOk();
        $this->get(route($show, 'entry-14'))->assertNotFound();
    } else {
        Livewire::test($index)->call('showDetail', 13)->assertSee('Product 13')->assertSee('19.90')->call('closeDetail')->assertDontSee('Product 13');
        Livewire::test($index)->call('showDetail', 12)->assertForbidden();
        Livewire::test($index)->call('showDetail', 14)->assertStatus(404);
    }
})->with([Layout::Pages, Layout::Dialogs]);
