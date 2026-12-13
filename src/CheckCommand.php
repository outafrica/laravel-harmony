<?php

namespace LaravelHarmony;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/** Run it when you deploy. It fails if PHP lets other users in than Rust and Go. */
class CheckCommand extends Command
{
    protected $signature = 'harmony:check';

    protected $description = 'Check that PHP, Rust and Go let the same users log in';

    public function handle(): int
    {
        try {
            return $this->compare();
        } catch (RuntimeException $problem) {
            $this->components->error($problem->getMessage());

            return self::FAILURE;
        }
    }

    protected function compare(): int
    {
        if (! Auth::guard('web') instanceof HarmonyGuard) {
            throw new RuntimeException('Set the driver of the "web" guard to "harmony".');
        }

        $model = new (AllowedUsers::model());
        $schema = $model->getConnection()->getSchemaBuilder();
        if (! AllowedUsers::view() && $schema->hasColumn(AllowedUsers::VIEW, 'id')) {
            throw new RuntimeException('Set HARMONY_ALLOWED_USERS to "'.AllowedUsers::VIEW.'". Rust and Go follow that view, but PHP doesn\'t without the setting.');
        }

        $key = $model->getQualifiedKeyName();
        $allowed = fn ($users) => AllowedUsers::view() ? AllowedUsers::only($users) : $users;
        $php = fn () => $allowed($model->newQuery());
        $others = fn () => $allowed($model->newQueryWithoutScopes())
            ->when($schema->hasColumn($model->getTable(), 'deleted_at'), fn ($users) => $users->whereNull('deleted_at'));

        $same = true;
        foreach (['Only PHP lets' => [$php(), $others()], 'Only Rust and Go let' => [$others(), $php()]] as $who => [$in, $out]) {
            $extra = $in->whereNotIn($key, $out->select($key));
            if ($count = (clone $extra)->count()) {
                $same = false;
                $ids = $extra->orderBy($key)->limit(20)->pluck($model->getKeyName())->implode(', ');
                $this->components->error("{$who} these users in: {$ids}".($count > 20 ? ' and '.($count - 20).' more' : ''));
            }
        }
        if (! $same) {
            return self::FAILURE;
        }

        $this->components->info("{$php()->count()} of {$model->newQueryWithoutScopes()->count()} users may log in, and PHP, Rust and Go agree on them.");

        return self::SUCCESS;
    }
}
