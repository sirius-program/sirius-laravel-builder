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

        $members = ["\n    public function mount(?string \$id = null, ?string \$recordLabel = null): void\n    {\n        parent::mount(\$id, \$recordLabel ?? " . var_export($this->resourceLabel(true), true) . ");\n    }"];
        if ($this->resource->model->softDeletes) {
            $query = "(\$this->filters['trash'] ?? '') === 'trashed' ? " . $model . '::onlyTrashed() : ' . $query;
            $members[] = <<<'PHP'

    protected function filters(): array
    {
        return [new \Sirius\Ui\Table\Filter('trash', __('sirius-crud.trash'), static function (Builder $query): void {
            $query->whereNotNull($query->getModel()->getQualifiedDeletedAtColumn());
        }, type: 'select', options: ['trashed' => __('sirius-crud.trashed')])];
    }
PHP;
        }

        foreach ($this->mutations() as $ability => $action) {
            $class = '\\' . $this->resource->identity->actionNamespace . '\\' . $action;
            $success = var_export($this->feedbackId($ability), true);
            $failure = var_export($this->feedbackId('failure'), true);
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

            if ($plan->options !== []) {
                $fields[$field->column]['options'] = array_column($plan->options, 'label', 'value');
            }

            if ($plan->column->type === 'decimal' && $plan->column->scale !== null && $plan->column->scale >= 0) {
                $fields[$field->column]['scale'] = $plan->column->scale;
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
            $members .= "\n\n    public function showDetail(int|string \$key): void\n    {\n        \$this->detailKey = \$key;\n        \$this->dispatch('dialog:show', id: " . var_export($this->dialogId(), true) . ");\n    }";
            $members .= "\n\n    public function closeDetail(): void\n    {\n        \$this->detailKey = null;\n    }";
        }

        return $members . "\n\n    #[\\Livewire\\Attributes\\Computed]\n    public function details(): array\n    {\n        {$subject} = " . $query . '->findOrFail($this->detailKey);' . $guard . "\n\n        return self::displayDetails({$subject}, ResourceTable::FIELDS);\n    }";
    }

    public function content(bool $index): string
    {
        if (!$index) {
            return $this->detailContents(indentation: '        ');
        }

        $alias = Str::after($this->resource->identity->viewName, 'livewire.') . '.resource-table';
        $content = '        <livewire:' . $alias . ' :loading="false" />';

        if ($this->resource->layout === Layout::Dialogs) {
            $tag = 'x-' . config('sirius-ui.namespace.blade', 'sirius') . '::dialog';
            $content .= "\n        <" . $tag . ' id="' . $this->dialogId() . '" :header="' . $this->message('details') . '" x-on:dialog:close="if ($event.target === $el && $wire.detailKey !== null) $wire.closeDetail()">' . "\n            <x-slot:body>\n                @if (\$detailKey !== null)\n" . $this->detailContents(indentation: '                   ') . "\n                @endif\n            </x-slot:body>\n        </" . $tag . '>';
        }

        $tag = 'x-' . config('sirius-ui.namespace.blade', 'sirius') . '::';
        foreach (array_keys($this->mutations()) as $ability) {
            $content .= "\n        <" . $tag . 'toast id="' . $this->feedbackId($ability) . '" variant="success" :title="' . $this->message('success') . '" :text="' . $this->message('completed.' . $ability) . '" />';
        }

        if ($this->mutations() !== []) {
            $content .= "\n        <" . $tag . 'alert id="' . $this->feedbackId('failure') . '" variant="danger" :title="' . $this->message('failed') . '" :text="' . $this->message('failure_message') . '" :closable="true" />';
        }

        return $content;
    }

    public function rowActions(): string
    {
        $pages = $this->resource->layout === Layout::Pages;
        $prefix = $this->resource->identity->routes->namePrefix;
        $key = '{{ \Illuminate\Support\Js::from($record->getKey()) }}';
        $tag = 'x-' . config('sirius-ui.namespace.blade', 'sirius') . '::';
        $view = $pages
            ? $this->rowLink('view', 'eye', $prefix . 'show')
            : $this->rowButton('view', 'eye', 'wire:click="$parent.showDetail(' . $key . ')"');
        $lines = [$this->whenAllowed('view', $view)];

        if ($pages && $this->resource->operations->includes(Operation::Update)) {
            $lines[] = $this->whenAllowed('update', $this->rowLink('edit', 'pencil', $prefix . 'edit'), false);
        }

        foreach (array_keys($this->mutations()) as $ability) {
            $icon = match ($ability) {
                'forceDelete' => 'x-circle',
                'restore'     => 'arrow-uturn-left',
                default       => 'trash',
            };

            $click = 'wire:click="' . $ability . '(' . $key . ')"';
            if ($ability === 'restore') {
                $markup = $this->rowButton($ability, $icon, $click);
            } else {
                $id = $this->feedbackId($ability . '-confirm') . '-{{ bin2hex((string) $record->getKey()) }}';
                $markup = $this->rowButton($ability, $icon, 'data-sir-dialog-open="' . $id . '"');
                $markup .= "\n    <" . $tag . 'alert id="' . $id . '" variant="warning" :title="' . $this->message('confirm.' . $ability) . '" :text="' . $this->message('warning.' . $ability) . '">';
                $markup .= "\n        <x-slot:footer>\n            <" . $tag . 'button data-sir-dialog-close>{{ ' . $this->message('cancel') . ' }}</' . $tag . 'button>';
                $markup .= "\n            <" . $tag . 'button variant="danger" data-sir-dialog-close ' . $click . '>{{ ' . $this->message($ability) . ' }}</' . $tag . 'button>' . "\n        </x-slot:footer>\n    </" . $tag . 'alert>';
            }

            $lines[] = $this->whenAllowed($ability, $markup, $ability !== 'delete');
        }

        return implode("\n", $lines);
    }

    private function feedbackId(string $suffix): string
    {
        return Str::slug(str_replace('\\', '-', $this->resource->identity->name)) . '-' . $suffix;
    }

    private function detailContents(string $indentation = ''): string
    {
        $lines = $indentation . "<dl>\n";
        $lines .= $indentation . "    @forelse (\$this->details as \$field)\n";
        $lines .= $indentation . "        <dt>{{ \$field['label'] }}</dt>\n";
        $lines .= $indentation . "        <dd>{{ \$field['value'] }}</dd>\n";
        $lines .= $indentation . "    @empty\n";
        $lines .= $indentation . "        <dd>{{ __('sirius-crud.empty_fields') }}</dd>\n";
        $lines .= $indentation . "    @endforelse\n";
        $lines .= $indentation . '</dl>';

        return $lines;
    }

    private function rowLink(string $label, string $icon, string $route): string
    {
        $tag = 'x-' . config('sirius-ui.namespace.blade', 'sirius') . '::';

        return '    <' . $tag . 'tooltip :text="' . $this->message($label) . '"><' . $tag . 'link wire:navigate :href="route(' . var_export($route, true) . ', $record)" :aria-label="' . $this->message($label) . '"><' . $tag . 'icon name="heroicon-o-' . $icon . '" size="sm" /></' . $tag . 'link></' . $tag . 'tooltip>';
    }

    private function rowButton(string $label, string $icon, string $attributes): string
    {
        $tag = 'x-' . config('sirius-ui.namespace.blade', 'sirius') . '::';

        return '    <' . $tag . 'tooltip :text="' . $this->message($label) . '"><' . $tag . 'button size="sm" variant="ghost" icon="heroicon-o-' . $icon . '" :aria-label="' . $this->message($label) . '" ' . $attributes . ' /></' . $tag . 'tooltip>';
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
    private function mutations(): array
    {
        $result = [];
        foreach ($this->resource->operations->selected as $operation) {
            if (in_array($operation, [Operation::Delete, Operation::Restore, Operation::PermanentDelete], true)) {
                $ability = $operation === Operation::PermanentDelete ? 'forceDelete' : $operation->value;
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
