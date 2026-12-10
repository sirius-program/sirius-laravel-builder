<?php

declare(strict_types=1);

namespace Sirius\LaravelBuilder\Generators;

use Sirius\LaravelBuilder\Definitions\FieldPlan;
use Sirius\LaravelBuilder\Definitions\FieldType;
use Sirius\LaravelBuilder\Definitions\Operation;
use Sirius\LaravelBuilder\Definitions\ResourceDefinition;
use Sirius\LaravelBuilder\Support\ResourceNamer;

final readonly class ActionRenderer
{
    public function __construct(private StubRenderer $stubs) {}

    public function render(ResourceDefinition $resource, Operation $operation, string $class): string
    {
        $model = '\\' . $resource->model->className;
        $parameterName = ResourceNamer::parameterName($resource->identity->name);
        $subject = '$' . $parameterName;

        $create = $operation === Operation::Create;
        $write = $create || $operation === Operation::Update;
        $params = $create ? 'array $input' : 'int|string $key' . ($write ? ', array $input' : '');
        $capture = $create ? '$input' : '$key' . ($write ? ', $input' : '');
        $result = $write ? $model : 'void';
        $trashed = in_array($operation, [Operation::Restore, Operation::PermanentDelete], true);
        $ability = $operation === Operation::PermanentDelete ? 'forceDelete' : $operation->value;
        $lines = [];

        if ($write) {
            $lines[] = $subject . ($create ? ' = $model;' : ' = $model->lockForUpdate()->findOrFail($key);');
            $lines[] = '';
        }

        if ($resource->policy->enforce) {
            $lines[] = '\Illuminate\Support\Facades\Gate::authorize(' . var_export($ability, true) . ', ' . ($create ? $model . '::class' : $subject) . ');';
            $lines[] = '';
        }

        if ($write) {
            array_push($lines, ...$this->write($resource, $operation));
        } else {
            $lines[] = 'if (!' . $subject . '->' . $ability . '()) {';
            $lines[] = "    throw new \\RuntimeException(__('sirius-crud.failed'));";
            $lines[] = '}';

            $params = 'int|string|array $key';
            $scope = $trashed ? '$model->newQuery()->onlyTrashed()' : '$model->newQuery()';
            $mutation = BladeIndentation::apply(implode("\n", $lines), '    ');
            $lines = [
                '$rows = $this->resolveModels(' . $scope . ', $key);',
                '',
                'foreach ($rows as ' . $subject . ') {',
                $mutation,
                '}',
            ];
        }

        $body = '$model = new ' . $model . ";\n\n        try {\n            ";
        $body .= ($write ? 'return ' : '') . '$model->getConnection()->transaction(' . ($write ? 'static ' : '') . 'function () use ($model, ' . $capture . '): ' . $result . " {\n";
        $body .= BladeIndentation::apply(implode("\n", $lines), '                ') . "\n            });\n";
        $body .= '        } catch (\PDOException $exception) {' . "\n            throw new \\RuntimeException(__('sirius-crud.failed_operate', ['operation' => strtolower(__('" . $ability . "')), 'subject' => __('" . $parameterName . "')]), previous: \$exception);\n        }";

        return $this->stubs->render('action', [
            'namespace'   => $resource->identity->actionNamespace,
            'class'       => $class,
            'traits'      => $write ? '' : "    use \\App\\Traits\\ResolvesActionModels;\n\n",
            'parameters'  => $params,
            'return_type' => $result,
            'body'        => $body,
        ]);
    }

    /** @return list<string> */
    private function write(ResourceDefinition $resource, Operation $operation): array
    {
        $subject = '$' . ResourceNamer::parameterName($resource->identity->name);

        $validation = '\\' . ValidationRenderer::className($resource);
        $lines = [
            '$input = \Illuminate\Support\Facades\Validator::make(',
            '    $input,',
            '    ' . $validation . '::' . $operation->value . 'Rules(' . $subject . ', $input),',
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
            $value = $this->value($plan, $key, $subject, $validation);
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
            $lines[] = $subject . ' = $model->newQuery()->create($attributes);';
            $lines[] = 'if (!' . $subject . '->wasRecentlyCreated) {';
        } else {
            $lines[] = 'if (!' . $subject . '->update($attributes)) {';
        }

        $lines[] = "    throw new \\RuntimeException(__('sirius-crud.failed'));";
        $lines[] = '}';
        $lines[] = '';

        foreach ($passwords as $key) {
            $lines[] = $subject . '->makeHidden(' . $key . ');';
            $lines[] = 'if (isset($input[' . $key . '])) {';
            $lines[] = '    ' . $validation . '::verifyPassword(' . $subject . ', ' . $key . ', $input[' . $key . ']);';
            $lines[] = '}';
            $lines[] = '';
        }

        $lines[] = 'return ' . $subject . ';';

        return $lines;
    }

    private function value(FieldPlan $plan, string $key, string $subject, string $validation): string
    {
        $input = '$input[' . $key . ']';
        $value = match (true) {
            $plan->field->type === FieldType::Password                                                  => $validation . '::password(' . $subject . ', ' . $key . ', ' . $input . ')',
            $plan->field->type === FieldType::Richtext                                                  => $validation . '::clean(' . $input . ')',
            $plan->field->type === FieldType::Boolean                                                   => '(bool) ' . $input,
            $plan->usesJson() && in_array($plan->cast, ['array', 'collection', 'object', 'json'], true) => 'json_decode(' . $input . ', flags: JSON_THROW_ON_ERROR)',
            $plan->usesJson()                                                                           => $input,
            ($conversion = (new ValidationRenderer)->normalizer($plan)) !== null                        => ValidationRenderer::callNormalizer($conversion, $validation, $input),
            default                                                                                     => $input,
        };

        return $value !== $input && $plan->column->nullable ? $input . ' === null ? null : ' . $value : $value;
    }
}
