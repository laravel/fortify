<?php

namespace Laravel\Fortify\Tests;

use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Laravel\Fortify\Fortify;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Orchestra\Testbench\Attributes\WithConfig;
use Orchestra\Testbench\Attributes\WithMigration;
use PHPUnit\Framework\Attributes\DataProvider;

#[WithMigration]
class ConfirmablePasswordControllerTest extends OrchestraTestCase
{
    use RefreshDatabase;

    protected $user;

    protected function afterRefreshingDatabase()
    {
        $this->user = TestConfirmPasswordUser::forceCreate([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
            'password' => bcrypt('secret'),
        ]);
    }

    public function test_the_confirm_password_view_is_returned()
    {
        Fortify::confirmPasswordView(fn () => 'hello world');

        $response = $this->withoutExceptionHandling()->actingAs($this->user)->get(
            '/user/confirm-password'
        );

        $response->assertStatus(200);
        $response->assertSeeText('hello world');
    }

    public function test_password_can_be_confirmed()
    {
        $this->freezeSecond();

        $response = $this->withoutExceptionHandling()
            ->actingAs($this->user)
            ->withSession(['url.intended' => 'http://foo.com/bar'])
            ->post(
                '/user/confirm-password',
                ['password' => 'secret']
            );

        $response->assertSessionHas('auth.password_confirmed_at', Date::now()->unix());
        $response->assertRedirect('http://foo.com/bar');
    }

    public function test_password_confirmation_can_fail_with_an_invalid_password()
    {
        $response = $this->withoutExceptionHandling()
            ->actingAs($this->user)
            ->withSession(['url.intended' => 'http://foo.com/bar'])
            ->post(
                '/user/confirm-password',
                ['password' => 'invalid']
            );

        $response->assertSessionHasErrors(['password']);
        $response->assertSessionMissing('auth.password_confirmed_at');
        $response->assertRedirect();
        $this->assertNotEquals($response->getTargetUrl(), 'http://foo.com/bar');
    }

    public function test_password_confirmation_can_fail_without_a_password()
    {
        $response = $this->withoutExceptionHandling()
            ->actingAs($this->user)
            ->withSession(['url.intended' => 'http://foo.com/bar'])
            ->post(
                '/user/confirm-password',
                ['password' => null]
            );

        $response->assertSessionHasErrors(['password']);
        $response->assertSessionMissing('auth.password_confirmed_at');
        $response->assertRedirect();
        $this->assertNotEquals($response->getTargetUrl(), 'http://foo.com/bar');
    }

    #[DataProvider('invalidPasswordInputProvider')]
    public function test_password_confirmation_can_fail_with_invalid_input(array $input)
    {
        $response = $this->actingAs($this->user)
            ->withSession(['url.intended' => 'http://foo.com/bar'])
            ->post('/user/confirm-password', $input);

        $response->assertSessionHasErrors(['password']);
        $response->assertSessionMissing('auth.password_confirmed_at');
        $response->assertRedirect();
        $this->assertNotEquals($response->getTargetUrl(), 'http://foo.com/bar');
    }

    public function test_password_confirmation_can_be_customized()
    {
        $this->freezeSecond();

        Fortify::$confirmPasswordsUsingCallback = function () {
            return true;
        };

        $response = $this->withoutExceptionHandling()
            ->actingAs($this->user)
            ->withSession(['url.intended' => 'http://foo.com/bar'])
            ->post(
                '/user/confirm-password',
                ['password' => 'invalid']
            );

        $response->assertSessionHas('auth.password_confirmed_at', Date::now()->unix());
        $response->assertRedirect('http://foo.com/bar');

        Fortify::$confirmPasswordsUsingCallback = null;
    }

    public function test_password_confirmation_can_be_customized_and_fail_without_password()
    {
        $this->freezeSecond();

        Fortify::$confirmPasswordsUsingCallback = function () {
            return true;
        };

        $response = $this->withoutExceptionHandling()
            ->actingAs($this->user)
            ->withSession(['url.intended' => 'http://foo.com/bar'])
            ->post(
                '/user/confirm-password',
                ['password' => null]
            );

        $response->assertSessionHas('auth.password_confirmed_at', Date::now()->unix());
        $response->assertRedirect('http://foo.com/bar');

        Fortify::$confirmPasswordsUsingCallback = null;
    }

