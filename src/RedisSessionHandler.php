<?php

namespace LaravelHarmony;

use Closure;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\Connections\PredisConnection;

/** Redis removes idle sessions itself, so there is nothing to collect. */
class RedisSessionHandler extends SessionHandler
{
    public const PREFIX = 'harmony_session:';

    public function __construct(protected Closure $connection, protected int $lifetime) {}

    /**
     * Rust and Go must find the same keys and values, so leave out the app's own key prefix,
     * serializer and compression.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function plainConfig(array $config, string $connection): array
    {
        $changes = ['prefix', 'serializer', 'compression', 'compression_level'];
        foreach (['options', $connection] as $section) {
            $config[$section] = array_diff_key($config[$section] ?? [], array_flip($changes));
        }
        if (isset($config[$connection]['options'])) {
            $config[$connection]['options'] = array_diff_key($config[$connection]['options'], array_flip($changes));
        }

        return $config;
    }

    protected function fetch(string $id): ?string
    {
        $payload = $this->redis()->get(self::PREFIX.$id);

        return is_string($payload) ? $payload : null;
    }

    protected function create(string $id, string $payload, ?string $userId): void
    {
        $this->redis()->setex(self::PREFIX.$id, $this->lifetime, $payload);
    }

    protected function update(string $id, string $payload, ?string $userId): void
    {
        $this->redis()->set(self::PREFIX.$id, $payload, 'EX', $this->lifetime, 'XX');
    }

    public function destroy(string $id): bool
    {
        $this->redis()->del(self::PREFIX.$id);

        return true;
    }

    public function gc(int $max_lifetime): int
    {
        return 0;
    }

    /** @return PhpRedisConnection|PredisConnection */
    protected function redis()
    {
        return ($this->connection)();
    }
}
