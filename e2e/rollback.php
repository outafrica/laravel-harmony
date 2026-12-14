#!/usr/bin/env php
<?php

// Rolls modules back and migrates them by name, and checks what is left. Run it after setup.sh, or let databases.sh run
// it. Set MAIN to rust or go for those apps. It leaves every migration run again, with the modules'
// tables empty.

$main = getenv('MAIN') ?: 'php';

// Two modules for each language. The second one's migrations ran before and after the first one's, in
// the same batch.
$modules = [
    'rust' => [
        ['Payments', 'payments', '2026_12_12_100000_create_payments_table', "insert into payments (reference) values ('INV-1')"],
        ['Refunds', ['2026_12_12_090000_create_refunds_table' => 'refunds', '2026_12_12_110000_create_refund_notes_table' => 'refund_notes']],
    ],
    'go' => [
        ['Blog', 'posts', '2026_12_12_100001_create_posts_table', "insert into posts (title) values ('Hello')"],
        ['Comments', ['2026_12_12_090001_create_comments_table' => 'comments', '2026_12_12_110001_create_comment_votes_table' => 'comment_votes']],
    ],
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
    foreach (['users', 'harmony_sessions', 'payments', 'refunds', 'refund_notes', 'posts', 'comments', 'comment_votes', 'products'] as $table) {
        try {
            $tables[$table] = (int) $db->query("select count(*) from $table")->fetchColumn();
        } catch (PDOException) {
            $tables[$table] = null;
        }
    }

    return [$tables, $db->query('select migration, batch from migrations order by migration')->fetchAll(PDO::FETCH_KEY_PAIR)];
}

