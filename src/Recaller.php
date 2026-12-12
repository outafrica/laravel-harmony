<?php

namespace LaravelHarmony;

use Illuminate\Auth\Recaller as BaseRecaller;

/**
 * The "remember me" cookie as Laravel Rust and Go write it, in JSON.
 *
 * Their 0.3 releases leave out "expires", and their next releases require it. Once this package
 * needs those, refuse a cookie without it here too.
 */
class Recaller extends BaseRecaller
{
    /** Leaves out the parent's constructor, which would try to unserialize the cookie. */
    public function __construct(mixed $cookie, protected UserIds $userIds)
    {
        $data = is_string($cookie) ? json_decode($cookie, true) : null;
        $this->recaller = is_array($data) ? $data : [];
    }

    public function id()
    {
        return $this->recaller['id'];
    }

    public function token()
    {
        return $this->recaller['token'];
    }

    public function hash()
    {
        return $this->recaller['fingerprint'];
    }

    public function valid()
    {
        $data = $this->recaller;

        return $this->userIds->accepts($data['id'] ?? null)
            && is_string($data['token'] ?? null) && $data['token'] !== ''
            && is_string($data['fingerprint'] ?? null)
            && (! array_key_exists('expires', $data) || (is_int($data['expires']) && $data['expires'] > time()));
    }
}
