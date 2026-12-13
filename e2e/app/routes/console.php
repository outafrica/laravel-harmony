<?php

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

// Hands the arguments to the companion unchanged, and returns its exit code.
Artisan::command('module:exec {language : rust or go} {arguments* : The companion command and its arguments}', function () {
    $process = proc_open(
        [base_path('../serve.sh'), 'exec', $this->argument('language'), ...$this->argument('arguments')],
        [STDIN, STDOUT, STDERR],
        $pipes,
    );

    return proc_close($process);
})->purpose('Run a command inside a module written in another language');

// Runs a command of a module's companion, which asks first in production.
$inCompanion = function (Command $artisan, string $command, array $options = []): int {
    $module = $artisan->argument('module');
    $file = base_path("Modules/$module/module.json");
    $language = is_file($file) ? json_decode(file_get_contents($file), true)['language'] ?? 'php' : null;
    if (! in_array($language, ['rust', 'go'], true)) {
        $artisan->error("There's no module [$module] in Rust or Go. The modules package has this command for the ones in PHP.");

        return 1;
    }
    if ($artisan->option('force')) {
        $options[] = '--force';
    }
    $process = proc_open([base_path('../serve.sh'), 'exec', $language, $command, $module, ...$options], [STDIN, STDOUT, STDERR], $pipes);

    return proc_close($process);
};

Artisan::command('module:migrate {module} {--force : Do not ask in production}', function () use ($inCompanion) {
    return $inCompanion($this, 'module:migrate');
})->purpose('Run the pending migrations of one module');

// PROHIBIT_DESTRUCTIVE_COMMANDS blocks this one in all three languages.
Artisan::command('module:migrate-rollback {module} {--step= : How many of its migrations to undo, instead of its latest batch} {--force : Do not ask in production}', function () use ($inCompanion) {
    return $inCompanion($this, 'module:migrate-rollback', $this->option('step') === null ? [] : ['--step='.$this->option('step')]);
})->purpose('Roll back the migrations of one module');
