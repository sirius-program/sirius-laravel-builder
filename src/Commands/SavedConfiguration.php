<?php

declare(strict_types=1);

namespace Sirius\LaravelBuilder\Commands;

use InvalidArgumentException;
use JsonException;
use Sirius\LaravelBuilder\Definitions\FieldDefinition;
use Sirius\LaravelBuilder\Definitions\FieldPlan;
use Sirius\LaravelBuilder\Definitions\FieldType;
use Sirius\LaravelBuilder\Definitions\Layout;
use Sirius\LaravelBuilder\Definitions\ModelDefinition;
use Sirius\LaravelBuilder\Definitions\Operation;
use Sirius\LaravelBuilder\Definitions\OperationSelection;
use Sirius\LaravelBuilder\Definitions\PolicyDefinition;
use Sirius\LaravelBuilder\Definitions\ResourceDefinition;
use Sirius\LaravelBuilder\Definitions\RouteDefinition;
use Sirius\LaravelBuilder\Definitions\TableDefinition;
use Sirius\LaravelBuilder\Discovery\EnumCaseDiscovery;
use Sirius\LaravelBuilder\Discovery\EnumDiscovery;
use Sirius\LaravelBuilder\Generators\ArtifactManifest;
use Sirius\LaravelBuilder\Inference\EnumOptions;
use Sirius\LaravelBuilder\Inference\FieldPlanner;
use Sirius\LaravelBuilder\Inference\RuleParser;
use Sirius\LaravelBuilder\Support\SelectedModel;
use stdClass;

