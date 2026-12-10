<?php

declare(strict_types=1);

use App\Actions\Entry\BulkAction;
use App\Actions\Entry\CreateAction;
use App\Actions\Entry\DeleteAction;
use App\Actions\Entry\ForceDeleteAction;
use App\Actions\Entry\RestoreAction;
use App\Actions\Entry\UpdateAction;
use App\Livewire\Entry\CreatePage;
use App\Livewire\Entry\EditPage;
use App\Policies\ActionEntryPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Reactive;
use Livewire\Livewire;
use Sirius\LaravelBuilder\Definitions\FieldType;
use Sirius\LaravelBuilder\Definitions\Layout;
use Sirius\LaravelBuilder\Definitions\ModelDefinition;
use Sirius\LaravelBuilder\Definitions\Operation;
use Sirius\LaravelBuilder\Definitions\OperationSelection;
use Sirius\LaravelBuilder\Definitions\ResourceDefinition;
use Sirius\LaravelBuilder\Generators\ArtifactWriter;
use Sirius\LaravelBuilder\Generators\ResourceArtifacts;
use Sirius\LaravelBuilder\Inference\FieldPlanner;
use Sirius\LaravelBuilder\Schema\SchemaInspector;
use Sirius\LaravelBuilder\Support\ActionInput;
use Sirius\LaravelBuilder\Support\ReadValues;
use Sirius\LaravelBuilder\Support\ResourceNamer;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Fixtures\ActionEntry;
use Tests\Support\ArchitectureRules;
use Tests\Support\FieldFixtures;

