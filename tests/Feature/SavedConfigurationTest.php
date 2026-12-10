<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Tester\CommandTester;

function exportWizardConfiguration(string $layout = 'pages', bool $dryRun = false): CommandTester
{
    $name = prepareWizardModel();

    Schema::table('wizard_entries', static function (Blueprint $table): void {
        $table->string('secret')->default('private-default');
    });

    DB::table('wizard_entries')->insert(['secret' => 'private-value']);

    $tester = new CommandTester(Artisan::all()['make:crud']);
    $tester->setInputs([
        'Member', '', 'no', 'yes', 'Passphrase', 'password', 'Repeat passphrase',
        'string|confirmed|min:9', 'required', 'sometimes|required',
        $layout, 'create,update,delete', '/members', 'members.', 'yes', 'no', 'yes', 'Generate',
    ]);

    $args = ['--model' => $name, '--export' => 'crud/member.json'];
    if ($dryRun) {
        $args['--dry-run'] = true;
    }

    expect($tester->execute($args))->toBe(0, $tester->getDisplay());

    return $tester;
}

function importWizardConfiguration(array $options = [], int $status = 0): string
{
    $tester = new CommandTester(Artisan::all()['make:crud']);
    $result = $tester->execute($options + ['--import' => 'crud/member.json'], ['interactive' => false]);
    expect($result)->toBe($status, $tester->getDisplay());

    return $tester->getDisplay();
}

it('replays reviewed files byte for byte without prompting or saving database values', function (string $layout): void {
    $original = exportWizardConfiguration($layout);

    $json = file_get_contents(base_path('crud/member.json'));
    expect($json)->toContain('Repeat passphrase', 'string|confirmed|min:9')->not->toContain('private-default', 'private-value', 'connections');
    preg_match_all('/^  Create (.+)$/m', $original->getDisplay(true), $matches);

    $files = [];
    foreach ($matches[1] as $path) {
        if (str_ends_with($path, '.php')) {
            $files[$path] = file_get_contents(base_path($path));
            unlink(base_path($path));
        }
    }

    expect($files)->toHaveKeys(['app/Actions/Member/CreateAction.php', 'tests/Browser/Crud/MemberTest.php']);

    $web = file_get_contents(base_path('routes/web.php'));
    $preview = importWizardConfiguration(['--dry-run' => true, '--export' => 'preview.json']);
    expect($preview)->toContain('Dry run complete', 'Repeat passphrase')->not->toContain('Next step')
        ->and(file_exists(base_path('preview.json')))->toBeFalse()
        ->and(file_exists(app_path('Actions/Member/CreateAction.php')))->toBeFalse()
        ->and(file_get_contents(base_path('routes/web.php')))->toBe($web);

    importWizardConfiguration(['--export' => 'copy.json']);
    expect(file_get_contents(base_path('copy.json')))->toBe($json)
        ->and(file_get_contents(base_path('routes/web.php')))->toBe($web);

    foreach ($files as $path => $expected) {
        expect(file_get_contents(base_path($path)))->toBe($expected);
    }

    expect(importWizardConfiguration())->toContain('0 files changed');
})->with(['pages', 'dialogs']);

it('requires only exact reviewed overwrite paths and never accepts wildcards', function (): void {
    exportWizardConfiguration();

    $target = 'app/Actions/Member/CreateAction.php';
    $source = file_get_contents(base_path($target));
    file_put_contents(base_path($target), 'custom');

    expect(importWizardConfiguration([], 1))->toContain('--overwrite=' . $target);
    expect(importWizardConfiguration(['--overwrite' => [$target, '*']], 1))->toContain('exact conflicting path');
    expect(file_get_contents(base_path($target)))->toBe('custom');

    importWizardConfiguration(['--overwrite' => [$target]]);
    expect(file_get_contents(base_path($target)))->toBe($source);
});

it('detects schema drift before generating or exporting', function (): void {
    exportWizardConfiguration();
    Schema::table('wizard_entries', static fn (Blueprint $table) => $table->string('added')->nullable());
    expect(importWizardConfiguration(['--export' => 'copy.json'], 1))->toContain('Schema drift')
        ->and(file_exists(base_path('copy.json')))->toBeFalse();
});

