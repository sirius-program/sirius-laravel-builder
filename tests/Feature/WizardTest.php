<?php

declare(strict_types=1);

use Diglactic\Breadcrumbs\Manager;
use Illuminate\Console\OutputStyle;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Prompts\Key;
use Laravel\Prompts\Prompt;
use Sirius\LaravelBuilder\Commands\CrudWizard;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

it('reviews the resource through the console and leaves the application untouched', function (string $transition): void {
    $name = prepareWizardModel();
    $before = file_get_contents(base_path('routes/web.php'));
    $tester = new CommandTester(Artisan::all()['make:crud']);
    $answers = [$name, $name, '', '', 'no', 'pages', 'create,update', '', '', 'yes', 'no', 'no'];
    $inputs = $answers;

    if ($transition === 'Restart') {
        $inputs = [...$inputs, 'Restart', ...$answers];
    }

    if ($transition === 'Edit') {
        $inputs = [...$inputs, 'Edit a section', 'Operations and routes', 'dialogs', 'delete', '', '', 'no', 'no', 'no'];
    }

    $tester->setInputs([...$inputs, $transition === 'Generate' ? 'Generate' : 'Cancel']);
    expect($tester->execute([]))->toBe(0);

    $display = $tester->getDisplay();
    expect($display)->not->toContain('Selected columns that are not mass assignable:');
    expect($display)->toContain('Review resource', 'wizard_entries', '.show', 'CreateAction.php')->not->toContain("\033[");

    if ($transition === 'Edit') {
        $last = substr($display, strrpos($display, 'Review resource'));
        expect($last)->toContain('Layout: dialogs', 'DeleteAction.php')->not->toContain('.show', 'CreateAction.php');
    }

    expect(file_get_contents(base_path('routes/web.php')) !== $before)->toBe($transition === 'Generate')
        ->and(is_dir(app_path('Livewire/' . $name)))->toBe($transition === 'Generate')
        ->and(DB::table('wizard_entries')->count())->toBe(0);
})->with(['Cancel', 'Restart', 'Edit', 'Generate']);

it('accepts a read-only preview using rich keyboard prompts', function (): void {
    prepareWizardModel();
    Prompt::flushState();
    $enter = Key::ENTER;
    Prompt::fake([Key::DOWN, ...array_fill(0, 13, $enter)]);
    $output = new BufferedOutput;

    try {
        expect((new CrudWizard)->run(new OutputStyle(new ArrayInput([]), $output)))->toBe(0)
            ->and($output->fetch())->toContain('Review resource', 'wizard_entries');
    } finally {
        Prompt::flushState();
    }
})->skip(PHP_OS_FAMILY === 'Windows', 'Native Windows exercises the Symfony fallback.');

it('rejects empty model discovery before prompting', function (): void {
    mkdir(app_path('EmptyModels'));
    config()->set('sirius-builder.paths.models', 'app/EmptyModels');
    $this->artisan('make:crud')->expectsOutputToContain('No Eloquent models')->assertFailed();
});

it('selects an existing breadcrumb file without executing its contents', function (string $mode): void {
    $name = prepareWizardModel();
    app()->singleton(Manager::class);
    $one = base_path('routes/breadcrumbs.php');
    $two = base_path('routes/second.php');

    if ($mode !== 'missing') {
        file_put_contents($one, '<?php file_put_contents(__DIR__."/executed", "yes");');
    }

    if ($mode === 'multiple' || $mode === 'custom') {
        file_put_contents($two, '<?php file_put_contents(__DIR__."/executed", "yes");');
    }

    config()->set('breadcrumbs.files', match ($mode) {
        'disabled' => false,'multiple' => [$one, $two],'custom' => $two,default => $one
    });

    $tester = new CommandTester(Artisan::all()['make:crud']);
    $answers = [$name, $name, '', '', 'no', 'pages', 'create', '', '', 'yes', 'no', 'no'];
    if ($mode === 'multiple') {
        $answers[] = 'routes/second.php';
    }

    $tester->setInputs([...$answers, 'Cancel']);

    expect($tester->execute([]))->toBe(0)
        ->and($tester->getDisplay())->toContain('Breadcrumbs: ' . match ($mode) {
            'missing' => 'default file missing','disabled' => 'disabled','custom','multiple' => 'routes/second.php',default => 'routes/breadcrumbs.php'
        });
    expect(is_file(base_path('routes/executed')))->toBeFalse();
})->with(['missing', 'disabled', 'default', 'custom', 'multiple']);

it('keeps a custom password confirmation label when editing a field', function (): void {
    $name = prepareWizardModel();
    Schema::table('wizard_entries', static function (Blueprint $table): void {
        $table->string('secret');
    });

    $tester = new CommandTester(Artisan::all()['make:crud']);
    $tester->setInputs([
        $name, $name, '', '', 'no', 'yes', 'Passphrase', 'password', 'Repeat passphrase', 'bad||rules', '', '', '', '', '',
        'pages', 'create', '', '', 'yes', 'no', 'no', 'Edit a section', 'Fields', 'no', 'yes', 'New label', '', '', '', '', '', 'Cancel',
    ]);

    $status = $tester->execute([]);
    expect($status)->toBe(0, $tester->getDisplay());
    $last = substr($tester->getDisplay(), strrpos($tester->getDisplay(), 'Review resource'));
    expect($last)->toContain('New label', 'Confirmation: Repeat passphrase', 'confirmed');
});

