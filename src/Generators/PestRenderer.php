<?php

declare(strict_types=1);

namespace Sirius\LaravelBuilder\Generators;

use Illuminate\Support\Str;
use Sirius\LaravelBuilder\Definitions\FieldPlan;
use Sirius\LaravelBuilder\Definitions\FieldType;
use Sirius\LaravelBuilder\Definitions\Layout;
use Sirius\LaravelBuilder\Definitions\Operation;
use Sirius\LaravelBuilder\Definitions\ResourceDefinition;
use Sirius\LaravelBuilder\Support\ResourceNamer;

final readonly class PestRenderer
{
    public function __construct(private ResourceDefinition $resource, private StubRenderer $stubs, private bool $scaffold) {}

    public function render(string $namespace, bool $browser): string
    {
        $input = $prepare = [];
        foreach ($this->resource->fieldPlans as $plan) {
            if (!$plan->field->writable) {
                continue;
            }

            $column = $plan->field->column;
            $key = var_export($column, true);
            $input[] = '            ' . $key . ' => ' . $this->sample($plan) . ',';
            if ($plan->confirmation !== null) {
                $confirmation = var_export($plan->confirmation->column, true);
                $input[] = '            ' . $confirmation . ' => ' . $this->sample($plan) . ',';
                $prepare[] = '        unset($attributes[' . $confirmation . ']);';
                $prepare[] = '        $attributes[' . $key . '] = \Illuminate\Support\Facades\Hash::make($attributes[' . $key . ']);';
            }

            if ($plan->usesJson() && in_array($plan->cast, ['array', 'json', 'collection', 'object'], true)) {
                $prepare[] = '        $attributes[' . $key . '] = json_decode($attributes[' . $key . '], true, flags: JSON_THROW_ON_ERROR);';
            }
        }

        $cases = $browser ? (new BrowserTestRenderer($this->resource))->cases() : $this->features();
        $tests = [];
        foreach ($cases as $description => $body) {
            $tests[] = 'it(' . var_export($description, true) . ", function (): void {\n" . BladeIndentation::apply($body, '    ') . "\n});";
        }

        return $this->stubs->render('pest', [
            'namespace' => $namespace,
            'model'     => $this->resource->model->className,
            'access'    => $this->access() . ($browser || !$this->resource->operations->includes(Operation::Create) && !$this->resource->operations->includes(Operation::Update) ? '' : $this->validationHelper()),
            'input'     => implode("\n", $input),
            'prepare'   => $prepare !== [] ? implode("\n", $prepare) . "\n" : '',
            'tests'     => implode("\n\n", $tests),
        ]);
    }

    private function validationHelper(): string
    {
        return <<<'PHP'
    $this->assertCrudInvalid = function (string $field, callable $submit): void {
        try {
            $submit();
            $this->fail('Expected validation to fail for ' . $field);
        } catch (\Illuminate\Validation\ValidationException $exception) {
            expect($exception->errors())->toHaveKey($field);
        }
    };


PHP;
    }

    private function authenticated(): bool
    {
        return in_array('auth', $this->resource->identity->routes->middleware, true);
    }

    private function access(): string
    {
        if (!$this->authenticated() && !$this->resource->policy->enforce) {
            return '';
        }

        $access = <<<'PHP'
    // Replace this actor with an application user when middleware needs a real account.
    $this->actingAs(new \Illuminate\Auth\GenericUser(['id' => 1]));

PHP;

        if ($this->resource->policy->enforce) {
            $access .= "\n" . <<<'PHP'
    // Explicit permissions for this test only. Production policy files remain untouched.
    $this->crudAllowed = true;
    \Illuminate\Support\Facades\Gate::before(function ($actor, string $ability, array $arguments): ?bool {
        $target = $arguments[0] ?? null;

        return $target === Subject::class || $target instanceof Subject ? $this->crudAllowed : null;
    });
PHP;
        }

        return $access . "\n\n";
    }

    private function sample(FieldPlan $plan): string
    {
        if ($plan->usesJson()) {
            return "'{\"example\":true}'";
        }

        if (in_array($plan->column->type, ['uuid', 'ulid'], true)) {
            return '(string) \Illuminate\Support\Str::' . $plan->column->type . '()';
        }

        $choice = $plan->options[0]['value'] ?? $plan->column->enumValues[0] ?? '1';

        return match ($plan->field->type) {
            FieldType::Email                       => '$token . \'@example.test\'',
            FieldType::Password                    => "'Example!42' . \$token",
            FieldType::Phone                       => "'+14155552671'",
            FieldType::Url                         => "'https://example.test/' . \$token",
            FieldType::Number, FieldType::Currency => '12',
            FieldType::Boolean                     => 'true',
            FieldType::Date                        => "'2026-01-15'",
            FieldType::Datetime                    => "'2026-01-15 10:30:00'",
            FieldType::Time                        => "'10:30'",
            FieldType::Select                      => var_export($choice, true),
            default                                => 'substr($token, 0, ' . min(12, $plan->column->length ?? 12) . ')',
        };
    }

    /** @return array<string,string> */
    private function features(): array
    {
        $id = $this->resource->identity;
        $route = $id->routes->namePrefix;
        $index = "route('{$route}index')";
        $component = '\\' . $id->livewireNamespace . '\\IndexPage';

        $cases = [
            'lists the resource'        => "\$this->get($index)\n    ->assertOk()\n    ->assertSeeLivewire($component::class);",
            'opens the selected detail' => '$subject = ($this->crudFixture)();' . "\n" . ($this->resource->layout === Layout::Pages
                ? "\$this->get(route('{$route}show', \$subject))->assertOk()->assertSeeLivewire(\\{$id->livewireNamespace}\\ShowPage::class);"
                : "\\Livewire\\Livewire::test($component::class)\n    ->call('showDetail', \$subject->getKey())\n    ->assertSet('detailKey', \$subject->getKey())\n    ->assertStatus(200);"),
        ];

        if ($this->authenticated()) {
            $cases['requires authentication'] = "\$this->actingAsGuest();\n\$this->getJson($index)->assertUnauthorized();";
        }

        if ($this->resource->policy->enforce) {
            $cases['denies access without view any permission'] = "\$this->crudAllowed = false;\n\$this->get($index)->assertForbidden();";
        }

        if ($this->scaffold) {
            $cases['denies access with the unmodified scaffold policy'] = <<<PHP
\$this->crudAllowed = null;
expect(\Illuminate\Support\Facades\Gate::getPolicyFor(Subject::class))->not->toBeNull();
\$this->get($index)->assertForbidden();
PHP;
        }

        foreach ($this->resource->operations->selected as $operation) {
            $ability = Str::camel($operation->value);
            $abilityName = $ability === 'forceDelete' ? 'force delete' : $ability;
            $action = 'app(\\' . $id->actionNamespace . '\\' . Str::studly($operation->value) . 'Action::class)';
            $setup = $operation === Operation::Create ? '' : '$subject = ($this->crudFixture)();' . "\n";
            $trashed = in_array($operation, [Operation::Restore, Operation::PermanentDelete], true);

            if ($trashed) {
                $setup .= "\$subject->delete();\n";
            }

            $args = match ($operation) {
                Operation::Create => '$input',
                Operation::Update => '$subject->getKey(), $input',
                default           => '$subject->getKey()',
            };

            $call = $action . '->handle(' . $args . ')';
            if ($this->resource->policy->enforce) {
                $testBody = $setup . '$this->crudAllowed = false;';
                if (in_array($ability, ['create', 'update'])) {
                    $testBody .= "\n\$input = (\$this->crudInput)();";
                }

                $cases["denies $abilityName without permission"] = "$testBody\nexpect(fn () => $call)->toThrow(\\Illuminate\\Auth\\Access\\AuthorizationException::class);";
            }

            if (in_array($operation, [Operation::Create, Operation::Update], true)) {
                $this->writes($cases, $operation, $setup, $call);

                continue;
            }

            $check = match ($operation) {
                Operation::Restore => 'expect(Subject::query()->whereKey($keys)->count())->toBe(count($keys));',
                Operation::Delete  => $this->resource->model->softDeletes
                    ? 'expect(Subject::onlyTrashed()->whereKey($keys)->count())->toBe(count($keys));'
                    : 'expect(Subject::query()->whereKey($keys)->exists())->toBeFalse();',
                default => 'expect(Subject::withTrashed()->whereKey($keys)->exists())->toBeFalse();',
            };

            $cases["applies $abilityName to one model"] = $setup . "\$keys = [\$subject->getKey()];\n\n$call;\n$check";
            $cases["applies bulk $abilityName to both selected models"] = $setup . "\$other = (\$this->crudFixture)();\n" . ($trashed ? "\$other->delete();\n" : '')
                . "\$keys = [\$subject->getKey(), \$other->getKey()];\n\napp(\\{$id->actionNamespace}\\BulkAction::class)->handle('$ability', \$keys);\n$check";
            $cases["rejects duplicate keys for $abilityName"] = $setup . "expect(fn () => {$action}->handle([\$subject->getKey(), \$subject->getKey()]))\n    ->toThrow(\\Symfony\\Component\\HttpKernel\\Exception\\HttpException::class);";
        }

        return $cases;
    }

    /** @param array<string,string> $cases */
    private function writes(array &$cases, Operation $operation, string $setup, string $call): void
    {
        $update = $operation === Operation::Update;
        $verb = $operation->value;
        $start = $setup . "\$input = (\$this->crudInput)();\n";
        $body = $start . "\$saved = $call;\n\$fresh = Subject::query()->findOrFail(\$saved->getKey());\n";
        $body .= "\n" . ($update ? 'expect($fresh->is($subject))->toBeTrue();' : 'expect($saved->wasRecentlyCreated)->toBeTrue();');
        $invalid = "\n(\$this->assertCrudInvalid)(%key%, fn () => $call);";
        $id = $this->resource->identity;
        $parameter = ResourceNamer::parameterName($id->name);
        $livewire = '\\Livewire\\Livewire::test(\\' . $id->livewireNamespace . '\\';

        $form = $this->resource->layout === Layout::Dialogs
            ? $livewire . "IndexPage::class)\n    ->call(" . ($update ? "'openUpdate', \$subject->getKey())" : "'openCreate')")
            : $livewire . ($update ? "EditPage::class, ['$parameter' => \$subject])" : 'CreatePage::class)');

        if ($update) {
            $cases['rejects a forged edit key'] = $setup . "\n\$editor = $form;\n\nexpect(fn () => \$editor->set('{$parameter}Key', 'forged'))\n    ->toThrow(\\Livewire\\Features\\SupportLockedProperties\\CannotUpdateLockedPropertyException::class);";
        }

        $save = $update ? 'saveUpdate' : 'saveCreate';
        $success = $this->resource->layout === Layout::Dialogs ? "assertDispatched('toast:show')" : "assertRedirect(route('{$id->routes->namePrefix}index'))";
        $cases["submits the $verb form"] = $start . "\n$form\n    ->set('form', \$input)\n    ->call('$save')\n    ->assertHasNoErrors()\n    ->$success;";

        foreach ($this->resource->fieldPlans as $plan) {
            if (!$plan->field->writable) {
                continue;
            }

            $name = $plan->field->column;
            $key = var_export($name, true);
            $failure = str_replace('%key%', $key, $invalid);

            if ($plan->validation->isRequired($update) && (!$update || $plan->confirmation === null)) {
                $cases["requires $name on $verb"] = $start . "unset(\$input[$key]);" . $failure;
            }

            if ($plan->confirmation !== null) {
                $body .= "\nexpect(\\Illuminate\\Support\\Facades\\Hash::check(\$input[$key], \$fresh->getRawOriginal($key)))->toBeTrue();";
                $cases["confirms $name on $verb"] = $start . "\$input['{$name}_confirmation'] = 'mismatch';" . $failure;
                if ($update) {
                    $cases["preserves $name on blank update"] = $start . "\$input[$key] = '';\n\n$call;\nexpect(\$subject->fresh()->getRawOriginal($key))->toBe(\$subject->getRawOriginal($key));";
                }
            } elseif (in_array($plan->field->type, [FieldType::Number, FieldType::Currency], true)) {
                $body .= "\nexpect((float) \$fresh->getRawOriginal($key))->toBe((float) \$input[$key]);";
            } elseif (in_array($plan->field->type, [FieldType::Text, FieldType::Email, FieldType::Url, FieldType::Textarea, FieldType::Select, FieldType::Boolean], true) && !$plan->usesJson()) {
                $body .= "\nexpect((string) \$fresh->getRawOriginal($key))->toBe((string) \$input[$key]);";
            }

            if (in_array('unique', array_column($plan->validation->constraints, 'kind'), true)) {
                $cases["rejects duplicate $name on $verb"] = $start . "\$other = (\$this->crudFixture)();\n\$input[$key] = \$other->getRawOriginal($key);" . $failure;
            }

            if (array_intersect(['email', 'numeric', 'boolean', 'string'], $plan->validation->rules($update))) {
                $cases["validates the type of $name on $verb"] = $start . "\$input[$key] = ['invalid'];" . $failure;
            }
        }

        $cases["persists a valid $verb"] = $body;

        if ($update) {
            $cases['rejects a stale update key'] = $start . "\$subject->delete();\n\nexpect(fn () => $call)\n    ->toThrow(\\Illuminate\\Database\\Eloquent\\ModelNotFoundException::class);";
        }
    }
}
