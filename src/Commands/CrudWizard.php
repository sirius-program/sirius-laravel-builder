<?php

declare(strict_types=1);

namespace Sirius\LaravelBuilder\Commands;

use Diglactic\Breadcrumbs\Manager;
use Illuminate\Console\OutputStyle;
use Illuminate\Console\View\Components\Factory;
use InvalidArgumentException;
use Sirius\LaravelBuilder\Definitions\FieldDefinition;
use Sirius\LaravelBuilder\Definitions\FieldPlan;
use Sirius\LaravelBuilder\Definitions\Layout;
use Sirius\LaravelBuilder\Definitions\ModelDefinition;
use Sirius\LaravelBuilder\Definitions\Operation;
use Sirius\LaravelBuilder\Definitions\OperationSelection;
use Sirius\LaravelBuilder\Definitions\PolicyDefinition;
use Sirius\LaravelBuilder\Definitions\ResourceDefinition;
use Sirius\LaravelBuilder\Definitions\ResourceIdentity;
use Sirius\LaravelBuilder\Definitions\RouteDefinition;
use Sirius\LaravelBuilder\Discovery\BreadcrumbTargets;
use Sirius\LaravelBuilder\Discovery\ModelDiscovery;
use Sirius\LaravelBuilder\Generators\ArtifactManifest;
use Sirius\LaravelBuilder\Generators\ArtifactWriter;
use Sirius\LaravelBuilder\Generators\ResourceArtifacts;
use Sirius\LaravelBuilder\Support\ResourceNamer;
use Sirius\LaravelBuilder\Support\SelectedModel;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\search;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

