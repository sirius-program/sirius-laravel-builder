<?php

declare(strict_types=1);

namespace Sirius\LaravelBuilder\Generators;

use Illuminate\Support\Str;
use Sirius\LaravelBuilder\Definitions\FieldType;
use Sirius\LaravelBuilder\Definitions\Layout;
use Sirius\LaravelBuilder\Definitions\Operation;
use Sirius\LaravelBuilder\Definitions\ResourceDefinition;
use Sirius\LaravelBuilder\Support\ResourceNamer;

final readonly class FormRenderer
{
    private string $scope;

    private string $model;

    private string $key;

    private string $tag;

    public function __construct(private ResourceDefinition $resource, private FieldRenderer $fields = new FieldRenderer)
    {
        $this->scope = Str::slug(str_replace('\\', '-', $resource->identity->name));
        $this->model = '\\' . $resource->model->className;
        $this->key = '$this->' . ResourceNamer::parameterName($resource->identity->name) . 'Key';
        $this->tag = 'x-' . config('sirius-ui.namespace.blade', 'sirius') . '::';
    }

    public function members(string $page): string
    {
        $dialog = $page === 'index';
        $members = [];
        if ($dialog) {
            $members[] = "#[\\Livewire\\Attributes\\Locked]\n    public ?string \$formMode = null;\n\n    #[\\Livewire\\Attributes\\Locked]\n    public int \$formCycle = 0;";
            $reset = $this->resource->operations->includes(Operation::Update) ? "\n        {$this->key} = null;" : '';
            $members[] = <<<PHP
public function closeForm(): void
    {
        \$this->formMode = null;{$reset}
        \$this->form = null;
        \$this->resetValidation();
    }
PHP;
        }

        foreach ([Operation::Create, Operation::Update] as $operation) {
            $edit = $operation === Operation::Update;
            if (!$this->resource->operations->includes($operation) || (!$dialog && $page !== ($edit ? 'edit' : 'create'))) {
                continue;
            }
            $mode = $operation->value;
            $method = ucfirst($mode);
            $subject = '$' . ResourceNamer::parameterName($this->resource->identity->name);
            $target = $edit ? $subject : $this->model . '::class';
            $guard = $this->resource->policy->enforce ? "\n        \\Illuminate\\Support\\Facades\\Gate::authorize('$mode', $target);" : '';
            if ($edit) {
                $members[] = $this->prefill($subject);
            }
            if ($dialog) {
                $argument = $edit ? 'int|string $key' : '';
                $load = $edit ? "\n        $subject = {$this->model}::query()->findOrFail(\$key);" : '';
                $fill = $edit ? "\n        {$this->key} = \$key;\n        \$this->fillForm($subject);" : "\n        \$this->form = " . $this->createDefaults() . ';';
                $members[] = <<<PHP
public function open{$method}({$argument}): void
    {{$load}{$guard}

        \$this->closeForm();{$fill}
        \$this->formCycle++;
        \$this->formMode = '{$mode}';
    }
PHP;
            }
            $state = $dialog ? "\n        abort_unless(\$this->formMode === '$mode', 403);" : '';
            $args = ($edit ? $this->key . ', ' : '') . '$this->form';
            $action = '\\' . $this->resource->identity->actionNamespace . '\\' . $method . 'Action';
            $route = $this->resource->identity->routes->namePrefix . 'index';
            $feedback = $dialog
                ? "\$this->closeForm();\n        \$this->dispatch('dialog:hide', id: '{$this->scope}-form');\n        \$this->dispatch('table:refresh.{$this->scope}-table');\n        \$this->dispatch('toast:show', id: '{$this->scope}-$mode');"
                : "session()->flash('{$this->scope}-saved', '$mode');\n        \$this->redirectRoute('$route', navigate: true);";
            $members[] = <<<PHP
public function save{$method}(): void
    {{$state}
        \$this->validateForm();
        
        try {
            app({$action}::class)->handle({$args});
        } catch (\Illuminate\Validation\ValidationException \$exception) {
            foreach (\$exception->errors() as \$field => \$messages) {
                foreach (\$messages as \$message) {
                    \$this->addError('form.' . \$field, \$message);
                }
            }
            return;
        } catch (\Illuminate\Auth\Access\AuthorizationException \$exception) {
            throw \$exception;
        } catch (\Throwable \$exception) {
            report(\$exception);
            \$this->dispatch('dialog:show', id: '{$this->scope}-write-failure');
            return;
        }

        {$feedback}
    }
PHP;
        }

        return "\n\n    " . implode("\n\n    ", $members);
    }

    public function createDefaults(): string
    {
        $defaults = [];
        foreach ($this->resource->fieldPlans as $plan) {
            if ($plan->field->writable && $plan->field->type === FieldType::Boolean && $plan->field->control !== 'radio'
                && $plan->validation->isRequired(false)) {
                $defaults[] = var_export($plan->field->column, true) . ' => false';
            }
        }

        return '[' . implode(', ', $defaults) . ']';
    }

    private function prefill(string $subject): string
    {
        $lines = ['$this->form = [];'];
        foreach ($this->resource->fieldPlans as $plan) {
            $field = $plan->field;
            if (!$field->writable || $field->type === FieldType::Password || in_array(strtolower($field->column), ['password', 'remember_token'], true)) {
                continue;
            }

            $key = var_export($field->column, true);
            $value = match (true) {
                $plan->usesJson() && in_array($plan->cast, ['array', 'json', 'object', 'collection'], true) => 'json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)',
                $field->type === FieldType::Richtext                                                        => '\\' . ValidationRenderer::className($this->resource) . '::clean($value)',
                $field->type === FieldType::Boolean                                                         => ($field->control === 'radio' ? '(string) (int) (bool) ' : '(bool) ') . '$value',
                $field->type === FieldType::Select || $field->control === 'radio'                           => '(string) ($value instanceof \BackedEnum ? $value->value : ($value instanceof \UnitEnum ? $value->name : $value))',
                default                                                                                     => '$value',
            };

            if (in_array($field->type, [FieldType::Date, FieldType::Datetime, FieldType::Time], true)) {
                $format = match ($field->type) {
                    FieldType::Date => 'Y-m-d',
                    FieldType::Time => 'H:i',
                    default         => 'Y-m-d H:i:s',
                };

                $fallback = $field->type === FieldType::Time ? "preg_replace('/^(\\d\\d:\\d\\d):00$/D', '$1', \$value)" : '$value';
                $outputFormat = match ($field->type) {
                    FieldType::Time     => "(\$value->format('s.u') === '00.000000' ? '$format' : 'H:i:s.u')",
                    FieldType::Datetime => "(\$value->format('u') === '000000' ? '$format' : 'Y-m-d H:i:s.u')",
                    default             => var_export($format, true),
                };

                $value = "\$value instanceof \\DateTimeInterface ? \\DateTimeImmutable::createFromInterface(\$value)->setTimezone(new \\DateTimeZone(config('app.timezone')))->format($outputFormat) : $fallback";
            }

            $lines[] = '';
            $lines[] = "if (self::visibleField($subject, $key)) {";
            $lines[] = "    \$value = {$subject}->getAttribute($key);";
            $lines[] = "    \$this->form[$key] = " . ($value === '$value' ? $value : "\$value === null ? null : ($value)") . ';';
            $lines[] = '}';
        }

        return "private function fillForm({$this->model} $subject): void\n    {\n        " . implode("\n        ", $lines) . "\n    }";
    }

    public function createTrigger(ReadRenderer $read): string
    {
        $tag = $this->tag;
        $label = $read->message('create');
        $route = $this->resource->identity->routes->namePrefix . 'create';
        $trigger = $this->resource->layout === Layout::Dialogs
            ? DialogRenderer::triggerButton($tag, $this->scope . '-form', '$wire.openCreate()', 'plus', 'md', 'primary', 'class="mb-3"', 'data-crud-create', "{{ $label }}")
            : "<{$tag}button wire:navigate as=\"a\" :href=\"route('$route')\" size=\"md\" variant=\"primary\" class=\"mb-3 inline-flex items-center gap-2\"><{$tag}icon name=\"heroicon-o-plus\" /> {{ $label }}</{$tag}button>";

        if ($this->resource->policy->enforce) {
            return "@can('create', {$this->model}::class)\n" . BladeIndentation::apply($trigger, '        ') . "\n    @endcan";
        }

        return ltrim(BladeIndentation::apply($trigger, '    '));
    }

    /** @return array<string, list<string>> */
    public function sections(string $page, ReadRenderer $read): array
    {
        $tag = $this->tag;
        $dialog = $this->resource->layout === Layout::Dialogs;
        $route = $this->resource->identity->routes->namePrefix;
        $sections = [];
        $forms = '';

        foreach ([Operation::Create, Operation::Update] as $operation) {
            if (!$this->resource->operations->includes($operation)) {
                continue;
            }

            $mode = $operation->value;
            $edit = $operation === Operation::Update;

            if ($page === 'index') {
                $open = $dialog ? '' : " :open=\"session('{$this->scope}-saved') === '$mode'\"";
                $sections['toasts'][] = "<{$tag}toast id=\"{$this->scope}-$mode\" variant=\"success\" :title=\"" . $read->message('success') . '" :text="' . $read->message('completed.' . $mode) . "\"$open />";

                if (!$dialog) {
                    continue;
                }
            } elseif ($page !== ($edit ? 'edit' : 'create')) {
                continue;
            }

            $method = 'save' . ucfirst($mode);
            $cancel = $read->message('cancel');
            $controls = $dialog ? "<{$tag}button type=\"button\" icon=\"heroicon-o-x-mark\" data-sir-dialog-close>{{ $cancel }}</{$tag}button>" : "<{$tag}button wire:navigate as=\"a\" :href=\"route('{$route}index')\" class=\"inline-flex items-center gap-2\"><{$tag}icon name=\"heroicon-o-x-mark\" /> {{ $cancel }}</{$tag}button>";
            $cycle = $dialog ? '-{{ $formCycle }}' : '';
            $fields = '';
            foreach ($this->resource->fieldPlans as $plan) {
                $fields .= $this->fields->render($plan, $this->scope, indentation: '        ', updating: $edit);
            }

            $inputs = str_replace('wire:model="', 'wire:model.blur="', rtrim($fields));
            $submit = $read->message('submit');
            $form = <<<BLADE
<form wire:submit="{$method}" wire:key="{$this->scope}-{$mode}-form{$cycle}" novalidate>
    <div class="grid gap-3">
{$inputs}
        <div class="mt-3 flex flex-row-reverse justify-between">
            <{$tag}button type="submit" icon="heroicon-o-paper-airplane" wire:loading.class="sir-button--loading" wire:target="{$method}" variant="primary">
                {{ {$submit} }}
            </{$tag}button>
            {$controls}
        </div>
    </div>
</form>
BLADE;
            $forms .= $dialog ? "@if (\$formMode === '$mode')\n" . BladeIndentation::apply($form, '    ') . "\n@endif\n" : $form;
        }

        if ($forms !== '') {
            if ($dialog) {
                $attributes = DialogRenderer::closeAttribute('closeForm');
                $failureAlert = DialogRenderer::failureAlert($tag, $this->scope . '-form');
                $slot = BladeIndentation::apply(rtrim($forms), '        ');
                $sections['dialogs'][] = <<<BLADE
<{$tag}dialog id="{$this->scope}-form"
    initial-focus="form :is(input:not([type=hidden]), select, textarea, button):not([disabled])"
    {$attributes}>
    <x-slot:header>
        {{ ucwords(\$formMode === 'update' ? {$read->message('pages.edit')} : {$read->message('pages.create')}) }}
    </x-slot:header>
    <x-slot:body>
{$slot}
    </x-slot:body>
</{$tag}dialog>
BLADE;
                $sections['alerts'][] = $failureAlert;
            } else {
                $sections['body'][] = $forms;
            }

            $resume = $dialog ? " x-on:dialog:close=\"if (\$wire.formMode && \$event.detail.reason !== 'replaced') \$dispatch('dialog:show', { id: '{$this->scope}-form' })\"" : '';
            $sections['alerts'][] = "<{$tag}alert id=\"{$this->scope}-write-failure\" variant=\"danger\" :title=\"" . $read->message('failed') . '" :text="' . $read->message('failure_message') . "\" :closable=\"true\"$resume />";
        }

        return $sections;
    }
}