final readonly class SavedConfiguration
{
    public string $model;

    public string $resource;

    public string $table;

    public ?string $breadcrumb;

    private function __construct(private stdClass $data)
    {
        $this->model = $data->model;
        $this->resource = $data->resource;
        $this->table = $data->table;
        $this->breadcrumb = $data->breadcrumb;
    }

    public static function load(string $path): self
    {
        if (!str_ends_with($path, '.json')) {
            throw new InvalidArgumentException('Use a project-relative .json import path.');
        }

        $json = (new ArtifactManifest(base_path()))->read($path) ?? throw new InvalidArgumentException('Missing configuration file: ' . $path);
        try {
            $data = json_decode($json, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Invalid JSON configuration: ' . $e->getMessage(), previous: $e);
        }

        if (($data->version ?? null) !== 1) {
            throw new InvalidArgumentException('Missing or unsupported configuration version. Expected version 1.');
        }

        $schema = json_decode((string) file_get_contents(__DIR__ . '/../../resources/crud-v1.schema.json'), false, 32, JSON_THROW_ON_ERROR);
        self::checkShape($data, $schema, 'configuration');

        return new self($data);
    }

    // Validate the v1 structure here. The same domain classes as the wizard validate each decision.
    private static function checkShape(mixed $value, stdClass $schema, string $path): void
    {
        $type = match (get_debug_type($value)) {
            'stdClass' => 'object',
            'bool'     => 'boolean',
            'int'      => 'integer',
            default    => get_debug_type($value),
        };

        if (!in_array($type, (array) $schema->type, true)) {
            throw new InvalidArgumentException("Invalid $path. Expected " . implode(' or ', (array) $schema->type) . '.');
        }

        if (is_array($value)) {
            foreach ($value as $index => $item) {
                self::checkShape($item, $schema->items, "$path.$index");
            }
        } elseif ($value instanceof stdClass) {
            if (array_diff_key((array) $value, (array) $schema->properties)) {
                throw new InvalidArgumentException("Unknown key in $path.");
            }

            foreach ($schema->required as $name) {
                if (!property_exists($value, $name)) {
                    throw new InvalidArgumentException("Missing $path.$name.");
                }

                self::checkShape($value->{$name}, $schema->properties->{$name}, "$path.$name");
            }
        }
    }

    public static function encode(ResourceDefinition $resource, TableDefinition $table, SelectedModel $model, bool $scaffold, bool $browser): string
    {
        $routes = $resource->identity->routes;
        $fields = [];
        foreach ($resource->fieldPlans as $plan) {
            $field = $plan->field;
            if (strpbrk($field->endpoint ?? '', '?#') !== false) {
                throw new InvalidArgumentException('Remove endpoint query strings and fragments before exporting. Never save tokens in a configuration.');
            }
            $fields[] = [
                'column'       => $field->column, 'label' => $field->label, 'type' => $field->type->value,
                'endpoint'     => $field->endpoint, 'enum' => $field->enum?->className, 'control' => $field->control,
                'confirmation' => $plan->confirmation?->label,
                'shared'       => implode('|', $plan->validation->shared),
                'create'       => implode('|', $plan->validation->create),
                'update'       => implode('|', $plan->validation->update),
            ];
        }

        return json_encode([
            'version' => 1, 'model' => $resource->model->className, 'resource' => $resource->identity->name,
            'table'   => $table->table, 'schema' => self::fingerprint($resource->model, $model, $table),
            'fields'  => $fields, 'operations' => array_column($resource->operations->selected, 'value'),
            'layout'  => $resource->layout->value,
            'routes'  => ['url' => $routes->urlPrefix, 'name' => $routes->namePrefix, 'auth' => in_array('auth', $routes->middleware, true)],
            'policy'  => ['enforce' => $resource->policy->enforce, 'class' => $resource->policy->className, 'scaffold' => $scaffold],
            'browser' => $browser, 'breadcrumb' => $resource->breadcrumbTarget,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    private static function fingerprint(ModelDefinition $definition, SelectedModel $model, TableDefinition $table): string
    {
        $columns = [];
        foreach ($table->columns as $column) {
            $columns[] = [$column, $model->cast($column->name), $model->isFillable($column->name)];
        }

        return hash('sha256', serialize([
            $definition->className, $definition->softDeletes, $model->routeKey(),
            $table->driver, $table->key, $columns, $table->indexes, $table->foreignKeys,
            config('sirius-builder.tests.namespace'), config('sirius-builder.routes.middleware'), config('sirius-builder.paths.routes'),
        ]));
    }

    public function verify(ModelDefinition $definition, SelectedModel $model, TableDefinition $table): void
    {
        if ($definition->className !== $this->model || $this->data->schema !== self::fingerprint($definition, $model, $table)) {
            throw new InvalidArgumentException('Schema drift detected. Review the current model, table and Builder settings, then export again.');
        }
    }

    /** @return array{array<string,FieldPlan>,list<string>} */
    public function fields(TableDefinition $table, SelectedModel $model): array
    {
        $columns = array_column($table->columns, null, 'name');
        $fields = $guarded = [];
        $enums = null;
        foreach ($this->data->fields as $item) {
            $column = $columns[$item->column] ?? throw new InvalidArgumentException('Unknown field column: ' . $item->column);
            if (isset($fields[$column->name]) || trim($item->label) === '') {
                throw new InvalidArgumentException('Duplicate field or missing label: ' . $column->name);
            }

            $type = FieldType::tryFrom($item->type) ?? throw new InvalidArgumentException('Unknown field type for ' . $column->name);
            $enum = null;
            $options = [];
            if ($item->enum !== null) {
                if ($column->type !== 'enum') {
                    throw new InvalidArgumentException('Only enum columns can use an enum mapping: ' . $column->name);
                }
                $enums ??= array_column(app(EnumDiscovery::class)->discover(base_path(config('sirius-builder.paths.enums'))), null, 'className');
                $enum = $enums[$item->enum] ?? throw new InvalidArgumentException('Unknown enum for ' . $column->name);
                $options = (new EnumOptions)->map((new EnumCaseDiscovery)->discover($enum), $column);
            }
            if (($type === FieldType::Password && $item->confirmation === null) || (FieldDefinition::controlChoices($type, $enum) !== [] && $item->control === null)) {
                throw new InvalidArgumentException('Missing confirmation label or input control for ' . $column->name);
            }
            $plan = (new FieldPlanner)->plan($table, $column, $type, $item->label, $item->endpoint, $enum, $options, $model->cast($column->name), $item->confirmation, $item->control);
            $fields[$column->name] = $plan->withValidation((new RuleParser)->edit($plan->validation, $item->shared, $item->create, $item->update));
            if (!$model->isFillable($column->name)) {
                $guarded[] = $column->name;
            }
        }

        return [$fields, $guarded];
    }

    /** @return array{OperationSelection,Layout,RouteDefinition,PolicyDefinition,bool,bool} */
    public function settings(ModelDefinition $definition, SelectedModel $model): array
    {
        $operations = [];
        foreach ($this->data->operations as $name) {
            if (!is_string($name) || !Operation::tryFrom($name) || isset($operations[$name])) {
                throw new InvalidArgumentException('Unknown or duplicate write operation.');
            }
            $operations[$name] = Operation::from($name);
        }

        $routes = $this->data->routes;
        if (!preg_match('~^/(?:[\w-]+/)*[\w-]+$~D', $routes->url) || !preg_match('/^[\w-]+(?:\.[\w-]+)*\.$/D', $routes->name)) {
            throw new InvalidArgumentException('Invalid resource URL or route name prefix. Use a static path and a name ending in a dot.');
        }

        $policy = $this->data->policy;
        $current = $model->policy();
        $scaffold = $policy->scaffold;
        if ($scaffold && (!$policy->enforce || $policy->class !== null)) {
            throw new InvalidArgumentException('Only scaffold a missing, enforced policy.');
        }
        if ($scaffold && $current === 'App\\Policies\\' . $definition->relativeName . 'Policy') {
            $scaffold = false;
        } elseif ($policy->enforce && $current !== $policy->class) {
            throw new InvalidArgumentException('Model policy changed or missing. Review the policy and export again.');
        }

        return [
            new OperationSelection($definition->softDeletes, array_values($operations)),
            Layout::tryFrom($this->data->layout) ?? throw new InvalidArgumentException('Unknown layout. Choose pages or dialogs.'),
            new RouteDefinition($routes->url, $routes->name, self::middleware($routes->auth)),
            new PolicyDefinition($policy->enforce, $current), $scaffold, $this->data->browser,
        ];
    }

    /** @return list<string> */
    public static function middleware(bool $auth): array
    {
        $middleware = config('sirius-builder.routes.middleware', ['auth']);

        return array_values($auth ? array_unique([...$middleware, 'auth']) : array_filter($middleware, fn (string $item): bool => $item !== 'auth' && !str_starts_with($item, 'auth:')));
    }
}
