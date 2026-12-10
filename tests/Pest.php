<?php

declare(strict_types=1);
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\DatabaseTestCase;
use Tests\TestCase;

uses(TestCase::class)->in('Feature');

uses(DatabaseTestCase::class)->in('Database');

/** @param list<string> $fillable
 * @param  list<string>  $guarded
 */
function prepareWizardModel(array $fillable = [], array $guarded = []): string
{
    $name = 'Entry' . bin2hex(random_bytes(4));
    $directory = app_path('WizardModels');
    mkdir($directory);
    $source = $directory . '/' . $name . '.php';
    file_put_contents($source, '<?php namespace App\Models; final class ' . $name . ' extends \Illuminate\Database\Eloquent\Model { protected $fillable = ' . var_export($fillable, true) . '; protected $guarded = ' . var_export($guarded, true) . '; protected $table = "wizard_entries"; }');
    require $source;
    config()->set('sirius-builder.paths.models', 'app/WizardModels');
    Schema::create('wizard_entries', static function (Blueprint $table): void {
        $table->id();
    });

    return $name;
}

function loadGeneratedTableDefaults(): void
{
    foreach (['Traits/DisplaysFields', 'Traits/DefaultTableColumns', 'Traits/DefaultTableFilters', 'Enums/YesNo', 'Enums/Operation'] as $path) {
        $class = 'App\\' . str_replace('/', '\\', $path);
        if (!trait_exists($class) && !enum_exists($class)) {
            require app_path($path . '.php');
        }
    }
}
