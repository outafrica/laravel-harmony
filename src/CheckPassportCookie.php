<?php

namespace LaravelHarmony;

use Closure;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Laravel\Passport\Passport;
use Throwable;

/**
 * Drops Passport's own cookie, from CreateFreshApiToken, unless the shared session is still logged in as its user.
 *
 * That cookie says who the user is without looking at the session, and Rust and Go don't remove it
 * at logout. So without this, it would keep working after a logout there.
 */
class CheckPassportCookie
{
    public function __construct(protected Encrypter $encrypter) {}

    /** @return mixed The response */
    public function handle(Request $request, Closure $next)
    {
        // Passport ignores its cookie when there is a token in the header.
        if ($request->cookies->has(Passport::cookie()) && ! $request->bearerToken() && ! $this->isLoggedIn($request)) {
            $request->cookies->remove(Passport::cookie());
        }

        return $next($request);
    }

    /** Cookies are still encrypted here, because this also has to protect routes that never decrypt them. */
    protected function isLoggedIn(Request $request): bool
    {
        $session = Session::driver();
        $name = $session->getName();

        try {
            $token = $request->cookies->get(Passport::cookie());
            if (Passport::$decryptsCookies) {
                $token = CookieValuePrefix::remove($this->encrypter->decrypt($token, Passport::$unserializesCookies));
            }
            $owner = JWT::decode($token, new Key(Passport::tokenEncryptionKey($this->encrypter), 'HS256'))->sub;
            $id = CookieValuePrefix::validate($name, $this->encrypter->decrypt(
                $request->cookies->get($name), EncryptCookies::serialized($name),
            ), $this->encrypter->getAllKeys());
        } catch (Throwable) {
            return false; // A missing, damaged or expired cookie
        }

        $data = $session->isValidId($id) ? $session->getHandler()->read($id) : '';
        if ($data === '') {
            return false;
        }
        $data = config('session.encrypt') ? $this->encrypter->decrypt($data) : $data;
        $guard = Auth::guard('web');
        if (! $guard instanceof HarmonyGuard) {
            return false;
        }
        $user = $guard->userFromLogin(json_decode($data, true)['_auth']['web'] ?? null);

        return $user && (string) $user->getAuthIdentifier() === (string) $owner;
    }
}
