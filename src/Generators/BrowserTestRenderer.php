<?php

declare(strict_types=1);

namespace Sirius\LaravelBuilder\Generators;

use Illuminate\Support\Str;
use Sirius\LaravelBuilder\Definitions\FieldType;
use Sirius\LaravelBuilder\Definitions\Layout;
use Sirius\LaravelBuilder\Definitions\Operation;
use Sirius\LaravelBuilder\Definitions\ResourceDefinition;

final readonly class BrowserTestRenderer
{
    public function __construct(private ResourceDefinition $resource) {}

    /** @return array<string,string> */
    public function cases(): array
    {
        $read = new ReadRenderer($this->resource);
        $id = $this->resource->identity;
        $scope = Str::slug(str_replace('\\', '-', $id->name));
        $visit = "\$page = visit(route('{$id->routes->namePrefix}index'));\n";

        $row = <<<'PHP'
$subject = ($this->crudFixture)();
$row = '[data-table-row="' . $subject->getKey() . '"]';


PHP;

        $view = $read->message('view');

        $detail = $this->resource->layout === Layout::Dialogs
            ? "\n    ->assertVisible('dialog[open]')"
            : "->assertPathIs(parse_url(route('{$id->routes->namePrefix}show', \$subject), PHP_URL_PATH))";

        $cases = [
            'opens a detail from the table' => $row . $visit . "\$page->click(\$row . ' [aria-label=\"' . $view . '\"]'){$detail}\n    ->assertNoJavaScriptErrors();",
        ];

        foreach ($this->resource->fieldPlans as $plan) {
            $field = $plan->field;
            if ($field->type !== FieldType::Text || !$field->writable || in_array(strtolower($field->column), ['password', 'remember_token'], true) || $plan->cast === 'hashed') {
                continue;
            }

            $cases['filters the table and clears the filter'] = $row . $visit . str_replace('%field%', $field->column, <<<'PHP'
$page->assertPresent($row);

$filter = "Livewire.find(document.querySelector('[data-sir-table]').getAttribute('wire:id')).\$set('filters.field_%field%', ";
$page->script($filter . "'no-match-" . bin2hex(random_bytes(8)) . "')");
$page->assertMissing($row);

$page->script($filter . "'')");
$page->assertPresent($row)->assertNoJavaScriptErrors();
PHP);
            break;
        }

        foreach ([Operation::Create, Operation::Update] as $operation) {
            if (!$this->resource->operations->includes($operation)) {
                continue;
            }

            $create = $operation === Operation::Create;
            $trigger = $create ? $read->message('create') : "\$row . ' [aria-label=\"' . " . $read->message('edit') . " . '\"]'";

            $body = ($create ? '' : $row) . $visit . "\$input = (\$this->crudInput)();\n\n\$page->click($trigger);\n";
            $body .= <<<'PHP'
$submit = 'form[wire\:submit^="save"] button[type=submit]';
$page->assertVisible($submit);


PHP;

            $widgets = false;
            $simple = [FieldType::Text, FieldType::Email, FieldType::Url, FieldType::Password, FieldType::Textarea, FieldType::Number];
            foreach ($this->resource->fieldPlans as $plan) {
                if (!$plan->field->writable) {
                    continue;
                }

                if (!in_array($plan->field->type, $simple, true)) {
                    $widgets = true;
                } elseif ($create && $plan->validation->isRequired(false)) {
                    $body .= "\$page->click(\$submit)\n    ->assertAttribute('#$scope-{$plan->field->column}', 'aria-invalid', 'true');\n\n";
                    $create = false;
                }
            }

            if ($widgets) {
                $body .= <<<'PHP'
// Supply canonical widget values through the form's Livewire component.
$page->script('Livewire.find(document.querySelector(\'form[wire\\\\:submit^="save"]\').closest("[wire\\\\:id]").getAttribute("wire:id")).$set("form", ' . json_encode($input, JSON_THROW_ON_ERROR) . ', false)');

PHP;
            } else {
                $body .= "foreach (\$input as \$field => \$value) {\n    \$page->fill('#$scope-' . \$field, (string) \$value);\n}\n\n";
            }

            $cases["submits {$operation->value} and shows feedback"] = $body . "\$page->click(\$submit)\n    ->assertVisible('#$scope-{$operation->value}-panel')\n    ->assertNoJavaScriptErrors();";
        }

        foreach (array_keys($read->mutations()) as $ability) {
            $abilityName = $ability === 'forceDelete' ? 'force delete' : $ability;

            $trash = $ability !== 'delete';
            $start = $row . ($trash ? "\$subject->delete();\n" : '') . $visit;

            if ($trash) {
                $start .= <<<'PHP'
$page->assertVisible('[data-sir-table]');
$page->script("Livewire.find(document.querySelector('[data-sir-table]').getAttribute('wire:id')).\$set('filters.trash', '1')");

PHP;
            }

            $cases["confirms $abilityName from the table"] = $start
                . "\$page->click(\$row . ' [data-sir-dialog-open*=\"-$ability-confirm-\"]')\n"
                . "    ->assertVisible('dialog[open]')\n"
                . "    ->click('dialog[open] button[type=submit]')\n"
                . "    ->assertMissing(\$row)\n"
                . "    ->assertVisible('#$scope-$ability-panel')\n"
                . '    ->assertNoJavaScriptErrors();';

            $cases["confirms bulk $abilityName"] = $start
                . "\$page->click(\$row . ' input[type=checkbox]')\n"
                . "    ->click('[data-table-bulk] [aria-haspopup]')\n"
                . "    ->click('[data-table-bulk] [data-sir-dialog-open$=\"-confirm-$ability\"]')\n"
                . "    ->click('dialog[open] button[wire\\:click]')\n"
                . "    ->assertMissing(\$row)\n"
                . '    ->assertNoJavaScriptErrors();';
        }

        return $cases;
    }
}