// Runs a program with no one there to answer a question.
function run(array $command, string $folder, array $environment): array
{
    $process = proc_open($command, [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, $folder, $environment + getenv());

    return [stream_get_contents($pipes[1]), proc_close($process)];
}

// Runs a command of the app or of a companion.
function in(string $language, array $arguments, array $environment = []): array
{
    global $main;

    return $language === 'php' && $main === 'php'
        ? run(['php', 'artisan', ...$arguments], __DIR__.'/app', $environment)
        : run([__DIR__.'/serve.sh', 'exec', $language, ...$arguments], __DIR__, $environment);
}

// Always asks the main app, whichever language the module is in.
function rollback(string $module, array $options = [], array $environment = []): array
{
    global $main;

    return in($main, ['module:migrate-rollback', $module, ...$options], $environment);
}

function migrate(string $module, array $options = [], array $environment = []): array
{
    global $main;

    return in($main, ['module:migrate', $module, ...$options], $environment);
}

// The state without some tables and their migrations.
function without(array $state, array $tables): array
{
    foreach ($tables as $migration => $table) {
        $state[0][$table] = null;
        unset($state[1][$migration]);
    }

    return $state;
}

const PROHIBITED = ['PROHIBIT_DESTRUCTIVE_COMMANDS' => 'true'];
const PRODUCTION = ['E2E_ENV' => 'production'];

foreach ($modules as $language => [[$module, $table, $migration, $insert], [$second, $tables]]) {
    $db->exec($insert);
    $before = state();

    [$output, $status] = rollback($module, [], PRODUCTION);
    check("$module: in production, a rollback that no one confirms changes nothing", $status !== 0 && state() === $before, $output);

    [$output, $status] = rollback($module, ['--force'], PROHIBITED);
    check("$module: a prohibited rollback changes nothing, even with --force", $status === 1 && str_contains($output, 'This command is prohibited from running in this environment.') && state() === $before, $output);

    [$output, $status] = in($language, ['migrate:fresh', '--force'], PROHIBITED);
    check("$module: a prohibited migrate:fresh changes nothing, even with --force", $status === 1 && state() === $before, $output);

    if ($language === $main) {
        [$output, $status] = in($language, ['migrate:rollback', '--force']);
        check("$module: a batch with a migration that has no down is not rolled back at all", $status !== 0 && str_contains($output, 'nothing was rolled back') && state() === $before, $output);
    }

    [$output, $status] = rollback($module, ['--force'], PRODUCTION);
    check("$module: a rollback by name leaves $second, which ran in the same batch", $status === 0 && state() === without($before, [$migration => $table]), $output.json_encode(state()));

    [$output, $status] = rollback($module, ['--force']);
    check("$module: a second rollback has nothing to do", $status === 0 && str_contains($output, 'No migrations to roll back') && state() === without($before, [$migration => $table]), $output);

    $pending = state();
    [$output, $status] = migrate($module, [], PRODUCTION);
    check("$module: in production, module:migrate changes nothing when no one confirms", $status !== 0 && state() === $pending, $output);

    [$output, $status] = migrate($module, ['--force'], PRODUCTION + PROHIBITED);
    $again = state();
    check("$module: module:migrate runs it again, also where rollback is prohibited", $status === 0 && $again[0] === array_replace($before[0], [$table => 0]) && isset($again[1][$migration]), $output.json_encode($again));

    // Now the first module's batch is later than the second one's.
    [$output, $status] = rollback($second, ['--force', '--step=1']);
    check("$second: --step=1 undoes its last migration only", $status === 0 && state() === without($again, array_slice($tables, 1)), $output.json_encode(state()));

    [$output, $status] = rollback($second, ['--force']);
    check("$second: a rollback by name undoes its own latest batch, and leaves the later batch of $module", $status === 0 && state() === without($again, $tables), $output.json_encode(state()));

    // Both modules are pending now.
    [$output, $status] = rollback($module, ['--force']);
    check("$module: rolls back again", $status === 0 && state() === without($again, $tables + [$migration => $table]), $output.json_encode(state()));

    [$output, $status] = migrate($second, ['--force']);
    $after = state();
    $batches = array_unique(array_intersect_key($after[1], $tables));
    check("$second: module:migrate runs its migrations in one new batch, and leaves $module pending", $status === 0
        && $after[0] === without($again, [$migration => $table])[0]
        && array_diff_key($after[1], $tables) === array_diff_key($again[1], $tables + [$migration => $table])
        && count(array_intersect_key($after[1], $tables)) === 2 && count($batches) === 1, $output.json_encode($after));

    [$output, $status] = migrate($second, ['--force']);
    check("$second: a second module:migrate has nothing to do", $status === 0 && str_contains($output, 'No pending migrations found') && state() === $after, $output);

    [$output, $status] = migrate($module, ['--force']);
    check("$module: module:migrate runs what was left", $status === 0 && state()[0] === $again[0], $output.json_encode(state()));
}

$before = state();
if ($main !== 'php') {
    $db->exec("insert into products (name) values ('Tea')");
    $before = state();

    [$output, $status] = rollback('Shop', ['--force'], PROHIBITED);
    check('Shop: a prohibited rollback of a PHP module changes nothing, even with --force', $status === 1 && state() === $before, $output);

    [$output, $status] = rollback('Shop', ['--force']);
    check('Shop: a PHP module rolls back by name too', $status === 0 && state() === without($before, ['2026_12_12_100002_create_products_table' => 'products']), $output.json_encode(state()));

    [$output, $status] = migrate('Shop', ['--force']);
    $before = state();
    check('Shop: module:migrate runs it again', $status === 0 && $before[0]['products'] === 0, $output);
}

[$output, $status] = rollback('Missing', ['--force']);
check('Rolling back a module that does not exist is an error, and changes nothing', $status !== 0 && str_contains($output, 'Missing') && state() === $before, $output);

[$output, $status] = migrate('Missing', ['--force']);
check('Migrating a module that does not exist is an error, and changes nothing', $status !== 0 && str_contains($output, 'no module') && state() === $before, $output);

exit($failed ? 1 : 0);
