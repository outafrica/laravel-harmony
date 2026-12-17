<?php

namespace LaravelHarmony;

use Closure;
use Illuminate\Database\Query\Builder;

class DatabaseSessionHandler extends SessionHandler
{
    public function __construct(
        protected Closure $connection,
        protected string $table,
        protected int $lifetime,
    ) {}

    protected function fetch(string $id): ?string
    {
        return $this->query()
            ->where('id', $id)
            ->where('last_activity', '>=', time() - $this->lifetime)
            ->value('payload');
    }

    protected function create(string $id, string $payload, ?string $userId): void
    {
        $this->query()->upsert([['id' => $id] + $this->row($payload, $userId)], ['id']);
    }

    protected function update(string $id, string $payload, ?string $userId): void
    {
        $this->query()->where('id', $id)->update($this->row($payload, $userId));
    }

    public function destroy(string $id): bool
    {
        $this->query()->where('id', $id)->delete();

        return true;
    }

    public function gc(int $max_lifetime): int
    {
        return $this->query()->where('last_activity', '<', time() - $this->lifetime)->delete();
    }

    /** @return array<string, mixed> */
    protected function row(string $payload, ?string $userId): array
    {
        return [
            'payload' => $payload,
            'user_id' => $userId,
            'ip_address' => request()->ip(),
            'user_agent' => mb_substr((string) request()->userAgent(), 0, 500),
            'last_activity' => time(),
        ];
    }

    /** @return Builder */
    protected function query()
    {
        return ($this->connection)()->table($this->table)->useWritePdo();
    }
}