it('requests only the endpoint for a plain select and accepts an empty source', function (): void {
    $name = prepareWizardModel();
    Schema::table('wizard_entries', static function (Blueprint $table): void {
        $table->integer('owner_id');
    });

    $tester = new CommandTester(Artisan::all()['make:crud']);
    $tester->setInputs([$name, $name, '', '', 'no', 'yes', '', 'select', '', '', '', '', 'dialogs', 'delete', '', '', 'yes', 'no', 'no', 'Cancel']);

    expect($tester->execute([]))->toBe(0)
        ->and($tester->getDisplay())->toContain('Options: configure manually')->not->toContain('Password confirmation label');
});

it('keeps review sections and field details readable with and without ANSI', function (bool $decorated): void {
    $name = prepareWizardModel();
    Schema::table('wizard_entries', static function (Blueprint $table): void {
        $table->string('username');
        $table->string('nickname');
    });

    Route::get('/members', static fn (): string => 'Existing page');
    $tester = new CommandTester(Artisan::all()['make:crud']);
    $tester->setInputs([$name, $name, '', '', 'no', 'yes', 'Username', 'text', '', '', '', 'yes', 'Alias <info>', 'text', '', '', '', 'dialogs', 'create', '/members', '', 'yes', 'no', 'no', 'Cancel']);
    expect($tester->execute([], ['decorated' => $decorated]))->toBe(0);
    $display = $tester->getDisplay(true);
    $plain = preg_replace('/\x1b\[[0-9;]*m/', '', $display);
    $start = strrpos($plain, 'Review resource');
    $review = substr($plain, $start);

    expect($review)->toMatch('/\n\nResource\n  .*?\n\nAccess\n  .*?\n\nFields & validation\n  username — Username \(text\)\n    Create: [^\n]+\n    Update: [^\n]+\n\n  nickname — Alias <info> \(text\).*?\n\nRoutes & breadcrumbs\n  GET \/members .*?\n\nPlanned files\n  .*?\n\nWarnings & conflicts\n  /s')
        ->toContain('Route conflict: members');

    if ($decorated) {
        expect($display)->toMatch('/\x1b\[[0-9;]+mFields & validation\x1b\[/')->toMatch('/\x1b\[[0-9;]+musername\x1b\[/');
    } else {
        expect($display)->not->toContain("\033[");
    }
})->with([false, true]);

it('offers guarded columns with a warning and reviews only selected guarded columns', function (array $fillable, array $guarded): void {
    $name = prepareWizardModel($fillable, $guarded);
    Schema::table('wizard_entries', static function (Blueprint $table): void {
        $table->string('nickname');
        $table->boolean('admin')->default(false);
    });

    $tester = new CommandTester(Artisan::all()['make:crud']);
    $guardedNickname = $guarded === ['*'] && $fillable === [];
    $tester->setInputs([$name, $name, '', '', 'no', 'yes', '', 'text', '', '', '', 'no', 'dialogs', 'create', '', '', 'yes', 'no', 'no', 'Generate']);
    expect($tester->execute([]))->toBe(0, $tester->getDisplay());

    $output = $tester->getDisplay();
    expect($output)->toContain('Include admin? (Not mass assignable)', 'Include id? (Not mass assignable)', 'Include nickname?')
        ->and(str_contains($output, 'Include nickname? (Not mass assignable)'))->toBe($guardedNickname)
        ->and(str_contains($output, 'Selected columns that are not mass assignable:'))->toBe($guardedNickname);
    if ($guardedNickname) {
        expect($output)->toContain('Selected columns that are not mass assignable: nickname.');
    }

    $action = file_get_contents(app_path('Actions/' . $name . '/CreateAction.php'));
    expect($action)->toContain("'nickname'")->not->toContain("'admin'", 'MassAssignmentException', 'isFillable(');
})->with([
    'allowlist'     => [['nickname'], ['*']],
    'guard list'    => [[], ['id', 'admin']],
    'fully guarded' => [[], ['*']],
]);

it('uses the model option without showing the model picker', function (bool $qualified): void {
    $name = prepareWizardModel();

    $nested = app_path('WizardModels/Admin');
    mkdir($nested);

    $file = $nested . '/' . $name . '.php';
    file_put_contents($file, '<?php namespace App\Models\Admin; final class ' . $name . ' extends \Illuminate\Database\Eloquent\Model { protected $table = "wizard_entries"; }');
    require $file;

    $relative = 'Admin\\' . $name;

    $tester = new CommandTester(Artisan::all()['make:crud']);
    $tester->setInputs(['', '', 'no', 'dialogs', 'delete', '', '', 'yes', 'no', 'no', 'Generate']);

    expect($tester->execute(['--model' => $qualified ? '\\App\\Models\\' . $relative : $relative, '--dry-run' => true]))->toBe(0, $tester->getDisplay())
        ->and($tester->getDisplay())->toContain($relative, 'Dry run complete')->not->toContain('Select a model');
})->with([false, true]);

it('rejects an invalid model option before asking for a resource', function (string $value): void {
    prepareWizardModel();
    $tester = new CommandTester(Artisan::all()['make:crud']);
    expect($tester->execute(['--model' => $value]))->toBe(1)
        ->and($tester->getDisplay())->toContain($value === '' ? 'Provide a model name' : 'Unknown model')->not->toContain('Resource name');
})->with(['', 'MissingModel']);