it('executes generated actions with scoped keys, policy decisions and validated writes', function (): void {
    Schema::create('action_entries', static function (Blueprint $table): void {
        $table->uuid('entry_key')->primary();
        $table->string('name')->unique();
        $table->string('phone')->nullable();
        $table->string('secret');
        $table->decimal('amount', 12, 2);
        $table->json('settings');
        $table->text('notes');
        $table->boolean('admin')->default(false);
        $table->softDeletes();
    });

    $model = new ActionEntry;
    $definition = new ModelDefinition(ActionEntry::class, 'ActionEntry', true);
    $identity = (new ResourceNamer)->identify($definition, $model->getTable(), 'Entry');
    $schema = app(SchemaInspector::class)->inspect($model);
    $plans = [];

    foreach ($schema->columns as $column) {
        $type = match ($column->name) {
            'name'     => FieldType::Text,
            'phone'    => FieldType::Phone,
            'secret'   => FieldType::Password,
            'amount'   => $column->type === 'float' ? FieldType::Number : FieldType::Currency,
            'settings' => FieldType::Textarea,
            'notes'    => FieldType::Richtext,
            default    => null,
        };

        if ($type === null) {
            continue;
        }

        $plans[] = (new FieldPlanner)->plan($schema, $column, $type, cast: $model->getCasts()[$column->name] ?? null);
    }

    $resource = new ResourceDefinition($definition, $identity, new OperationSelection(true), fields: array_column($plans, 'field'), fieldPlans: $plans);
    $generator = new ResourceArtifacts;
    $manifest = $generator->plan($resource, 'entry_key', true, false);

    file_put_contents(base_path('composer.lock'), json_encode([
        'packages'     => [],
        'packages-dev' => [['name' => 'sirius/ui'], ['name' => 'ezyang/htmlpurifier']],
    ], JSON_THROW_ON_ERROR));

    try {
        $blocked = $generator->plan($resource, 'entry_key', true, false);
        expect(implode(' ', $blocked->blockers))->toContain('composer require sirius/ui', 'composer require ezyang/htmlpurifier');
        expect(fn () => (new ArtifactWriter)->apply($blocked))->toThrow(RuntimeException::class);
    } finally {
        unlink(base_path('composer.lock'));
    }

    (new ArtifactWriter)->apply($manifest);
    $view = file_get_contents(base_path($identity->viewPath . '/create.blade.php'));
    expect($view)->toMatch('/^ {8}<form wire:submit="saveCreate".*\R {12}<div class="grid gap-3">\R {16}<x-sirius::input /m')
        ->toMatch('/^ {20}<x-sirius::button type="submit"/m')
        ->toMatch('/^ {8}<\/form>$/m');

    loadGeneratedTableDefaults();
    $resolver = 'app/Traits/ResolvesActionModels.php';
    require base_path($resolver);
    $custom = file_get_contents(base_path($resolver)) . "\n// Application customization.\n";
    file_put_contents(base_path($resolver), $custom);
    $repeat = $generator->plan($resource, 'entry_key', true, false);
    expect($repeat->files)->not->toHaveKey($resolver)
        ->and(implode(' ', $repeat->warnings))->toContain('Using the existing ' . $resolver);

    Route::get('/entries', static fn (): string => '')->name('entries.index');
    Route::getRoutes()->refreshNameLookups();
    require app_path('Validation/EntryValidation.php');

    foreach ($manifest->files as $path => $file) {
        expect($file['after'])->not->toContain('Sirius\LaravelBuilder', 'sirius-builder::');

        if (str_starts_with($path, 'app/Actions/')) {
            expect($file['after'])->not->toContain('ColumnDefinition', 'FieldPlan', 'ActionInput::');
            expect(ArchitectureRules::violations($file['after'], 'Actions'))->toBe([]);
            require base_path($path);
        }
    }

    require app_path('Policies/ActionEntryPolicy.php');
    Gate::policy(ActionEntry::class, ActionEntryPolicy::class);
    $this->actingAs(new GenericUser(['id' => 1]));

    config()->set('database.default', 'unconfigured-default');
    $create = new CreateAction;
    $update = new UpdateAction;
    $delete = new DeleteAction;
    $restore = new RestoreAction;
    $purge = new ForceDeleteAction;
    $input = ['name' => 'Example', 'phone' => '+628123456789', 'secret' => 'my-password', 'secret_confirmation' => 'my-password', 'amount' => '1200.35', 'settings' => '{"size":3}', 'notes' => '<p onclick="bad()">Safe <strong>bold</strong></p><script>bad()</script>', 'unselected_key' => true];

    expect(fn () => $create->handle($input))->toThrow(AuthorizationException::class)
        ->and(ActionEntry::count())->toBe(0);

    $allowed = ['create', 'update', 'delete', 'restore', 'forceDelete'];
    Gate::before(static function ($user, string $ability) use (&$allowed): ?bool {
        return in_array($ability, $allowed, true) ? true : null;
    });

    expect(fn () => $create->handle([...$input, 'secret_confirmation' => 'wrong']))->toThrow(ValidationException::class);

    require app_path('Livewire/Entry/CreatePage.php');

    $component = Livewire::test(CreatePage::class)
        ->assertSeeHtml('wire:model.blur="form.name"')
        ->call('validateForm')->assertHasErrors(['form.name' => 'required'])
        ->assertSee(__('validation.required', ['attribute' => 'Name']));

    $component->set('form.phone', '+123')->assertHasErrors(['form.phone'])
        ->assertSee(__('sirius::validation.phone_number'))
        ->set('form.phone', '+628123456789')->assertHasNoErrors(['form.phone']);

    $component->set('form.secret', 'test')->call('validateForm')->assertHasErrors(['form.secret' => 'confirmed']);

    app('translator')->addLines(['validation.required' => 'Kolom :attribute wajib diisi.'], 'id');
    app()->setLocale('id');
    Livewire::test(CreatePage::class)->call('validateForm')->assertSee('Kolom Name wajib diisi.');
    expect(fn () => $create->handle([]))->toThrow(function (ValidationException $error): void {
        expect($error->errors()['name'])->toContain('Kolom Name wajib diisi.');
    });

    app()->setLocale('en');
    $component->set('form.secret_confirmation', 'test')->assertHasNoErrors(['form.secret']);
    $record = $create->handle([...$input, 'admin' => true]);

    $bulk = new BulkAction;
    $second = $create->handle([...$input, 'name' => 'Bulk test']);
    $keys = [$record->getKey(), $second->getKey()];
    sort($keys, SORT_STRING);
    $vetoBulk = true;

    ActionEntry::deleting(static function (ActionEntry $row) use ($keys, &$vetoBulk): ?bool {
        return $vetoBulk && $row->getKey() === $keys[1] ? false : null;
    });

    expect(fn () => $bulk->handle('delete', $keys))->toThrow(RuntimeException::class)
        ->and(ActionEntry::onlyTrashed()->count())->toBe(0);

    $vetoBulk = false;
    $allowed = array_diff($allowed, ['delete']);
    expect(fn () => $bulk->handle('delete', $keys))->toThrow(AuthorizationException::class);

    $allowed[] = 'delete';
    expect(fn () => $bulk->handle('delete', []))->toThrow(HttpException::class)
        ->and(fn () => $bulk->handle('delete', ['']))->toThrow(HttpException::class)
        ->and(fn () => $bulk->handle('delete', [false]))->toThrow(HttpException::class)
        ->and(fn () => $bulk->handle('delete', [$keys[0], $keys[0]]))->toThrow(HttpException::class)
        ->and(fn () => $bulk->handle('update', $keys))->toThrow(HttpException::class);
    $connection = $record->getConnection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();
    $bulk->handle('delete', $keys);
    $connection->disableQueryLog();
    $reads = array_filter($connection->getQueryLog(), static fn (array $query): bool => str_starts_with(strtolower($query['query']), 'select'));
    expect($reads)->toHaveCount(1);
    $bulk->handle('restore', $keys);
    $bulk->handle('delete', [$second->getKey()]);
    expect(fn () => $bulk->handle('delete', $keys))->toThrow(HttpException::class)
        ->and(fn () => $bulk->handle('restore', $keys))->toThrow(HttpException::class)
        ->and(ActionEntry::count())->toBe(1);

    $bulk->handle('restore', [$second->getKey()]);
    $bulk->handle('delete', [$second->getKey()]);
    $bulk->handle('forceDelete', [$second->getKey()]);
    expect(fn () => $bulk->handle('delete', $keys))->toThrow(HttpException::class);

    $veto = static fn (ActionEntry $entry): ?bool => $entry->name === 'Vetoed' ? false : null;
    ActionEntry::creating($veto);
    ActionEntry::updating($veto);
    $vetoed = [...$input, 'name' => 'Vetoed'];

    expect(fn () => $create->handle($vetoed))->toThrow(RuntimeException::class, __('sirius-crud.failed'))
        ->and(ActionEntry::count())->toBe(1)
        ->and(fn () => $update->handle($record->getKey(), $vetoed))->toThrow(RuntimeException::class, __('sirius-crud.failed'))
        ->and($record->fresh()->name)->toBe('Example');

    ActionEntry::creating(static function (ActionEntry $entry): void {
        if ($entry->name === 'simulate-unique-race') {
            $entry->name = 'Example';
        }
    });

    expect(fn () => $create->handle([...$input, 'name' => 'simulate-unique-race']))->toThrow(function (RuntimeException $error): void {
        expect($error->getPrevious())->toBeInstanceOf(PDOException::class)
            ->and($error->getMessage())->toBe(__('sirius-crud.failed_operate', ['operation' => 'create', 'subject' => 'entry']));
    });

    expect(ActionEntry::count())->toBe(1);

    require app_path('Livewire/Entry/EditPage.php');

    $editor = Livewire::test(EditPage::class, ['entry' => $record])
        ->assertSet('form.name', 'Example')
        ->assertSet('form.secret', null)
        ->set('form', [...$input, 'secret' => '', 'secret_confirmation' => ''])
        ->call('validateForm')->assertHasNoErrors();

    $key = $record->getKey();
    $hash = $record->secret;

    expect(fn () => $update->handle($key, [...$input, 'phone' => '+123']))->toThrow(ValidationException::class);

    expect($record->fresh()->phone)->toBe('+628123456789');

    expect(Hash::check('my-password', $hash))->toBeTrue()
        ->and($record->toArray())->not->toHaveKey('secret')
        ->and($record->fresh()->settings)->toBe(['size' => 3])
        ->and($record->fresh()->amount)->toBe('1200.35')
        ->and($record->fresh()->notes)->toBe('<p>Safe <strong>bold</strong></p>')
        ->and((bool) $record->fresh()->admin)->toBeFalse();

    $legacy = $record->fresh();
    $legacy->notes = '<p onmouseover="ignored()">Legacy</p>';
    $read = ReadValues::from($legacy, $plans);

    expect($read)->not->toHaveKey('secret')->and($read['notes'])->toBe('<p>Legacy</p>');
    expect(fn () => $create->handle($input))->toThrow(ValidationException::class);

    $allowed = [];

    $component->call('saveCreate')->assertForbidden();
    $editor->call('saveUpdate')->assertForbidden();
    expect(fn () => $update->handle($key, $input))->toThrow(AuthorizationException::class)
        ->and(fn () => $delete->handle($key))->toThrow(AuthorizationException::class);

    $allowed = ['create', 'update', 'delete', 'restore', 'forceDelete'];
    $scopes = ActionEntry::getAllGlobalScopes();

    try {
        ActionEntry::addGlobalScope('visible-entries', static fn (Builder $query) => $query->where('name', 'Outside this scope'));
        expect(fn () => $update->handle($key, $input))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $bulk->handle('delete', [$key]))->toThrow(HttpException::class);
    } finally {
        ActionEntry::setAllGlobalScopes($scopes);
    }

    $updated = $update->handle($key, [...$input, 'secret' => '']);
    expect($updated->secret)->toBe($hash)->and($updated->toArray())->not->toHaveKey('secret');
    expect(fn () => $update->handle($key, [...$input, 'settings' => '{bad']))->toThrow(ValidationException::class)
        ->and(fn () => $purge->handle($key))->toThrow(ModelNotFoundException::class);

    $changed = $update->handle($key, [...$input, 'settings' => '{}', 'secret' => 'replacement', 'secret_confirmation' => 'replacement']);
    expect(Hash::check('replacement', $changed->secret))->toBeTrue()
        ->and(json_decode($changed->fresh()->getRawOriginal('settings')))->toBeInstanceOf(stdClass::class);

    $hash = $changed->secret;
    $delete->handle($key);
    expect(ActionEntry::count())->toBe(0)->and(ActionEntry::onlyTrashed()->count())->toBe(1)
        ->and(fn () => $update->handle($key, $input))->toThrow(ModelNotFoundException::class);

    $allowed = [];
    expect(fn () => $restore->handle($key))->toThrow(AuthorizationException::class)
        ->and(fn () => $purge->handle($key))->toThrow(AuthorizationException::class);

    $allowed = ['restore', 'forceDelete', 'delete', 'create'];
    $restore->handle($key);

    expect(ActionEntry::findOrFail($key)->secret)->toBe($hash);
    $delete->handle($key);
    $purge->handle($key);

    expect(ActionEntry::withTrashed()->count())->toBe(0);
    ActionEntry::created(static function (): never {
        throw new RuntimeException('observer failed');
    });

    expect(fn () => $create->handle($input))->toThrow(RuntimeException::class, 'observer failed')
        ->and(ActionEntry::count())->toBe(0);

    $readOnly = new ResourceDefinition($definition, $identity, new OperationSelection(true, []));
    $files = $generator->plan($readOnly, 'entry_key', false, false)->files;
    expect(array_filter(array_keys($files), static fn (string $path): bool => str_starts_with($path, 'app/Actions/') || str_starts_with($path, 'app/Policies/')))->toBe([]);
});

