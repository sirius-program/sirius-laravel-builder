<?php

declare(strict_types=1);

namespace Sirius\LaravelBuilder\Generators;

use Sirius\LaravelBuilder\Definitions\FieldPlan;
use Sirius\LaravelBuilder\Definitions\FieldType;
use Sirius\LaravelBuilder\Definitions\Operation;
use Sirius\LaravelBuilder\Definitions\ResourceDefinition;

final readonly class ActionRenderer
{
    public function __construct(private StubRenderer $stubs) {}

    public function render(ResourceDefinition $resource, Operation $operation, string $class): string
    {
        $model = '\\' . $resource->model->className;
        $create = $operation === Operation::Create;
        $write = $create || $operation === Operation::Update;
        $params = $create ? 'array $input' : 'int|string $key' . ($write ? ', array $input' : '');
        $capture = $create ? '$input' : '$key' . ($write ? ', $input' : '');
        $result = $write ? $model : 'void';
        $trashed = in_array($operation, [Operation::Restore, Operation::PermanentDelete], true);
        $ability = $operation === Operation::PermanentDelete ? 'forceDelete' : $operation->value;
        $lines = [$create ? '$record = $model;' : '$record = $model->' . ($trashed ? 'onlyTrashed()->' : '') . 'lockForUpdate()->findOrFail($key);'];
        $lines[] = '';

        if ($resource->policy->enforce) {
            $lines[] = '\Illuminate\Support\Facades\Gate::authorize(' . var_export($ability, true) . ', ' . ($create ? $model . '::class' : '$record') . ');';
            $lines[] = '';
        }

        if ($write) {
            array_push($lines, ...$this->write($resource, $operation));
        } else {
            $lines[] = '$record->' . $ability . '();';
        }

        $body = '$model = new ' . $model . ";\n\n        try {\n            ";
        $body .= ($write ? 'return ' : '') . '$model->getConnection()->transaction(static function () use ($model, ' . $capture . '): ' . $result . " {\n";
        $body .= '                ' . implode("\n                ", $lines) . "\n            });\n";
        $body .= '        } catch (\PDOException $exception) {' . "\n            throw new \\RuntimeException(" . var_export(ucfirst($ability) . ' operation failed.', true) . ", previous: \$exception);\n        }";

        return $this->stubs->render('action', ['namespace' => $resource->identity->actionNamespace, 'class' => $class, 'parameters' => $params, 'return_type' => $result, 'body' => $body]);
    }

    /** @return list<string> */
    private function write(ResourceDefinition $resource, Operation $operation): array
    {
        $validation = '\\' . ValidationRenderer::className($resource);
        $lines = [
            '$input = \Illuminate\Support\Facades\Validator::make(',
            '    $input,',
            '    ' . $validation . '::' . $operation->value . 'Rules($record, $input),',
            '    ' . $validation . '::messages(),',
            '    ' . $validation . '::attributes(),',
            ')->validate();',
            '',
            '$attributes = [',
        ];
        $optional = [];
        $passwords = [];
        foreach ($resource->fieldPlans as $plan) {
            if (!$plan->field->writable) {
                continue;
            }
            $key = var_export($plan->field->column, true);
            $value = $this->value($plan, $key);
            $rules = $plan->validation->rules($operation === Operation::Update);
            $required = in_array('required', $rules, true) && !in_array('sometimes', $rules, true) && !array_filter($rules, static fn (string $rule): bool => str_starts_with($rule, 'exclude'));
            if ($plan->field->type === FieldType::Password) {
                $passwords[] = $key;
                $required = $required && $operation === Operation::Create;
            }
            if ($required) {
                $lines[] = '    ' . $key . ' => ' . $value . ',';
            } else {
                $optional[] = 'if (array_key_exists(' . $key . ', $input)) {';
                $optional[] = '    $attributes[' . $key . '] = ' . $value . ';';
                $optional[] = '}';
                $optional[] = '';
            }
        }
        $lines[] = '];';
        $lines[] = '';
        array_push($lines, ...$optional);

        if ($operation === Operation::Create) {
            $lines[] = '$record = $model->newQuery()->create($attributes);';
        } else {
            $lines[] = '$record->update($attributes);';
        }
        $lines[] = '';

        foreach ($passwords as $key) {
            $lines[] = '$record->makeHidden(' . $key . ');';
            $lines[] = 'if (isset($input[' . $key . '])) {';
            $lines[] = '    \Sirius\LaravelBuilder\Support\WriteValue::verifyPassword($record, ' . $key . ', $input[' . $key . ']);';
            $lines[] = '}';
            $lines[] = '';
        }
        $lines[] = 'return $record;';

        return $lines;
    }

    private function value(FieldPlan $plan, string $key): string
    {
        $input = '$input[' . $key . ']';
        $value = match (true) {
            $plan->field->type === FieldType::Password                                                  => '\Sirius\LaravelBuilder\Support\WriteValue::password($record, ' . $key . ', ' . $input . ')',
            $plan->field->type === FieldType::Richtext                                                  => '\Sirius\LaravelBuilder\Support\RichText::clean(' . $input . ')',
            $plan->field->type === FieldType::Boolean                                                   => '(bool) ' . $input,
            $plan->usesJson() && in_array($plan->cast, ['array', 'collection', 'object', 'json'], true) => 'json_decode(' . $input . ', flags: JSON_THROW_ON_ERROR)',
            $plan->usesJson()                                                                           => $input,
            default                                                                                     => str_replace('$value', $input, (new ValidationRenderer)->canonical($plan) ?? '$value'),
        };

        return $value !== $input && $plan->column->nullable ? $input . ' === null ? null : ' . $value : $value;
    }
}
