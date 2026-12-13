#!/usr/bin/env php
<?php

// Rolls back the Rust and Go modules' migrations and checks what is left. Run it after setup.sh, or let
// databases.sh run it. Set MAIN to rust or go for those apps. It leaves every migration run again, with
// the modules' tables empty.

$main = getenv('MAIN') ?: 'php';
$modules = [
    'rust' => ['Payments', 'payments', '2026_12_12_100000_create_payments_table', ['reference' => 'INV-1']],
    'go' => ['Blog', 'posts', '2026_12_12_100001_create_posts_table', ['title' => 'Hello']],
];
$failed = 0;

$db = match (getenv('DB_CONNECTION') ?: 'sqlite') {
    'sqlite' => new PDO('sqlite:'.__DIR__.'/app/database/database.sqlite'),
    'mysql' => new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s', getenv('DB_HOST'), getenv('DB_PORT'), getenv('DB_DATABASE')), getenv('DB_USERNAME'), getenv('DB_PASSWORD')),
    'pgsql' => new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', getenv('DB_HOST'), getenv('DB_PORT'), getenv('DB_DATABASE')), getenv('DB_USERNAME'), getenv('DB_PASSWORD')),
};
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function check(string $what, bool $ok, string $detail = ''): void
{
    global $failed;
    echo $ok ? 'ok    ' : 'FAIL  ', $what, $ok ? '' : "\n      ".trim($detail), "\n";
    $failed += $ok ? 0 : 1;
}

// Every table with its number of rows, and the migrations that have run, with their batches.
function state(): array
{
    global $db;
    $tables = [];
    foreach (['users', 'harmony_sessions', 'payments', 'posts', 'products'] as $table) {
        try {
            $tables[$table] = (int) $db->query("select count(*) from $table")->fetchColumn();
        } catch (PDOException) {
            $tables[$table] = null;
        }
    }

    return [$tables, $db->query('select migration, batch from migrations order by migration')->fetchAll(PDO::FETCH_KEY_PAIR)];
}

// Runs a companion's command, with no one there to answer a question.
function companion(string $language, array $arguments, array $environment = []): array
{
    $process = proc_open([__DIR__.'/serve.sh', 'exec', $language, ...$arguments], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, null, $environment + getenv());

    return [stream_get_contents($pipes[1]), proc_close($process)];
}

// In the PHP app, its own command picks the companion from module.json.
function rollback(string $language, string $module, array $options, array $environment = []): array
{
    global $main;
    if ($main !== 'php') {
        return companion($language, ['migrate:rollback', ...$options], $environment);
    }
    $process = proc_open(['php', 'artisan', 'module:migrate-rollback', $module, ...$options], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, __DIR__.'/app', $environment + getenv());

    return [stream_get_contents($pipes[1]), proc_close($process)];
}

foreach ($modules as $language => [$module, $table, $migration, $row]) {
    $column = key($row);
    $db->exec("insert into $table ($column) values ('$row[$column]')");
    $before = state();

    [$output, $status] = rollback($language, $module, [], ['E2E_ENV' => 'production']);
    check("$module: in production, a rollback that no one confirms changes nothing", $status !== 0 && state() === $before, $output);

    [$output, $status] = rollback($language, $module, ['--force'], ['PROHIBIT_DESTRUCTIVE_COMMANDS' => 'true']);
    check("$module: a prohibited rollback changes nothing, even with --force", $status === 1 && str_contains($output, 'This command is prohibited from running in this environment.') && state() === $before, $output);

    [$output, $status] = companion($language, ['migrate:fresh', '--force'], ['PROHIBIT_DESTRUCTIVE_COMMANDS' => 'true']);
    check("$module: a prohibited migrate:fresh changes nothing, even with --force", $status === 1 && state() === $before, $output);

    $options = ['--force'];
    if ($language === $main) {
        // The app's own migrations ran in the same batch, and they have no down.
        [$output, $status] = rollback($language, $module, ['--force']);
        check("$module: a batch with a migration that has no down is not rolled back at all", $status !== 0 && str_contains($output, 'nothing was rolled back') && state() === $before, $output);
        $options = ['--force', '--step=1'];
    }

    [$output, $status] = rollback($language, $module, $options, ['E2E_ENV' => 'production']);
    $expected = $before;
    $expected[0][$table] = null;
    unset($expected[1][$migration]);
    check("$module: a rollback removes its table and its record, and nothing else", $status === 0 && state() === $expected, $output.json_encode(state()));

    [$output, $status] = companion($language, ['migrate', '--force']);
    $after = state();
    check("$module: migrate runs it again", $status === 0 && $after[0] === array_replace($before[0], [$table => 0]) && isset($after[1][$migration]), $output.json_encode($after));
}

exit($failed ? 1 : 0);