it('protects dialog open and submit when a write permission changes', function (): void {
    Schema::create('action_entries', static function (Blueprint $table): void {
        $table->uuid('entry_key')->primary();
        $table->string('name');
        $table->softDeletes();
    });

    $entry = ActionEntry::create(['name' => 'Original']);
    $definition = new ModelDefinition(ActionEntry::class, 'ActionEntry', true);
    $identity = (new ResourceNamer)->identify($definition, 'action_entries', 'ProtectedDialog');
    $column = FieldFixtures::column(['name' => 'name']);
    $plan = (new FieldPlanner)->plan(FieldFixtures::table([$column]), $column, FieldType::Text);
    $resource = new ResourceDefinition($definition, $identity, new OperationSelection(true, [Operation::Create, Operation::Update]), Layout::Dialogs, fields: [$plan->field], fieldPlans: [$plan]);

    (new ArtifactWriter)->apply((new ResourceArtifacts)->plan($resource, 'entry_key', false, false));
    $view = file_get_contents(base_path($identity->viewPath . '/index.blade.php'));
    foreach (['create', 'update'] as $mode) {
        expect($view)->toContain("                    @if (\$formMode === '$mode')\n                        <form ", "\n                                <x-sirius::input ");
    }
    expect($view)->toMatch('/^ {36}<x-sirius::button type="submit"/m')
        ->toMatch('/^ {24}<\/form>\R {20}@endif\R {16}<\/x-slot:body>/m');
    loadGeneratedTableDefaults();

    require app_path('Validation/ProtectedDialogValidation.php');
    require app_path('Livewire/ProtectedDialog/IndexPage.php');
    require app_path('Livewire/ProtectedDialog/ResourceTable.php');
    require app_path('Actions/ProtectedDialog/CreateAction.php');
    require app_path('Actions/ProtectedDialog/UpdateAction.php');

    $this->actingAs(new GenericUser(['id' => 1]));
    $writes = false;

    Gate::before(static function ($user, string $ability) use (&$writes): bool {
        return in_array($ability, ['view', 'viewAny'], true) || $writes;
    });

    $index = $identity->livewireNamespace . '\\IndexPage';
    Livewire::test($index)->assertDontSeeHtml('class="mb-3 sir-button')->assertDontSeeHtml('aria-label="Edit"')->call('openCreate')->assertForbidden();
    Livewire::test($index)->call('openUpdate', $entry->getKey())->assertForbidden();

    $writes = true;
    $refresh = 'table:refresh.protecteddialog-table';
    $loading = new ReflectionProperty($identity->livewireNamespace . '\\ResourceTable', 'loading');
    expect($loading->getAttributes(Reactive::class))->toBeEmpty();
    Livewire::test($index)->call('openCreate')->assertNotDispatched($refresh)
        ->call('saveCreate')->assertHasErrors('form.name')->assertNotDispatched($refresh)
        ->call('closeForm')->assertNotDispatched($refresh);
    $create = Livewire::test($index)->call('openCreate');
    $edit = Livewire::test($index)->call('openUpdate', $entry->getKey())->assertSet('form.name', 'Original');
    $writes = false;

    $create->call('saveCreate')->assertForbidden();
    $edit->call('saveUpdate')->assertForbidden();
    expect(ActionEntry::count())->toBe(1)->and($entry->fresh()->name)->toBe('Original');
    $writes = true;
    Livewire::test($index)->call('openCreate')->set('form.name', 'Created')->call('saveCreate')->assertDispatched($refresh);
    Livewire::test($index)->call('openUpdate', $entry->getKey())->assertNotDispatched($refresh)
        ->set('form.name', 'Edited')->assertNotDispatched($refresh)->call('saveUpdate')->assertDispatched($refresh);
});

it('hashes passwords with plain attributes and verifies custom setters before saving', function (): void {
    $column = FieldFixtures::column(['name' => 'secret']);
    $plan = (new FieldPlanner)->plan(FieldFixtures::table([$column]), $column, FieldType::Password);
    $input = ['secret' => 'private-value', 'secret_confirmation' => 'private-value'];
    $plain = new class extends Model {};

    $mutator = new class extends Model
    {
        public function setSecretAttribute(string $value): void
        {
            $this->attributes['secret'] = Hash::make($value);
        }
    };

    foreach ([$plain, $mutator] as $record) {
        ActionInput::assign($record, [$plan], $input);
        expect(Hash::check($input['secret'], $record->secret))->toBeTrue()
            ->and($record->toArray())->not->toHaveKey('secret');
    }

    $incompatible = new class extends Model
    {
        public function setSecretAttribute(string $value): void
        {
            $this->attributes['secret'] = $value;
        }
    };

    expect(fn () => ActionInput::assign($incompatible, [$plan], $input))->toThrow(RuntimeException::class);
});
