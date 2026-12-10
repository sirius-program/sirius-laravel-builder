<?php

declare(strict_types=1);

namespace Sirius\LaravelBuilder\Generators;

use Illuminate\Support\Str;
use Sirius\LaravelBuilder\Definitions\FieldType;
use Sirius\LaravelBuilder\Definitions\Layout;
use Sirius\LaravelBuilder\Definitions\Operation;
use Sirius\LaravelBuilder\Definitions\ResourceDefinition;
use Sirius\LaravelBuilder\Support\ResourceNamer;

final readonly class ReadRenderer
{
    public function __construct(private ResourceDefinition $resource) {}

    public function resourceLabel(bool $plural = false): string
    {
        $label = Str::lower(Str::headline(class_basename($this->resource->identity->name)));

        return $plural ? Str::plural($label) : $label;
    }

    public function message(string $key): string
    {
        return "__('sirius-crud." . $key . "', ['resource' => __(" . var_export($this->resourceLabel(), true) . ')])';
    }

    public function table(StubRenderer $stubs): string
    {
        $model = '\\' . $this->resource->model->className;
        $query = $model . '::query()';

        $members = ["\n    public function mount(?string \$id = null, ?string \$recordLabel = null): void\n    {\n        parent::mount(\$id ?? " . var_export($this->feedbackId('table'), true) . ', $recordLabel ?? ' . var_export($this->resourceLabel(true), true) . ");\n    }"];
        if ($this->resource->model->softDeletes) {
            $query = "match (\$this->filters['trash'] ?? '') {\n            '' => $model::withTrashed(),\n            '1' => $model::onlyTrashed(),\n            default => $model::withoutTrashed(),\n        }";
        }

        if ($this->mutations() !== []) {
            $members[] = $stubs->render('table-bulk', [
                'model'       => $model,
                'bulk_view'   => var_export($this->resource->identity->viewName . '.bulk-actions', true),
                'bulk_action' => '\\' . $this->resource->identity->actionNamespace . '\\BulkAction',
                'scope'       => $this->resource->model->softDeletes ? 'withTrashed()' : 'query()',
                'eligibility' => $this->resource->model->softDeletes ? '$operation === \\App\\Enums\\Operation::Delete ? !$row->trashed() : $row->trashed()' : 'true',
                'permission'  => $this->resource->policy->enforce ? ' && \\Illuminate\\Support\\Facades\\Gate::allows($operation, $row)' : '',
                'operations'  => '[' . implode(', ', array_map(static fn (string $ability): string => ('\\App\\Enums\\Operation::' . Str::pascal($ability)), array_keys($this->mutations()))) . ']',
            ]);
        }

        foreach ($this->mutations() as $ability => $action) {
            $class = '\\' . $this->resource->identity->actionNamespace . '\\' . $action;
            $success = var_export($this->feedbackId($ability), true);
            $failure = var_export($this->feedbackId('failure'), true);
            $confirmation = var_export($this->feedbackId($ability . '-confirm') . '-', true);
            $members[] = <<<PHP

    public function {$ability}(int|string \$key): void
    {
        try {
            app({$class}::class)->handle(\$key);
        } catch (\\Throwable \$exception) {
            report(\$exception);
            \$this->dispatch('dialog:show', id: {$failure});

            return;
        }

        \$this->dispatch('dialog:hide', id: {$confirmation} . bin2hex((string) \$key));
        \$this->dispatch('toast:show', id: {$success});
    }
PHP;
        }

        return $stubs->render('table', [
            'namespace'    => $this->resource->identity->livewireNamespace,
            'model'        => $model,
            'fields'       => $this->arrayLiteral($this->fields()),
            'guard'        => $this->resource->policy->enforce ? '\Illuminate\Support\Facades\Gate::authorize(\'viewAny\', ' . $model . '::class);' : '',
            'query'        => $query,
            'members'      => implode("\n", $members),
            'actions_view' => var_export($this->resource->identity->viewName . '.row-actions', true),
            'boolean_view' => var_export($this->resource->identity->viewName . '.boolean-badge', true),
        ]);
    }

    /** @return array<string,array<string,mixed>> */
    private function fields(): array
    {
        $fields = [];
        foreach ($this->resource->fieldPlans as $plan) {
            $field = $plan->field;

            if ($field->type === FieldType::Password || $plan->cast === 'hashed' || in_array(strtolower($field->column), ['password', 'remember_token'], true)) {
                continue;
            }

            $fields[$field->column] = [
                'label'      => $field->label,
                'type'       => $field->type->value,
                'searchable' => in_array($plan->column->type, ['string', 'text'], true) && !$plan->usesJson() && $field->type !== FieldType::Richtext,
                'sortable'   => !$plan->usesJson() && !in_array($plan->column->type, ['text', 'binary'], true),
            ];

            if ($field->endpoint !== null) {
                $fields[$field->column]['endpoint'] = $field->endpoint;
            }

            if ($plan->options !== []) {
                $fields[$field->column]['options'] = array_column($plan->options, 'label', 'value');
            } elseif ($field->type === FieldType::Select && $field->endpoint === null && $plan->column->enumValues) {
                $values = array_filter($plan->column->enumValues, static fn (string $value): bool => $value !== '');
                $fields[$field->column]['options'] = array_combine($values, $values);
            }

            if ($plan->column->type === 'decimal' && $plan->column->scale !== null && $plan->column->scale >= 0) {
                $fields[$field->column]['scale'] = $plan->column->scale;
            }
        }

        foreach (['__row_number', '_actions'] as $reserved) {
            if (isset($fields[$reserved])) {
                $key = $reserved . '_field';
                while (isset($fields[$key])) {
                    $key .= '_';
                }
                $fields[$reserved]['table_key'] = $key;
            }
        }

        return $fields;
    }

    /** @param array<array-key, mixed> $values */
    private function arrayLiteral(array $values, string $indent = '    '): string
    {
        if ($values === []) {
            return '[]';
        }

        $entryIndent = $indent . '    ';
        $lines = ['['];
        foreach ($values as $key => $value) {
            $literal = is_array($value) ? $this->arrayLiteral($value, $entryIndent) : var_export($value, true);
            $lines[] = $entryIndent . var_export($key, true) . ' => ' . $literal . ',';
        }
        $lines[] = $indent . ']';

        return implode("\n", $lines);
    }

    public function detailMembers(bool $dialog): string
    {
        $subject = '$' . ResourceNamer::parameterName($this->resource->identity->name);

        $model = '\\' . $this->resource->model->className;
        $query = $model . ($this->resource->model->softDeletes ? '::withTrashed()' : '::query()');
        $guard = $this->resource->policy->enforce ? "\n        \\Illuminate\\Support\\Facades\\Gate::authorize('view', {$subject});" : '';
        $members = "\n\n    #[\\Livewire\\Attributes\\Locked]\n    public int|string|null \$detailKey = null;";

        if ($dialog) {
            $members .= "\n\n    public function showDetail(int|string \$key): void\n    {\n        \$this->detailKey = \$key;\n    }";
            $members .= "\n\n    public function closeDetail(): void\n    {\n        \$this->detailKey = null;\n    }";
        }

        return $members . "\n\n    #[\\Livewire\\Attributes\\Computed]\n    public function details(): array\n    {\n        {$subject} = " . $query . '->findOrFail($this->detailKey);' . $guard . "\n\n        return self::displayDetails({$subject}, ResourceTable::FIELDS);\n    }";
    }

    /** @return array<string, list<string>> */
    public function sections(bool $index): array
    {
        $tag = 'x-' . config('sirius-ui.namespace.blade', 'sirius') . '::';
        if (!$index) {
            $route = $this->resource->identity->routes->namePrefix . 'index';

            return ['body' => [$this->detailContents(), "<{$tag}button wire:navigate as=\"a\" :href=\"route('$route')\" icon=\"heroicon-o-arrow-left\" class=\"mt-3\">{{ " . $this->message('back') . " }}</{$tag}button>"]];
        }

        $alias = Str::after($this->resource->identity->viewName, 'livewire.') . '.resource-table';
        $sections = ['body' => ["<livewire:$alias :loading=\"false\" />"]];

        if ($this->resource->model->softDeletes) {
            $sections['body'][] = <<<'BLADE'
<style>
    /* Trashed table rows */

    tr:has(> td > [data-crud-trashed]) > td:not(:last-child, :has(.sir-badge)) {
        color: var(--sir-color-danger);
    }
</style>
BLADE;
        }

        if ($this->resource->layout === Layout::Dialogs) {
            $attributes = BladeIndentation::apply(DialogRenderer::closeAttribute('closeDetail'), '    ');
            $details = $this->detailContents('            ');
            $sections['dialogs'][] = <<<BLADE
<{$tag}dialog id="{$this->dialogId()}" :header="ucwords({$this->message('details')})"
{$attributes}>
    <x-slot:body>
        @if (\$detailKey !== null)
{$details}
        @endif
    </x-slot:body>
</{$tag}dialog>
BLADE;
            $sections['alerts'][] = DialogRenderer::failureAlert($tag, $this->dialogId());
        }

        foreach (array_keys($this->mutations()) as $ability) {
            $sections['toasts'][] = "<{$tag}toast id=\"" . $this->feedbackId($ability) . '" variant="success" :title="' . $this->message('success') . '" :text="' . $this->message('completed.' . $ability) . '" />';
        }

        if ($this->mutations() !== []) {
            $sections['alerts'][] = "<{$tag}alert id=\"" . $this->feedbackId('table-bulk-failure') . '" variant="danger" :title="__(\'sirius-crud.failed\')" :text="__(\'The selection could not be changed.\')" :closable="true" />';
            $sections['alerts'][] = "<{$tag}alert id=\"" . $this->feedbackId('failure') . '" variant="danger" :title="' . $this->message('failed') . '" :text="' . $this->message('failure_message') . '" :closable="true" />';
        }

        return $sections;
    }

    public function rowActions(): string
    {
        $pages = $this->resource->layout === Layout::Pages;
        $prefix = $this->resource->identity->routes->namePrefix;
        $key = '{{ \Illuminate\Support\Js::from($record->getKey()) }}';
        $tag = 'x-' . config('sirius-ui.namespace.blade', 'sirius') . '::';
        $view = $pages
            ? $this->rowLink('view', 'eye', 'info', $prefix . 'show')
            : $this->dialogButton('view', 'eye', 'info', $this->dialogId(), '$wire.$parent.showDetail(' . $key . ')');
        $lines = [$this->whenAllowed('view', $view)];

        if ($this->resource->operations->includes(Operation::Update)) {
            $lines[] = $this->whenAllowed('update', $pages ? $this->rowLink('edit', 'pencil', 'warning', $prefix . 'edit') : $this->dialogButton('edit', 'pencil', 'warning', $this->feedbackId('form'), '$wire.$parent.openUpdate(' . $key . ')'), false);
        }

        foreach (array_keys($this->mutations()) as $ability) {
            $icon = match ($ability) {
                'forceDelete' => 'x-circle',
                'restore'     => 'arrow-uturn-left',
                default       => 'trash',
            };

            $variant = match ($ability) {
                'restore' => 'success',
                default   => 'danger',
            };

            $method = $ability . '(' . $key . ')';
            $id = $this->feedbackId($ability . '-confirm') . '-{{ bin2hex((string) $record->getKey()) }}';
            $markup = $this->rowButton($ability, $icon, $variant, 'data-sir-dialog-open="' . $id . '"');
            $markup .= "\n    <" . $tag . 'alert id="' . $id . '" variant="warning" icon="heroicon-o-exclamation-triangle" :title="' . $this->message('confirm.' . $ability) . '" :text="' . $this->message('warning.' . $ability) . '">';
            $markup .= "\n        <x-slot:footer>\n            <" . $tag . 'button icon="heroicon-o-x-mark" data-sir-dialog-close>{{ ' . $this->message('cancel') . ' }}</' . $tag . 'button>';
            $label = $this->message($ability);
            $markup .= <<<BLADE

            <form wire:submit="{$method}">
                <{$tag}button type="submit" variant="{$variant}" icon="heroicon-o-{$icon}" wire:loading.class="sir-button--loading" wire:target="{$method}">
                    {{ {$label} }}
                </{$tag}button>
            </form>
        </x-slot:footer>
    </{$tag}alert>
BLADE;

            $lines[] = $this->whenAllowed($ability, $markup, $ability !== 'delete');
        }

        $marker = $this->resource->model->softDeletes ? ' @if ($record->trashed()) data-crud-trashed @endif' : '';

        return '<div class="sir-table-actions" style="justify-content: center"' . $marker . '>' . "\n"
            . BladeIndentation::apply(implode("\n", $lines), '    ') . "\n</div>";
    }

    private function feedbackId(string $suffix): string
    {
        return Str::slug(str_replace('\\', '-', $this->resource->identity->name)) . '-' . $suffix;
    }

    private function detailContents(string $indentation = ''): string
    {
        return BladeIndentation::apply(<<<'BLADE'
@if ($this->details)
    <dl class="grid gap-3">
        @foreach ($this->details as $field)
            <div class="grid gap-1 border-s-2 ps-3">
                <dt class="text-sm font-semibold opacity-75">{{ $field['label'] }}</dt>
                <dd class="wrap-anywhere whitespace-pre-line">{{ $field['value'] }}</dd>
            </div>
        @endforeach
    </dl>
@else
    <p>{{ __('sirius-crud.empty_fields') }}</p>
@endif
BLADE, $indentation);
    }

    private function rowLink(string $label, string $icon, string $variant, string $route): string
    {
        $tag = 'x-' . config('sirius-ui.namespace.blade', 'sirius') . '::';

        return '    <' . $tag . 'tooltip :text="' . $this->message($label) . '"><' . $tag . 'button wire:navigate as="a" :href="route(' . var_export($route, true) . ', $record)" variant="' . $variant . '" size="sm" icon="heroicon-o-' . $icon . '" :aria-label="' . $this->message($label) . '" /></' . $tag . 'tooltip>';
    }

    private function dialogButton(string $label, string $icon, string $variant, string $id, string $action): string
    {
        $tag = 'x-' . config('sirius-ui.namespace.blade', 'sirius') . '::';
        $button = DialogRenderer::triggerButton($tag, $id, $action, $icon, 'sm', $variant, '', ':aria-label="' . $this->message($label) . '"');

        return '<' . $tag . 'tooltip :text="' . $this->message($label) . '">' . "\n" . BladeIndentation::apply($button, '    ') . "\n</" . $tag . 'tooltip>';
    }

    private function rowButton(string $label, string $icon, string $variant, string $attributes): string
    {
        $tag = 'x-' . config('sirius-ui.namespace.blade', 'sirius') . '::';

        return '    <' . $tag . 'tooltip :text="' . $this->message($label) . '"><' . $tag . 'button size="sm" variant="' . $variant . '" icon="heroicon-o-' . $icon . '" :aria-label="' . $this->message($label) . '" ' . $attributes . ' /></' . $tag . 'tooltip>';
    }

    private function whenAllowed(string $ability, string $markup, ?bool $trashed = null): string
    {
        if ($this->resource->policy->enforce) {
            $markup = "@can('" . $ability . "', \$record)\n" . $markup . "\n@endcan";
        }

        if ($trashed !== null && $this->resource->model->softDeletes) {
            $markup = '@if (' . ($trashed ? '' : '!') . "\$record->trashed())\n" . $markup . "\n@endif";
        }

        return $markup . "\n";
    }

    /** @return array<string,string> */
    public function mutations(): array
    {
        $result = [];
        foreach ($this->resource->operations->selected as $operation) {
            if (in_array($operation, [Operation::Delete, Operation::Restore, Operation::PermanentDelete], true)) {
                $ability = Str::camel($operation->value);
                $result[$ability] = Str::studly($operation->value) . 'Action';
            }
        }

        return $result;
    }

    private function dialogId(): string
    {
        return Str::slug(str_replace('\\', '-', $this->resource->identity->name)) . '-read-detail';
    }
}
