<?php

namespace LaravelHarmony;

use Illuminate\Auth\Recaller as BaseRecaller;

/**
 * The "remember me" cookie as Laravel Rust and Go write it, in JSON. Their 0.3 releases leave out
 * "expires", so this package's middleware adds it in both.
 */
class Recaller extends BaseRecaller
{
    /** @var array<mixed> The decoded cookie, or an empty array. */
    protected array $data;

    /** Leaves out the parent's constructor, which would try to unserialize the cookie. */
    public function __construct(mixed $cookie, protected UserIds $userIds)
    {
        $data = is_string($cookie) ? json_decode($cookie, true) : null;
        $this->data = is_array($data) ? $data : [];
    }

    public function id()
    {
        return $this->data['id'];
    }

    public function token()
    {
        return $this->data['token'];
    }

    public function hash()
    {
        return $this->data['fingerprint'];
    }

    public function valid()
    {
        $data = $this->data;

        return $this->userIds->accepts($data['id'] ?? null)
            && is_string($data['token'] ?? null) && $data['token'] !== ''
            && is_string($data['fingerprint'] ?? null)
            && is_int($data['expires'] ?? null) && $data['expires'] > time();
    }
}
