<?php

namespace Laravel\Fortify\Tests;

use Database\Factories\UserFactory;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Sleep;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\LoginRateLimiter;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Orchestra\Testbench\Attributes\RequiresLaravel;
use Orchestra\Testbench\Attributes\WithMigration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

#[WithMigration]
class AuthenticatedSessionControllerTest extends OrchestraTestCase
{
    use RefreshDatabase;

    public function test_the_login_view_is_returned()
    {
        Fortify::loginView(fn () => 'hello world');

        $response = $this->get('/login');

        $response->assertStatus(200);
        $response->assertSeeText('hello world');
    }

    #[TestWith([null])]
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_user_can_authenticate(?bool $remember)
    {
        $this->assertUserCanBeAuthenticated($remember);
    }

    #[TestWith([null])]
    #[TestWith([true])]
    #[TestWith([false])]
    #[RequiresLaravel('>=13.4.0')]
    public function test_user_can_authenticate_using_failed_on_unknown_fields(?bool $remember)
    {
        FormRequest::failOnUnknownFields();

        $this->assertUserCanBeAuthenticated($remember);
    }

    protected function assertUserCanBeAuthenticated(?bool $remember = null)
    {
        User::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
        ]);

        $response = $this->withoutExceptionHandling()->post('/login', array_filter([
            'email' => 'taylor@laravel.com',
            'password' => 'secret',
            'remember' => $remember,
        ]));

        $response->assertRedirect('/home');
    }

    #[DefineEnvironment('withoutTwoFactorAuthentication')]
    public function test_custom_authentication_callback_is_timeboxed_using_the_configured_duration()
    {
        User::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
        ]);

        Fortify::authenticateUsing(function (Request $request) {
            $user = User::where('email', $request->email)->first();

            if ($user && Hash::check($request->password, $user->password)) {
                return $user;
            }
        });

        $this->beforeApplicationDestroyed(fn () => Fortify::$authenticateUsingCallback = null);

        config(['auth.timebox_duration' => 1_000_000]);
        Sleep::fake();

        $this->post('/login', [
            'email' => 'nobody@laravel.com',
            'password' => 'secret',
        ])->assertSessionHasErrors('email');

        Sleep::assertSlept(fn ($duration) => $duration->totalMicroseconds > 900_000);

        Sleep::fake();

        $this->post('/login', [
            'email' => 'taylor@laravel.com',
            'password' => 'secret',
        ])->assertRedirect('/home');

        Sleep::assertNeverSlept();
    }

    public function test_validation_exception_returned_on_failure()
    {
        User::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
        ]);

        $response = $this->post('/login', [
            'email' => 'taylor@laravel.com',
            'password' => 'password',
        ]);

        $response->assertStatus(302);
        $response->assertSessionHasErrors(['email']);
    }

    public function test_login_attempts_are_throttled()
    {
        foreach (range(1, 5) as $attempt) {
            $this->postJson('/login', [
                'email' => 'taylor@laravel.com',
                'password' => 'secret',
            ])->assertStatus(422);
        }

        $response = $this->postJson('/login', [
            'email' => 'taylor@laravel.com',
            'password' => 'secret',
        ]);

        $response->assertStatus(429);
        $response->assertJsonValidationErrors(['email']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_login_attempts_are_throttled_per_user(bool $twoFactor)
    {
        $this->assertLoginAttemptsAreThrottledPerUser($twoFactor);
    }

    #[DefineEnvironment('withLoginLimiter')]
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_published_login_limiter_throttles_attempts_per_user(bool $twoFactor)
    {
        require_once __DIR__.'/../stubs/FortifyServiceProvider.php';

        (new \App\Providers\FortifyServiceProvider($this->app))->boot();

        $this->assertLoginAttemptsAreThrottledPerUser($twoFactor);
    }

    protected function assertLoginAttemptsAreThrottledPerUser(bool $twoFactor)
    {
        if (! $twoFactor) {
            $this->withoutTwoFactorAuthentication($this->app);
        }

        Auth::provider('normalizing', fn ($app, $config) => new class($app['hash'], $config['model']) extends EloquentUserProvider
        {
            public function retrieveByCredentials(array $credentials)
            {
                return parent::retrieveByCredentials(str_replace("\u{200B}", '', $credentials));
            }
        });

        config(['auth.providers.users.driver' => 'normalizing']);

        User::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
        ]);

        foreach (range(1, 5) as $attempt) {
            $this->postJson('/login', [
                'email' => 'tay'.str_repeat("\u{200B}", $attempt).'lor@laravel.com',
                'password' => 'wrong',
            ])->assertStatus(422);
        }

        foreach (['wrong', 'secret'] as $password) {
            $this->postJson('/login', [
                'email' => "taylor@\u{200B}laravel.com",
                'password' => $password,
            ])->assertStatus(429);
        }

        $this->assertGuest();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_login_attempts_are_throttled_when_authenticating_with_a_custom_callback(bool $twoFactor)
    {
        if (! $twoFactor) {
            $this->withoutTwoFactorAuthentication($this->app);
        }

        config(['fortify.username' => 'login']);

        Auth::provider('without-login-column', fn ($app, $config) => new class($app['hash'], $config['model']) extends EloquentUserProvider
        {
            public function retrieveByCredentials(array $credentials)
            {
                throw_if(array_key_exists('login', $credentials), new QueryException('testing', 'select', [], new \Exception('Unknown column [login].')));

                return parent::retrieveByCredentials($credentials);
            }
        });

        config(['auth.providers.users.driver' => 'without-login-column']);

        Fortify::authenticateUsing(function (Request $request) {
            $user = User::where('email', $request->login)
                ->orWhere('name', $request->login)
                ->first();

            return $user && Hash::check($request->password, $user->password) ? $user : null;
        });

        $this->beforeApplicationDestroyed(fn () => Fortify::$authenticateUsingCallback = null);

        User::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
        ]);

        $this->postJson('/login', ['login' => 'taylor@laravel.com', 'password' => 'secret'])->assertSuccessful();

        Auth::guard()->logout();

        foreach (range(1, 5) as $attempt) {
            $this->postJson('/login', ['login' => 'taylor', 'password' => 'wrong'])->assertStatus(422);
        }

        $this->postJson('/login', ['login' => 'taylor', 'password' => 'secret'])->assertStatus(429);

        $this->assertGuest();
    }

    protected function withLoginLimiter($app)
    {
        $app['config']->set('fortify.limiters.login', 'login');
    }

    #[DataProvider('usernameProvider')]
    public function test_cant_bypass_throttle_with_special_characters(string $username, string $expectedResult)
    {
        $loginRateLimiter = new LoginRateLimiter(
            app(RateLimiter::class)
        );

        $reflection = new \ReflectionClass($loginRateLimiter);
        $method = $reflection->getMethod('throttleKey');
        $method->setAccessible(true);

        $request = Request::create('/login', 'POST', ['email' => $username], server: ['REMOTE_ADDR' => '192.168.0.1']);

        $key = $method->invoke($loginRateLimiter, $request);

        self::assertSame(
            hash_hmac('sha256', $expectedResult.'|192.168.0.1', (string) config('app.key')),
            $key
        );
        self::assertStringNotContainsString($expectedResult, $key);
        self::assertStringNotContainsString('192.168.0.1', $key);
    }

    public static function usernameProvider(): array
    {
        return [
            'lowercase special characters' => ['ⓣⓔⓢⓣ@ⓛⓐⓡⓐⓥⓔⓛ.ⓒⓞⓜ', 'test@laravel.com'],
            'uppercase special characters' => ['ⓉⒺⓈⓉ@ⓁⒶⓇⒶⓋⒺⓁ.ⒸⓄⓂ', 'test@laravel.com'],
            'special character numbers' => ['test⑩⓸③@laravel.com', 'test1043@laravel.com'],
            'default email' => ['test@laravel.com', 'test@laravel.com'],
        ];
    }

    public function test_the_user_can_logout_of_the_application()
    {
        $user = UserFactory::new()->create();

        $response = $this->actingAs($user)->post('/logout');

        $response->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_the_user_can_logout_of_the_application_using_json_request()
    {
        $user = UserFactory::new()->create();

        $response = $this->actingAs($user)->postJson('/logout');

        $response->assertStatus(204);
        $this->assertGuest();
    }

    public function test_case_insensitive_usernames_can_be_used()
    {
        app('config')->set('fortify.lowercase_usernames', true);

        User::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
        ]);

        $response = $this->withoutExceptionHandling()->post('/login', [
            'email' => 'TAYLOR@LARAVEL.COM',
            'password' => 'secret',
        ]);

        $response->assertRedirect('/home');
    }

    public function test_users_can_logout(): void
    {
        $user = User::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
        ]);
        Event::fake([Logout::class]);

        $response = $this->actingAs($user)->post('/logout');

        $response->assertRedirect();
        $this->assertGuest();
        Event::assertDispatched(fn (Logout $logout) => $logout->user->is($user));
    }

    public function test_must_be_authenticated_to_logout(): void
    {
        Event::fake([Logout::class]);

        $response = $this->post('/logout');

        $response->assertRedirect();
        $this->assertGuest();
        Event::assertNotDispatched(Logout::class);
    }
}
