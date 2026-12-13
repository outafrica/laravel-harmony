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

// Rolls back a module in any language. A module in Rust or Go is rolled back by its companion, which
// asks first in production. PROHIBIT_DESTRUCTIVE_COMMANDS blocks it in all three languages.
Artisan::command('module:migrate-rollback {module} {--step= : How many migrations to undo, instead of the latest batch} {--force : Do not ask in production}', function (string $module) {
    $language = json_decode(file_get_contents(base_path("Modules/$module/module.json")), true)['language'] ?? 'php';
    $options = array_filter(['--step' => $this->option('step'), '--force' => $this->option('force')]);
    if ($language === 'php') {
        return $this->call('migrate:rollback', $options + ['--path' => "Modules/$module/database/migrations"]);
    }
    $options = array_map(fn ($name, $value) => $value === true ? $name : "$name=$value", array_keys($options), $options);
    $process = proc_open([base_path('../serve.sh'), 'exec', $language, 'migrate:rollback', ...$options], [STDIN, STDOUT, STDERR], $pipes);

    return proc_close($process);
})->purpose('Roll back the migrations of a module written in any language');