final class CrudWizard
{
    /** @param list<string> $overwrites */
    public function run(OutputStyle $output, bool $dryRun = false, ?string $requestedModel = null, ?string $import = null, ?string $export = null, array $overwrites = [], bool $interactive = true): int
    {
        $fieldQuestions = new WizardFields(new Factory($output));
        $models = app(ModelDiscovery::class)->discover(base_path(config('sirius-builder.paths.models')));
        if (!$models) {
            throw new InvalidArgumentException(__('No Eloquent models found in the configured models directory.'));
        }

        $testNamespace = config('sirius-builder.tests.namespace', 'Crud');
        if (!is_string($testNamespace)) {
            throw new InvalidArgumentException(__('Configure sirius-builder.tests.namespace as a PHP namespace string.'));
        }
        $namer = new ResourceNamer($testNamespace);

        $byName = array_column($models, null, 'relativeName');
        $names = array_keys($byName);
        $saved = $import === null ? null : SavedConfiguration::load($import);
        $requestedModel = $saved->model ?? $requestedModel;
        $selected = null;

        if ($requestedModel !== null) {
            $requestedModel = trim($requestedModel);
            $byClass = array_column($models, null, 'className');
            $selected = $byName[$requestedModel] ?? $byClass[ltrim($requestedModel, '\\')] ?? null;

            if ($selected === null) {
                throw new InvalidArgumentException(__('Unknown model. Available models: :models', ['models' => implode(', ', $names)]));
            }
        }

        do {
            $name = $selected->relativeName ?? search(__('Select a model'), fn (?string $query): array => array_values(array_filter($names, fn (string $name): bool => stripos($name, $query ?? '') !== false)));
            $definition = $byName[$name];
            $model = new SelectedModel($definition);

            do {
                $resource = $saved->resource ?? text(
                    __('Resource name'),
                    default: $definition->relativeName,
                    required: true,
                    validate: static function (string $name) use ($definition, $model, $namer): ?string {
                        try {
                            $namer->identify($definition, $model->table(), $name);

                            return null;
                        } catch (InvalidArgumentException $e) {
                            return __($e->getMessage());
                        }
                    });

                $table = $model->inspect(
                    $saved->table ?? text(
                        __('Database table'),
                        default: $model->table(),
                        required: true,
                        validate: static fn (string $value): ?string => $value === $model->table() ? null : __('Use the table resolved by the selected model.')
                    )
                );

                $identity = $namer->identify($definition, $table->table, $resource);
                if ($saved instanceof SavedConfiguration) {
                    $saved->verify($definition, $model, $table);
                    [$fields, $guardedColumns] = $saved->fields($table, $model);
                    [$operations, $layout, $routes, $policy, $scaffold, $browser] = $saved->settings($definition, $model);
                    $breadcrumb = $this->breadcrumb($saved);
                } else {
                    [$fields, $guardedColumns] = $fieldQuestions->collect($table, $model, [], false);
                    [$operations, $layout, $routes, $policy, $scaffold, $browser, $breadcrumb] = $this->settings($definition, $identity, $model);
                }

                do {
                    $review = new ResourceDefinition(
                        model: $definition,
                        identity: new ResourceIdentity(
                            $resource,
                            $table->table,
                            $identity->livewireNamespace,
                            $identity->actionNamespace,
                            $identity->viewPath,
                            $identity->viewName,
                            $identity->testPath,
                            $routes
                        ),
                        operations: $operations,
                        layout: $layout,
                        policy: $policy,
                        fields: array_values(array_map(static fn (FieldPlan $plan): FieldDefinition => $plan->field, $fields)),
                        fieldPlans: array_values($fields),
                        breadcrumbTarget: str_ends_with($breadcrumb, '.php') ? $breadcrumb : null
                    );

                    $manifest = (new ResourceArtifacts)->plan($review, $model->routeKey(), $scaffold, $browser);
                    if ($export !== null) {
                        $manifest->addConfiguration($export, SavedConfiguration::encode($review, $table, $model, $scaffold, $browser));
                    }

                    (new WizardReview)->display($output, $review, $table, $manifest, $scaffold, $breadcrumb, $guardedColumns);
                    if ($saved instanceof SavedConfiguration) {
                        $next = !$interactive || $dryRun || confirm(__('Generate from this configuration?'), false) ? 'Generate' : 'Cancel';
                    } else {
                        $next = select(__('Next step'), ['Edit a section' => __('Edit a section'), 'Restart' => __('Restart'), 'Generate' => __('Generate'), 'Cancel' => __('Cancel')], default: 'Cancel');
                    }

                    if ($next === 'Cancel') {
                        return 0;
                    }

                    if ($next === 'Generate') {
                        return $this->generate($output, $manifest, $review, $scaffold, $overwrites, $dryRun, $interactive);
                    }

                    if ($next === 'Restart') {
                        break 2;
                    }

                    $section = select(__('Section to edit'), ['Resource' => __('Resource'), 'Fields' => __('Fields'), 'Operations and routes' => __('Operations and routes')]);
                    if ($section === 'Resource') {
                        break;
                    }

                    if ($section === 'Fields') {
                        [$fields, $guardedColumns] = $fieldQuestions->collect($table, $model, $fields, true);
                    } else {
                        [$operations, $layout, $routes, $policy, $scaffold, $browser, $breadcrumb] = $this->settings($definition, $identity, $model);
                    }
                } while (true);
            } while (true);
        } while (true);
    }

