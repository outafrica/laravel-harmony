<?php

namespace LaravelHarmony;

use Laravel\Sanctum\PersonalAccessToken;

/** Refuses the Sanctum tokens of users who may not log in. Keeps the app's own rule about tokens, if it has one. */
class AllowedTokens
{
    /** @var callable|null */
    protected $rule;

    public function __construct(?callable $rule = null)
    {
        $this->rule = $rule;
    }

    /** @param PersonalAccessToken $token */
    public function __invoke($token, bool $isValid): bool
    {
        return ($this->rule ? ($this->rule)($token, $isValid) : $isValid) && AllowedUsers::includes($token->tokenable);
    }
}
