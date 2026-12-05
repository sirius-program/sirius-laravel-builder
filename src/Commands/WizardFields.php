<?php

declare(strict_types=1);

namespace Sirius\LaravelBuilder\Commands;

use Illuminate\Console\View\Components\Factory;
use InvalidArgumentException;
use Sirius\LaravelBuilder\Definitions\FieldDefinition;
use Sirius\LaravelBuilder\Definitions\FieldPlan;
use Sirius\LaravelBuilder\Definitions\FieldType;
use Sirius\LaravelBuilder\Definitions\TableDefinition;
use Sirius\LaravelBuilder\Discovery\EnumCaseDiscovery;
use Sirius\LaravelBuilder\Discovery\EnumDiscovery;
use Sirius\LaravelBuilder\Inference\EnumOptions;
use Sirius\LaravelBuilder\Inference\FieldInference;
use Sirius\LaravelBuilder\Inference\FieldPlanner;
use Sirius\LaravelBuilder\Inference\RuleParser;
use Sirius\LaravelBuilder\Support\SelectedModel;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\search;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

final readonly class WizardFields
{
    public function __construct(private Factory $messages) {}

    /** @param array<string,FieldPlan> $previous
     * @return array{array<string, FieldPlan>, list<string>}
     */
    public function collect(TableDefinition $table, SelectedModel $model, array $previous, bool $editing): array
    {
        $fields = [];
        $guardedColumns = [];
        foreach ($table->columns as $column) {
            $old = $previous[$column->name] ?? null;
            $suggestion = (new FieldInference)->suggest($column);
            if ($suggestion->types === []) {
                $this->messages->warn(__('Unsupported column: :column', ['column' => $column->name]));

                continue;
            }

            $guarded = !$model->isFillable($column->name);
            $question = __($guarded ? 'Include :column? (Not mass assignable)' : 'Include :column?', ['column' => $column->name]);
            if (!confirm($question, $editing ? $old !== null : $suggestion->included)) {
                continue;
            }

            $label = text(__('Label for :column', ['column' => $column->name]), default: $old?->field->label ?? $suggestion->label, required: true);
            $choices = array_column($suggestion->types, 'value');

            $enums = [];
            if ($column->type === 'enum') {
                foreach (app(EnumDiscovery::class)->discover(base_path(config('sirius-builder.paths.enums'))) as $enum) {
                    $enums[$enum->className] = $enum;
                    $choices[] = $enum->className;
                }
            }

            $plan = null;
            do {
                try {
                    $default = $old?->field->enum->className ?? $old?->field->type->value;
                    $question = __('Field type for :column', ['column' => $column->name]);
                    $choice = count($enums) > 5
                        ? search($question, static fn (?string $query): array => array_values(array_filter($choices, static fn (string $choice): bool => stripos($choice, $query ?? '') !== false)))
                        : select($question, $choices, default: $default);
                    $enum = $enums[$choice] ?? null;
                    $type = $enum ? FieldType::Select : FieldType::from($choice);
                    $endpoint = $type === FieldType::Select && !$enum ? text(__('Options endpoint (optional)'), default: $old?->field->endpoint ?? '') : null;
                    $custom = $old?->confirmation?->label;
                    $confirmation = $type === FieldType::Password ? text(__('Password confirmation label'), default: $custom !== null && $custom !== 'Confirm ' . $old->field->label ? $custom : 'Confirm ' . $label, required: true) : null;
                    $options = $enum ? (new EnumOptions)->map((new EnumCaseDiscovery)->discover($enum), $column) : [];
                    $controls = FieldDefinition::controlChoices($type, $enum);
                    $previousControl = $old?->field->control;
                    $control = $controls === [] ? null : select(__('Input control for :column', ['column' => $column->name]), $controls, default: in_array($previousControl, $controls, true) ? $previousControl : $controls[0]);
                    $plan = (new FieldPlanner)->plan($table, $column, $type, $label, $endpoint, $enum, $options, $model->cast($column->name), $confirmation, $control);
                } catch (InvalidArgumentException $exception) {
                    $this->messages->warn(__($exception->getMessage()));
                    if (!confirm(__('Choose another mapping?'), true)) {
                        continue 2;
                    }
                }
            } while (!$plan instanceof FieldPlan);

            $baseline = $old && $old->field->type === $plan->field->type && $old->field->enum == $plan->field->enum ? $old->validation : $plan->validation;
            do {
                try {
                    $rules = [];
                    foreach (['shared', 'create', 'update'] as $group) {
                        $rules[] = text(__(':Group rules for :column', ['group' => __($group), 'column' => $column->name]), default: implode('|', $baseline->{$group}));
                    }
                    $fields[$column->name] = $plan->withValidation((new RuleParser)->edit($plan->validation, ...$rules));
                    if ($guarded) {
                        $guardedColumns[] = $column->name;
                    }

                    break;
                } catch (InvalidArgumentException $exception) {
                    $this->messages->warn(__($exception->getMessage()));
                }
            } while (true);
        }

        return [$fields, $guardedColumns];
    }
}
