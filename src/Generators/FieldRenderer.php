<?php

declare(strict_types=1);

namespace Sirius\LaravelBuilder\Generators;

use InvalidArgumentException;
use Sirius\LaravelBuilder\Definitions\EnumDefinition;
use Sirius\LaravelBuilder\Definitions\FieldDefinition;
use Sirius\LaravelBuilder\Definitions\FieldPlan;
use Sirius\LaravelBuilder\Definitions\FieldType;

final readonly class FieldRenderer
{
    public function __construct(private StubRenderer $stubs = new StubRenderer) {}

    public function render(FieldPlan $plan, string $scope, string $property = 'form', string $indentation = '', bool $updating = false): string
    {
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*$/D', $scope) || !preg_match('/^[a-zA-Z_]\w*$/D', $property)) {
            throw new InvalidArgumentException('Use a stable HTML identifier and a Livewire property name.');
        }

        $required = $plan->field->writable && $plan->validation->isRequired($updating);
        $result = rtrim($this->control($plan, $plan->field, $scope, $property, $required), "\r\n");
        if ($plan->confirmation instanceof FieldDefinition) {
            $result .= "\n" . rtrim($this->control($plan, $plan->confirmation, $scope, $property, $required), "\r\n");
        }

        return BladeIndentation::apply($result, $indentation) . "\n";
    }

    private function control(FieldPlan $plan, FieldDefinition $field, string $scope, string $property, bool $required): string
    {
        if (!preg_match('/^[a-zA-Z_]\w*$/D', $field->column)) {
            throw new InvalidArgumentException('Column cannot be represented as a Livewire field: ' . $field->column);
        }

        $namespace = config('sirius-ui.namespace.blade', 'sirius');
        if (!is_string($namespace) || !preg_match('/^[a-z][a-z0-9-]*$/D', $namespace)) {
            throw new InvalidArgumentException('Invalid Sirius UI Blade namespace.');
        }

        $type = $field->type;
        $component = $field->control ?? match ($type) {
            FieldType::Text, FieldType::Email, FieldType::Password, FieldType::Url, FieldType::Number => 'input',
            FieldType::Boolean                                                                        => 'checkbox',
            FieldType::Time, FieldType::Date, FieldType::Datetime                                     => 'datetime-picker',
            default                                                                                   => $type->value,
        };

        $attributes = [];
        if ($required && $component !== 'radio') {
            $attributes[] = 'required';
        } elseif ($field === $plan->confirmation && $plan->field->writable) {
            $attributes[] = ':required="filled($' . $property . '[' . $this->literal($plan->field->column) . '] ?? null)"';
        }

        if ($component === 'input' || $component === 'datetime-picker') {
            if (in_array($type, [FieldType::Email, FieldType::Url], true)) {
                $attributes[] = 'type="text" inputmode="' . $type->value . '"';
            } else {
                $attributes[] = 'type="' . $type->value . '"';
            }
        }

        if ($type === FieldType::Number && in_array($plan->column->type, ['float', 'decimal'], true)) {
            $attributes[] = 'step="any"';
        }

        if ($type === FieldType::Password) {
            $attributes[] = 'autocomplete="new-password"';
        }

        if (!$plan->field->writable) {
            $attributes[] = ':disabled="true"';
        }

        if ($type === FieldType::Currency) {
            $precision = $plan->column->scale ?? ($plan->column->type === 'integer' ? 0 : 2);
            if ($precision < 0 || $precision > 20) {
                throw new InvalidArgumentException('Currency precision must be between 0 and 20.');
            }

            $attributes[] = ':precision="' . $precision . '"';
            $attributes[] = ':allow-negative="' . ($plan->column->unsigned ? 'false' : 'true') . '"';
        }

        if ($component === 'radio') {
            $options = $type === FieldType::Boolean ? [['value' => '1', 'label' => 'Yes'], ['value' => '0', 'label' => 'No']] : $plan->options;
            $choices = [];
            foreach ($options as $index => $option) {
                $choices[] = rtrim($this->stubs->render('field', [
                    'namespace'  => $namespace,
                    'component'  => 'radio',
                    'binding'    => $property . '.' . $field->column,
                    'id'         => $scope . '-' . $field->column . '-' . $index,
                    'label'      => $this->literal($option['label']),
                    'attributes' => implode(' ', [...$attributes, 'name="' . $scope . '-' . $field->column . '"', ':value="' . $this->literal($option['value']) . '"']),
                ]), "\r\n");
            }

            $group = 'x-' . $namespace . '::field';

            return '<' . $group . ' :group="true"' . ($required ? ' required' : '') . ' id="' . $scope . '-' . $field->column . '" :label="' . $this->literal($field->label) . '" error-key="' . $property . '.' . $field->column . '">' . "\n" . BladeIndentation::apply(implode("\n", $choices), '    ') . "\n</" . $group . '>';
        }

        if ($type === FieldType::Select && $field->enum instanceof EnumDefinition) {
            $records = [];
            foreach ($plan->options as $option) {
                $records[] = "['value' => " . $this->literal($option['value']) . ", 'label' => __(" . $this->literal($option['label']) . ')]';
            }
            $attributes[] = ':options="[' . implode(', ', $records) . ']"';
        } elseif ($field->endpoint !== null) {
            $attributes[] = ':search-url="' . $this->literal($field->endpoint) . '"';
        }

        return $this->stubs->render('field', [
            'namespace'  => $namespace,
            'component'  => $component,
            'binding'    => $property . '.' . $field->column,
            'id'         => $scope . '-' . $field->column,
            'label'      => $this->literal($field->label),
            'attributes' => implode(' ', $attributes),
        ]);
    }

    private function literal(string $value): string
    {
        // Dynamic Blade attributes pass through both the Blade and PHP parsers.
        return preg_match('~^[\pL\pN /_.:-]*$~uD', $value) ? var_export($value, true) : "base64_decode('" . base64_encode($value) . "')";
    }
}
