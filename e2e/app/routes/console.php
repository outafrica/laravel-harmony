<?php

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

// Rolls back one module in any language. A module in Rust or Go is rolled back by its companion, which
// asks first in production. PROHIBIT_DESTRUCTIVE_COMMANDS blocks it in all three languages.
Artisan::command('module:migrate-rollback {module} {--step= : How many of its migrations to undo, instead of its latest batch} {--force : Do not ask in production}', function (string $module) {
    $file = base_path("Modules/$module/module.json");
    $language = is_file($file) ? json_decode(file_get_contents($file), true)['language'] ?? 'php' : null;
    if (! in_array($language, ['rust', 'go'], true)) {
        $this->error("There's no module [$module] in Rust or Go. The modules package rolls back the ones in PHP.");

        return 1;
    }
    $options = [];
    if ($this->option('step') !== null) {
        $options[] = '--step='.$this->option('step');
    }
    if ($this->option('force')) {
        $options[] = '--force';
    }
    $process = proc_open([base_path('../serve.sh'), 'exec', $language, 'module:migrate-rollback', $module, ...$options], [STDIN, STDOUT, STDERR], $pipes);

    return proc_close($process);
})->purpose('Roll back the migrations of one module');
