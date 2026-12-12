<?php

namespace Laravel\Fortify;

use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class LoginRateLimiter
{
    /**
     * The login rate limiter instance.
     *
     * @var \Illuminate\Cache\RateLimiter
     */
    protected $limiter;

    /**
     * Create a new login rate limiter instance.
     *
     * @param  \Illuminate\Cache\RateLimiter  $limiter
     * @return void
     */
    public function __construct(RateLimiter $limiter)
    {
        $this->limiter = $limiter;
    }

    /**
     * Get the number of attempts for the given key.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return mixed
     */
    public function attempts(Request $request)
    {
        return $this->limiter->attempts($this->throttleKey($request));
    }

    /**
     * Determine if the user has too many failed login attempts.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return bool
     */
    public function tooManyAttempts(Request $request)
    {
        return $this->limiter->tooManyAttempts($this->throttleKey($request), 5);
    }

    /**
     * Increment the login attempts for the user.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return void
     */
    public function increment(Request $request)
    {
        $this->limiter->hit($this->throttleKey($request), 60);
    }

    /**
     * Determine the number of seconds until logging in is available again.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return int
     */
    public function availableIn(Request $request)
    {
        return $this->limiter->availableIn($this->throttleKey($request));
    }

    /**
     * Clear the login locks for the given user credentials.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return void
     */
    public function clear(Request $request)
    {
        $this->limiter->clear($this->throttleKey($request));
    }

    /**
     * Get the throttle key for the given request, for use by the application's login rate limiter.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return string
     */
    public function throttleKeyFor(Request $request)
    {
        return $this->throttleKey($request);
    }

    /**
     * Get the throttle key for the given request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return string
     */
    protected function throttleKey(Request $request)
    {
        $username = $request->input(Fortify::username());

        [$cachedUsername, $key] = $request->attributes->get('fortify.login_throttle_key', [null, null]);

        if ($key === null || $cachedUsername !== $username) {
            $user = $this->resolveUser($request);

            $key = $user
                ? 'user:'.$user->getAuthIdentifier().'|'.$request->ip()
                : Str::transliterate(Str::lower(is_string($username) ? $username : '').'|'.$request->ip());

            // Hash the key so the username / user ID and IP address are not
            // written to the cache (or recorded by cache instrumentation)
            // in plain text. A keyed hash prevents guessing a username and
            // IP pair and looking the resulting key up in the cache.
            $key = hash_hmac('sha256', $key, (string) config('app.key'));

            $request->attributes->set('fortify.login_throttle_key', [$username, $key]);
        }

        return $key;
    }

    /**
     * Resolve the user the given login request refers to.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Contracts\Auth\Authenticatable|null
     */
    protected function resolveUser(Request $request)
    {
        $username = $request->input(Fortify::username());

        $guard = app(StatefulGuard::class);

        if (! is_string($username) || $username === '' || ! method_exists($guard, 'getProvider')) {
            return null;
        }

        try {
            return $guard->getProvider()->retrieveByCredentials([
                Fortify::username() => config('fortify.lowercase_usernames') ? Str::lower($username) : $username,
            ]);
        } catch (QueryException) {
            return null;
        }
    }
}
