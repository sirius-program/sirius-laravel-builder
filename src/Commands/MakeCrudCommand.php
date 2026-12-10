<?php

declare(strict_types=1);

namespace Sirius\LaravelBuilder\Commands;

use Illuminate\Console\Command;
use Sirius\LaravelBuilder\Support\Preflight;

final class MakeCrudCommand extends Command
{
    protected $signature = 'make:crud
        {--model= : Select a discovered model by its relative or fully qualified class name}
        {--check : Check prerequisites without generating files}
        {--export= : Save reviewed decisions to a project-relative JSON file}
        {--import= : Load a saved JSON configuration}
        {--overwrite=* : Approve one exact conflicting path per option}
        {--dry-run : Preview generation without writing files}';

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

        $import = $this->option('import');
        $export = $this->option('export');
        $overwrites = $this->option('overwrite');
        if (!$this->input->isInteractive() && $import === null) {
            $this->components->error(__('An interactive terminal is required for the CRUD wizard. Supply --import=path.json for noninteractive generation.'));

            return self::FAILURE;
        }

        try {
            $model = $this->option('model');
            if ($this->input->hasParameterOption('--model', true) && trim((string) $model) === '') {
                throw new \InvalidArgumentException(__('Provide a model name with --model, for example --model=User.'));
            }

            foreach (['import' => $import, 'export' => $export] as $option => $path) {
                if ($this->input->hasParameterOption('--' . $option, true) && (!is_string($path) || !str_ends_with($path, '.json'))) {
                    throw new \InvalidArgumentException(__('Provide a project-relative .json path for --:option.', ['option' => $option]));
                }
            }
            if ($import !== null && $model !== null) {
                throw new \InvalidArgumentException(__('Use --import without --model. The configuration selects the model.'));
            }

            return app(CrudWizard::class)->run($this->output, (bool) $this->option('dry-run'), $model, $import, $export, $overwrites, $this->input->isInteractive());
        } catch (\JsonException|\InvalidArgumentException|\RuntimeException $exception) {
            $this->components->error(__($exception->getMessage()));
        }

        return self::FAILURE;
    }
}
