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
