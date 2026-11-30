<?php

declare(strict_types=1);

namespace Sirius\LaravelBuilder\Commands;

use Sirius\LaravelBuilder\Definitions\ResourceDefinition;
use Sirius\LaravelBuilder\Definitions\TableDefinition;
use Sirius\LaravelBuilder\Generators\ArtifactManifest;
use Sirius\LaravelBuilder\Inference\FieldPlanner;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

use function Termwind\parse;

final class WizardReview
{
    /** @param list<string> $guardedColumns */
    public function display(OutputInterface $output, ResourceDefinition $resource, TableDefinition $table, ArtifactManifest $manifest, bool $scaffold, string $breadcrumb, array $guardedColumns): void
    {
        $identity = $resource->identity;
        $output->writeln(parse('<b>' . e(__('Review resource')) . '</b>'));
        $this->heading($output, 'Resource');
        $this->items($output, [
            $identity->name . ' (' . $resource->model->className . ')',
            __('Connection / table:') . ' ' . $table->connection . ' / ' . $table->table,
            __('Layout:') . ' ' . $resource->layout->value,
            __('Operations:') . ' ' . implode(', ', ['index', 'read', ...array_column($resource->operations->selected, 'value')]),
        ]);
        $this->heading($output, 'Access');
        $this->items($output, [
            __('Middleware:') . ' ' . implode(', ', $identity->routes->middleware),
            __('Policy:') . ' ' . ($resource->policy->enforce ? ($resource->policy->className ?? ($scaffold ? __('scaffold deny-by-default policy') : __('missing (blocked)'))) : 'disabled'),
        ]);

        $this->heading($output, 'Fields & validation');
        if ($resource->fieldPlans === []) {
            $this->items($output, [__('No fields selected.')]);
        }
        foreach ($resource->fieldPlans as $index => $plan) {
            if ($index > 0) {
                $output->writeln('');
            }
            $name = OutputFormatter::escape($plan->field->column);
            $description = OutputFormatter::escape($plan->field->label . ' (' . $plan->field->type->value . ($plan->field->control === null ? '' : ', ' . $plan->field->control) . ')');
            $output->writeln('  <options=bold>' . $name . '</> — ' . $description);
            $lines = [];
            $lines[] = __('Create:') . ' ' . implode('|', $plan->validation->rules(false));
            $lines[] = __('Update:') . ' ' . implode('|', $plan->validation->rules(true));

            foreach ($plan->validation->constraints as $constraint) {
                $lines[] = ucfirst($constraint->kind) . ': ' . ($constraint->kind === 'in' ? implode(', ', $constraint->values) : $constraint->table . '.' . $constraint->column);
            }

            if ($plan->confirmation) {
                $lines[] = __('Confirmation:') . ' ' . $plan->confirmation->label;
            }

            if ($plan->field->type->value === 'select') {
                $lines[] = __('Options:') . ' ' . ($plan->field->enum->className ?? $plan->field->endpoint ?? __('configure manually'));
                foreach ($plan->options as $option) {
                    $lines[] = $option['value'] . ' = ' . $option['label'];
                }
            }

            $this->items($output, [...$lines, ...array_map(__(...), $plan->warnings)], '    ');
        }

        $warnings = [...array_map(__(...), $table->warnings), ...$manifest->warnings];

        if ($guardedColumns !== []) {
            $warnings[] = __('Selected columns that are not mass assignable: :columns.', ['columns' => implode(', ', $guardedColumns)]);
        }

        if ($resource->policy->enforce && !$resource->policy->className && !$scaffold) {
            $warnings[] = __('A policy is required before generation.');
        }

        foreach ((new FieldPlanner)->omittedRequired($table, array_column($resource->fields, 'column')) as $column) {
            $warnings[] = __('Supply omitted required column:') . ' ' . $column;
        }

        $this->heading($output, 'Routes & breadcrumbs');
        $this->items($output, [...$manifest->routes, __('Breadcrumbs:') . ' ' . __($breadcrumb)]);
        $this->heading($output, 'Planned files');

        foreach ($manifest->files as $path => $entry) {
            $status = $entry['before'] === null ? 'Create' : ($entry['after'] === $entry['before'] ? 'Unchanged' : 'Update');
            $this->items($output, [__($status) . ' ' . $path]);
        }

        foreach ($manifest->overwrites() as $path) {
            $warnings[] = __('File conflict:') . ' ' . $path;
        }

        array_push($warnings, ...array_map(__(...), $manifest->blockers));
        if ($warnings !== []) {
            $this->heading($output, 'Warnings & conflicts');
            $this->items($output, $warnings);
        }
    }

    private function heading(OutputInterface $output, string $title): void
    {
        $output->writeln('');
        $output->writeln('<fg=cyan;options=bold>' . OutputFormatter::escape(__($title)) . '</>');
    }

    /** @param list<string> $lines */
    private function items(OutputInterface $output, array $lines, string $indent = '  '): void
    {
        foreach ($lines as $line) {
            $output->writeln($indent . OutputFormatter::escape($line));
        }
    }
}