    /** @param list<string> $overwrites */
    private function generate(OutputStyle $output, ArtifactManifest $manifest, ResourceDefinition $resource, bool $scaffold, array $overwrites, bool $dryRun, bool $interactive): int
    {
        if ($resource->policy->enforce && !$resource->policy->className && !$scaffold) {
            throw new InvalidArgumentException(__('Generation blocked by missing policy.'));
        }

        if ($manifest->blockers) {
            throw new InvalidArgumentException(__('Resolve the conflicts in the review before generating.'));
        }

        $conflicts = $manifest->overwrites();
        if (array_diff($overwrites, $conflicts) || count(array_unique($overwrites)) !== count($overwrites)) {
            throw new InvalidArgumentException(__('Use --overwrite only once per exact conflicting path listed in the review.'));
        }

        if ($dryRun) {
            $output->writeln(__('Dry run complete. No files written.'));

            return 0;
        }

        $approved = $overwrites;
        foreach (array_diff($conflicts, $approved) as $target) {
            if (!$interactive) {
                throw new InvalidArgumentException(__('Review the conflict and explicitly approve --overwrite=:path.', ['path' => $target]));
            }
            if (!confirm(__('Overwrite :path?', ['path' => $target]), false)) {
                $output->writeln(__('Generation cancelled.'));

                return 0;
            }
            $approved[] = $target;
        }

        (new ArtifactWriter)->apply($manifest, $approved);
        $count = count(array_filter($manifest->files, static fn (array $file): bool => $file['before'] !== $file['after']));
        $output->writeln(__('Generation complete: :count files changed.', ['count' => $count]));
        $output->writeln(__('Run: :command', ['command' => 'php vendor/bin/pest ' . $resource->identity->testPath]));

        return 0;
    }

    /** @return array{OperationSelection,Layout,RouteDefinition,PolicyDefinition,bool,bool,string} */
    private function settings(ModelDefinition $definition, ResourceIdentity $identity, SelectedModel $model): array
    {
        $available = array_column(OperationSelection::available($definition->softDeletes), 'value');
        $layout = Layout::from(select(__('Resource layout'), array_column(Layout::cases(), 'value')));
        $operations = multiselect(__('Write operations'), $available, default: $available);
        $url = text(__('Resource URL'), default: '/' . trim(config('sirius-builder.routes.prefix') . $identity->routes->urlPrefix, '/'), required: true, validate: fn (string $s): ?string => preg_match('~^/(?:[\w-]+/)*[\w-]+$~D', $s) ? null : __('Use an absolute static path.'));
        $prefix = text(__('Route name prefix'), default: config('sirius-builder.routes.name_prefix') . $identity->routes->namePrefix, required: true, validate: fn (string $s): ?string => preg_match('/^[\w-]+(?:\.[\w-]+)*\.?$/D', $s) ? null : __('Use dot-separated route names.'));
        $middleware = SavedConfiguration::middleware(confirm(__('Require authentication?'), true));
        $enforce = confirm(__('Enforce model policy?'), true);
        $policy = $model->policy();
        $scaffold = $enforce && !$policy && confirm(__('Plan a deny-by-default policy?'), true);
        $browser = confirm(__('Include browser tests?'), false);

        return [
            new OperationSelection($definition->softDeletes, array_map(Operation::from(...), $operations)),
            $layout,
            new RouteDefinition($url, rtrim($prefix, '.') . '.', $middleware),
            new PolicyDefinition($enforce, $policy),
            $scaffold,
            $browser,
            $this->breadcrumb(),
        ];
    }

    private function breadcrumb(?SavedConfiguration $saved = null): string
    {
        $targets = $this->breadcrumbTargets();
        if ($saved instanceof SavedConfiguration) {
            if ($saved->breadcrumb === null && is_string($targets)) {
                return $targets;
            }
            if (is_array($targets) && in_array($saved->breadcrumb, $targets, true)) {
                return $saved->breadcrumb;
            }

            throw new InvalidArgumentException(__('Breadcrumb targets changed. Review and export the resource again.'));
        }

        return is_string($targets) ? $targets : (count($targets) > 1 ? select(__('Breadcrumb target'), $targets) : $targets[0]);
    }

    /** @return list<string>|string */
    private function breadcrumbTargets(): array|string
    {
        if (!app()->bound(Manager::class)) {
            return 'package unavailable';
        }

        $default = base_path('routes/breadcrumbs.php');
        $files = config('breadcrumbs.files', $default);
        if ($files === $default && !file_exists($default)) {
            return 'default file missing';
        }

        $targets = (new BreadcrumbTargets)->discover(base_path(), $files);

        return $targets ?: 'disabled';
    }
}