    public function test_password_can_be_confirmed_with_json()
    {
        $response = $this->actingAs($this->user)
            ->postJson(
                '/user/confirm-password',
                ['password' => 'secret']
            );

        $response->assertStatus(201);
    }

    #[DataProvider('invalidPasswordInputProvider')]
    public function test_password_confirmation_can_fail_with_json(array $input)
    {
        $response = $this->actingAs($this->user)
            ->postJson('/user/confirm-password', $input);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('password');
        $response->assertSessionMissing('auth.password_confirmed_at');
    }

    public function test_password_confirmation_is_rate_limited()
    {
        for ($i = 0; $i < 6; $i++) {
            $this->actingAs($this->user)
                ->postJson('/user/confirm-password', ['password' => 'invalid'])
                ->assertStatus(422);
        }

        $this->actingAs($this->user)
            ->postJson('/user/confirm-password', ['password' => 'secret'])
            ->assertStatus(429);
    }

    #[DefineEnvironment('withConfirmPasswordLimiter')]
    public function test_password_confirmation_rate_limiter_can_be_configured()
    {
        for ($i = 0; $i < 2; $i++) {
            $this->actingAs($this->user)
                ->postJson('/user/confirm-password', ['password' => 'invalid'])
                ->assertStatus(422);
        }

        $this->actingAs($this->user)
            ->postJson('/user/confirm-password', ['password' => 'invalid'])
            ->assertStatus(429);
    }

    protected function withConfirmPasswordLimiter($app)
    {
        $app['config']->set('fortify.limiters.confirm-password', '2,1');
    }

    public static function invalidPasswordInputProvider(): array
    {
        return [
            'missing password' => [[]],
            'null password' => [['password' => null]],
            'empty password' => [['password' => '']],
            'incorrect password' => [['password' => 'invalid']],
            'empty array' => [['password' => []]],
            'array' => [['password' => ['secret']]],
            'associative array' => [['password' => ['password' => 'secret']]],
            'nested array' => [['password' => [['secret']]]],
            'boolean true' => [['password' => true]],
            'boolean false' => [['password' => false]],
            'integer' => [['password' => 123]],
            'float' => [['password' => 1.23]],
        ];
    }

    #[WithConfig('auth.password_timeout', 120)]
    public function test_password_confirmation_status_has_been_confirmed()
    {
        Carbon::setTestNow();

        $response = $this->withoutExceptionHandling()
            ->actingAs($this->user)
            ->withSession(['auth.password_confirmed_at' => now()->subMinute(1)->unix()])
            ->get(
                '/user/confirmed-password-status',
            );

        $response->assertOk()
            ->assertJson(['confirmed' => true])
            ->assertHeader('X-Retry-After', 60);
    }

    #[WithConfig('auth.password_timeout', 120)]
    public function test_password_confirmation_status_has_expired()
    {
        Carbon::setTestNow();

        $response = $this->withoutExceptionHandling()
            ->actingAs($this->user)
            ->withSession(['auth.password_confirmed_at' => now()->subMinutes(10)->unix()])
            ->get(
                '/user/confirmed-password-status',
            );

        $response->assertOk()
            ->assertJson(['confirmed' => false])
            ->assertHeaderMissing('X-Retry-After');
    }

    #[WithConfig('auth.password_timeout', 120)]
    public function test_password_confirmation_status_has_not_confirmed()
    {
        Carbon::setTestNow();

        $response = $this->withoutExceptionHandling()
            ->actingAs($this->user)
            ->get(
                '/user/confirmed-password-status',
            );

        $response->assertOk()
            ->assertJson(['confirmed' => false])
            ->assertHeaderMissing('X-Retry-After');
    }

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);

        $app['config']->set([
            'auth.providers.users.model' => TestConfirmPasswordUser::class,
        ]);
    }
}

class TestConfirmPasswordUser extends User
{
    protected $table = 'users';
}
