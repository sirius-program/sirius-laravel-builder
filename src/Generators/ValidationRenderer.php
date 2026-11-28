<?php

declare(strict_types=1);

namespace Sirius\LaravelBuilder\Generators;

use Illuminate\Support\Str;
use Sirius\LaravelBuilder\Definitions\FieldPlan;
use Sirius\LaravelBuilder\Definitions\FieldType;
use Sirius\LaravelBuilder\Definitions\Operation;
use Sirius\LaravelBuilder\Definitions\ResourceDefinition;

final class ValidationRenderer
{
    public static function className(ResourceDefinition $resource): string
    {
        $suffix = '\\Actions\\' . $resource->identity->name;

        return substr($resource->identity->actionNamespace, 0, -strlen($suffix)) . '\\Validation\\' . $resource->identity->name . 'Validation';
    }

    public function render(ResourceDefinition $resource, StubRenderer $stubs): string
    {
        $methods = [];
        $labels = [];
        foreach ([Operation::Create, Operation::Update] as $operation) {
            if (!$resource->operations->includes($operation)) {
                continue;
            }

            $update = $operation === Operation::Update;
            $entries = [];
            foreach ($resource->fieldPlans as $plan) {
                $field = $plan->field;
                $key = var_export($field->column, true);
                $labels[$field->column] = $field->label;
                $rules = $plan->field->writable ? $plan->validation->rules($update) : ['prohibited'];

                if ($field->writable && $field->type === FieldType::Password) {
                    $rules[] = 'confirmed';
                    $labels[$field->column . '_confirmation'] = $plan->confirmation->label ?? 'Confirm ' . $field->label;
                }

                if ($field->writable) {
                    if ($field->type === FieldType::Number && $plan->column->type === 'string') {
                        $rules[] = 'regex:/^-?[0-9]+(?:\.[0-9]+)?$/D';
                    } elseif ($field->type === FieldType::Boolean) {
                        $rules[] = 'boolean';
                    }
                }

                $expressions = [];
                foreach (array_unique($rules) as $rule) {
                    $expressions[] = $this->rule($rule);
                }

                if ($field->writable && $field->type === FieldType::Phone) {
                    $expressions[] = 'new \Sirius\Ui\Rules\PhoneNumber()';
                }
                foreach ($plan->validation->constraints as $constraint) {
                    if ($constraint->kind === 'in') {
                        $expressions[] = 'Rule::in([' . implode(', ', array_map(static fn (string $option): string => var_export($option, true), $constraint->values)) . '])';
                    } else {
                        $statement = 'Rule::' . $constraint->kind . '($record->getConnection()->getName() . ' . var_export('.' . $constraint->table, true) . ', ' . var_export($constraint->column, true) . ')';
                        $expressions[] = $update && $constraint->kind === 'unique' ? $statement . '->ignore($record)' : $statement;
                    }
                }

                if ($field->writable && ($check = $this->canonical($plan)) !== null) {
                    $expressions[] = '\Sirius\LaravelBuilder\Support\WriteValue::check(static fn ($value) => ' . $check . ')';
                }

                $list = '[' . implode(', ', $expressions) . ']';
                if ($update && $field->type === FieldType::Password && $field->writable) {
                    $list = "in_array(\$input[$key] ?? null, ['', null], true) ? ['exclude'] : " . $list;
                }

                $entries[] = '            $prefix . ' . $key . ' => ' . $list . ',';

            }
            $methods[] = '    public static function ' . $operation->value . 'Rules(\\' . $resource->model->className . ' $record, array $input, string $prefix = ' . "''" . "): array\n    {\n        return [\n" . implode("\n", $entries) . "\n        ];\n    }";
        }

        $methods[] = "    public static function messages(string \$prefix = ''): array\n    {\n        return []; // Will use Laravel translation strings.\n    }";
        $lines = [];
        foreach ($labels as $key => $value) {
            $lines[] = '            $prefix . ' . var_export($key, true) . ' => ' . var_export($value, true) . ',';
        }
        $methods[] = "    public static function attributes(string \$prefix = ''): array\n    {\n        return [\n" . implode("\n", $lines) . "\n        ];\n    }";

        $qualified = self::className($resource);

        return $stubs->render('validation', ['namespace' => Str::beforeLast($qualified, '\\'), 'class' => class_basename($qualified), 'methods' => implode("\n\n", $methods)]);
    }

    private function rule(string $rule): string
    {
        [$name, $parameters] = array_pad(explode(':', $rule, 2), 2, null);
        if ($parameters === null) {
            return var_export($rule, true);
        }

        $all = ['required_with', 'required_with_all', 'required_without', 'required_without_all', 'prohibits', 'missing_with', 'missing_with_all', 'present_with', 'present_with_all'];
        $first = ['same', 'different', 'confirmed', 'required_if', 'required_unless', 'exclude_if', 'exclude_unless', 'exclude_with', 'exclude_without', 'prohibited_if', 'prohibited_unless', 'accepted_if', 'declined_if', 'gt', 'gte', 'lt', 'lte', 'required_if_accepted', 'required_if_declined', 'missing_if', 'missing_unless', 'present_if', 'present_unless', 'prohibited_if_accepted', 'prohibited_if_declined'];
        if (!in_array($name, [...$all, ...$first], true)) {
            return var_export($rule, true);
        }

        $fields = explode(',', $parameters);
        $parts = [var_export($name . ':', true)];
        foreach ($fields as $index => $field) {
            if ($index === 0 || in_array($name, $all, true)) {
                $parts[] = '$prefix';
            }
            $parts[] = var_export($field . ($index === array_key_last($fields) ? '' : ','), true);
        }

        return implode(' . ', $parts);
    }

    public function canonical(FieldPlan $plan): ?string
    {
        $col = $plan->column;
        if ($plan->field->type === FieldType::Boolean) {
            return null;
        }

        if (in_array($col->type, ['integer', 'decimal'], true)) {
            $args = [$col->type, $col->nativeType, $col->unsigned, $col->precision, $col->scale, $plan->driver];

            return '\Sirius\LaravelBuilder\Inference\NumberNormalizer::number($value, ' . implode(', ', array_map(static fn (bool|int|string|null $v): string => var_export($v, true), $args)) . ')';
        }

        if ($plan->usesJson()) {
            return '\Sirius\LaravelBuilder\Inference\ValueNormalizer::json($value, ' . var_export($plan->cast, true) . ', ' . var_export($col->nullable, true) . ')';
        }

        if ($col->type === 'float') {
            return '\Sirius\LaravelBuilder\Inference\ValueNormalizer::floating($value, ' . var_export($plan->cast, true) . ')';
        }

        $format = match ($plan->field->type) {
            FieldType::Date => 'Y-m-d', FieldType::Datetime => 'Y-m-d H:i:s', FieldType::Time => 'H:i', default => null,
        };

        return $format === null ? null : '\Sirius\LaravelBuilder\Inference\ValueNormalizer::temporal($value, ' . var_export($format, true) . ", config('app.timezone'))";
    }
}
