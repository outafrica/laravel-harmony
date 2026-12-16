<?php

namespace LaravelHarmony;

use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Laravel's session guard, storing a login and its "remember me" cookie as Laravel Rust and Go do.
 *
 * Every request checks the fingerprint against the user's current password hash,
 * so a session that holds only a user ID logs nobody in.
 */
class HarmonyGuard extends SessionGuard
{
    public const LOGIN_KEY = '_auth.web';

    public const ID_KEY = '_auth.web.id';

    public const FINGERPRINT_KEY = '_auth.web.fingerprint';

    public const REMEMBER_COOKIE = 'remember_web';

    /** Signed with a user's ID in place of an empty password hash. Rust and Go use the same text. */
    public const NO_PASSWORD = 'harmony-no-password:';

    /** @var list<string> */
    protected array $fingerprintKeys = [];

    protected UserIds $userIds = UserIds::Number;

    protected bool $checked = false;

    /** @param list<string> $keys The current key first, then previous ones */
    public function setFingerprintKeys(array $keys): void
    {
        $this->fingerprintKeys = $keys;
    }

    public function setUserIds(UserIds $userIds): void
    {
        $this->userIds = $userIds;
    }

    public function getName()
    {
        return self::ID_KEY;
    }

    public function getRecallerName()
    {
        return self::REMEMBER_COOKIE;
    }

    public function user()
    {
        if (! $this->loggedOut && is_null($this->user) && ! $this->checked) {
            $this->checked = true;
            $this->rejectInvalidLogin();
        }

        return parent::user();
    }

    public function id()
    {
        return $this->user()?->getAuthIdentifier();
    }

    public function login(Authenticatable $user, $remember = false)
    {
        // The app may have found this user itself, without asking whether they may log in.
        // When they may not, the session's earlier login still has to be checked before user() returns it.
        if ($this->provider->retrieveById($user->getAuthIdentifier())) {
            $this->checked = true;
            parent::login($user, $remember);
        }
    }

    public function logoutOtherDevices(#[\SensitiveParameter] $password)
    {
        parent::logoutOtherDevices($password);

        if ($this->user) {
            $this->passwordChanged($this->user);
        }
    }

    /** Signs this session again when its own user changes their password. Their other sessions end. */
    public function passwordChanged(Authenticatable $user): void
    {
        $id = (string) $user->getAuthIdentifier();
        if ((string) $this->user?->getAuthIdentifier() !== $id || $this->session->get(self::ID_KEY) !== $id) {
            return;
        }

        $this->session->put(self::FINGERPRINT_KEY, $this->fingerprint($user, $this->fingerprintKeys[0]));
        if ($this->recaller()) {
            $this->queueRecallerCookie($user);
        }
    }

    protected function updateSession($id)
    {
        parent::updateSession((string) $id);

        $user = $this->provider->retrieveById($id);
        $this->session->put(self::FINGERPRINT_KEY, $this->fingerprint($user, $this->fingerprintKeys[0]));
    }

    protected function clearUserDataFromStorage()
    {
        parent::clearUserDataFromStorage();

        $this->session->remove(self::LOGIN_KEY);
    }

    protected function rejectInvalidLogin(): void
    {
        $login = $this->session->get(self::LOGIN_KEY);

        if ($login === null) {
            return;
        }

        if (! $user = $this->userFromLogin($login)) {
            $this->session->invalidate();
            $this->session->regenerateToken();
            $this->forgetRecaller();

            return;
        }

        // Laravel's AuthenticateSession and Sanctum compare this copy of the password with the user's.
        // It is the previous user's after someone else logs in through Rust or Go, which don't know it.
        // The signature was just checked against the current password, so this login may replace it.
        $copy = 'password_hash_'.$this->name;
        if ($this->session->has($copy)) {
            $this->session->put($copy, $this->hashPasswordForCookie($user->getAuthPassword()));
        }
    }

    /** The user of a login stored in a session, if its signature matches their current password. */
    public function userFromLogin(mixed $login): ?Authenticatable
    {
        if (! is_array($login) || ! is_string($login['fingerprint'] ?? null) || ! $this->userIds->accepts($login['id'] ?? null)) {
            return null;
        }

        $user = $this->provider->retrieveById($login['id']);

        return $user
            && (string) $user->getAuthIdentifier() === $login['id']
            && $this->fingerprintMatches($user, $login['fingerprint']) ? $user : null;
    }

    protected function recaller()
    {
        $cookie = $this->request?->cookies->get(self::REMEMBER_COOKIE);

        return $cookie ? new Recaller($cookie, $this->userIds) : null;
    }

    protected function userFromRecaller($recaller)
    {
        if ($this->recallAttempted) {
            return;
        }
        $this->recallAttempted = true;

        $user = $recaller->valid() ? $this->provider->retrieveByToken($recaller->id(), $recaller->token()) : null;
        $this->viaRemember = $user
            && (string) $user->getAuthIdentifier() === $recaller->id()
            && $this->fingerprintMatches($user, $recaller->hash());

        if (! $this->viaRemember) {
            $this->forgetRecaller();

            return;
        }

        // Laravel's AuthenticateSession reads the password's hash from this cookie, in PHP's own format.
        $this->request->cookies->set(self::REMEMBER_COOKIE, implode('|', [
            $recaller->id(), $recaller->token(), $this->hashPasswordForCookie($user->getAuthPassword()),
        ]));

        return $user;
    }

    protected function queueRecallerCookie(Authenticatable $user)
    {
        $this->getCookieJar()->queue($this->createRecaller(json_encode([
            'id' => (string) $user->getAuthIdentifier(),
            'token' => $user->getRememberToken(),
            'fingerprint' => $this->fingerprint($user, $this->fingerprintKeys[0]),
            'expires' => time() + $this->getRememberDuration() * 60,
        ])));
    }

    protected function forgetRecaller(): void
    {
        $this->recallAttempted = true;

        if ($this->recaller()) {
            $this->getCookieJar()->queue($this->getCookieJar()->forget(self::REMEMBER_COOKIE));
        }
    }

    protected function fingerprintMatches(Authenticatable $user, string $fingerprint): bool
    {
        foreach ($this->fingerprintKeys as $key) {
            if (hash_equals($this->fingerprint($user, $key), $fingerprint)) {
                return true;
            }
        }

        return false;
    }

    protected function fingerprint(Authenticatable $user, string $key): string
    {
        return hash_hmac('sha256', self::signedPassword($user), $key);
    }

    /**
     * What a login's signature covers: the password's hash, as Laravel Rust and Go sign it. Users without a
     * password would all share one signature, so they each get a value made from their ID. It is no bcrypt
     * hash, so no password matches it. Rust and Go use the same value.
     */
    public static function signedPassword(Authenticatable $user): string
    {
        $hash = (string) $user->getAuthPassword();

        return $hash !== '' ? $hash : self::NO_PASSWORD.$user->getAuthIdentifier();
    }
}