it('does not export during dry runs', function (): void {
    $before = file_get_contents(base_path('routes/web.php'));
    exportWizardConfiguration(dryRun: true);
    expect(is_dir(base_path('crud')))->toBeFalse()
        ->and(is_dir(app_path('Livewire/Member')))->toBeFalse()
        ->and(file_get_contents(base_path('routes/web.php')))->toBe($before);
});

it('rejects invalid or incomplete decisions without writing', function (string $change, string $message): void {
    exportWizardConfiguration();
    $path = base_path('crud/member.json');
    $data = json_decode(file_get_contents($path));

    switch ($change) {
        case 'version': $data->version = 42;
            break;
        case 'field': unset($data->fields[0]->update);
            break;
        case 'policy': $data->policy->enforce = true;
            break;
        case 'rules': $data->fields[0]->shared = 'bad||rules';
            break;
        case 'route': $data->routes->url = '/../unsafe';
            break;
        case 'operation': $data->operations = ['restore'];
            break;
        case 'breadcrumb': $data->breadcrumb = 'routes/other.php';
            break;
        case 'model': $data->model = 'Invalid';
            break;
        case 'type': $data->browser = 'false';
            break;
    }

    file_put_contents($path, $change === 'json' ? '{' : json_encode($data));
    expect(importWizardConfiguration(['--export' => 'copy.json'], 1))->toContain($message)
        ->and(file_exists(base_path('copy.json')))->toBeFalse();
})->with([
    ['json', 'Invalid JSON'],
    ['version', 'unsupported configuration version'],
    ['field', 'fields.0.update'],
    ['policy', 'missing policy'],
    ['rules', 'Malformed pipe rules'],
    ['route', 'Invalid resource URL'],
    ['operation', 'require SoftDeletes'],
    ['breadcrumb', 'Breadcrumb targets changed'],
    ['model', 'Unknown model'],
    ['type', 'configuration.browser'],
]);

it('rejects unsafe paths and conflicting options', function (): void {
    prepareWizardModel();

    expect(importWizardConfiguration(['--import' => '../file.json'], 1))->toContain('Unsafe generation path');
    expect(importWizardConfiguration(['--import' => 'file.php'], 1))->toContain('.json path');
    expect(importWizardConfiguration(['--model' => 'User'], 1))->toContain('without --model');
    expect(importWizardConfiguration([], 1))->toContain('Missing configuration file');
});

it('accepts the Artisan noninteractive flag and lets interactive users decline import', function (): void {
    exportWizardConfiguration();

    $this->artisan('make:crud --import=crud/member.json --no-interaction --dry-run')
        ->expectsOutputToContain('Dry run complete')->assertSuccessful();

    $tester = new CommandTester(Artisan::all()['make:crud']);
    $tester->setInputs(['no']);
    expect($tester->execute(['--import' => 'crud/member.json', '--export' => 'declined.json']))->toBe(0)
        ->and($tester->getDisplay())->toContain('Generate from this configuration?')
        ->and(file_exists(base_path('declined.json')))->toBeFalse();
});

it('blocks imports when production dependencies disappear', function (): void {
    exportWizardConfiguration();
    file_put_contents(base_path('composer.lock'), '{"packages":[]}');
    expect(importWizardConfiguration(['--export' => 'copy.json'], 1))->toContain('composer require sirius/ui')
        ->and(file_exists(base_path('copy.json')))->toBeFalse();
});

it('guards the JSON file with the same overwrite checks as the generated sources', function (): void {
    exportWizardConfiguration();
    file_put_contents(base_path('other.json'), '{}');
    expect(importWizardConfiguration(['--export' => 'other.json'], 1))->toContain('--overwrite=other.json')
        ->and(file_get_contents(base_path('other.json')))->toBe('{}');

    importWizardConfiguration(['--export' => 'other.json', '--overwrite' => ['other.json']]);
    expect(file_get_contents(base_path('other.json')))->toBe(file_get_contents(base_path('crud/member.json')));
});
