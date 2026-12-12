<?php

namespace LaravelHarmony;

enum UserIds: string
{
    case Number = 'number';
    case Uuid = 'uuid';
    case Ulid = 'ulid';

    /**
     * Whether a stored ID is written exactly as this kind of ID is.
     *
     * Databases are less strict: MySQL finds user 1 for "1abc", and PostgreSQL fails the query.
     */
    public function accepts(mixed $id): bool
    {
        return is_string($id) && match ($this) {
            self::Number => (int) $id > 0 && (string) (int) $id === $id,
            self::Uuid => preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $id) === 1,
            self::Ulid => preg_match('/^[0-7][0-9a-hjkmnp-tv-z]{25}$/iD', $id) === 1,
        };
    }
}
