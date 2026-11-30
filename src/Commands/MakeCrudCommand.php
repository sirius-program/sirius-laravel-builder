<?php

declare(strict_types=1);

namespace Sirius\LaravelBuilder\Commands;

use Illuminate\Console\Command;
use Sirius\LaravelBuilder\Support\Preflight;

final class MakeCrudCommand extends Command
{
    protected $signature = 'make:crud {--model= : Select a discovered model by its relative or fully qualified class name} {--check : Check prerequisites without generating files} {--dry-run : Preview generation without writing files}';

    protected $description = 'Generate an action-based Sirius UI resource scaffold';

    public function handle(Preflight $preflight): int
    {
        $errors = $preflight->errors();
        foreach ($errors as $error) {
            $this->components->error(__($error));
        }
        if ($errors !== []) {
            return self::FAILURE;
        }

        $this->components->info(__('CRUD prerequisites are ready. No files or database records were changed.'));
        if ($this->option('check')) {
            return self::SUCCESS;
        }

        if (!$this->input->isInteractive()) {
            $this->components->error(__('An interactive terminal is required for the CRUD wizard.'));

            return self::FAILURE;
        }

        try {
            $model = $this->option('model');
            if ($this->input->hasParameterOption('--model', true) && trim((string) $model) === '') {
                throw new \InvalidArgumentException(__('Provide a model name with --model, for example --model=User.'));
            }

            return app(CrudWizard::class)->run($this->output, (bool) $this->option('dry-run'), $model);
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            $this->components->error(__($exception->getMessage()));
        }

        return self::FAILURE;
    }
}
