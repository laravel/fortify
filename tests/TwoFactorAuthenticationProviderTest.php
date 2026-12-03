<?php

namespace Laravel\Fortify\Tests;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Laravel\Fortify\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;

class TwoFactorAuthenticationProviderTest extends OrchestraTestCase
{
    public function test_code_cannot_be_verified_twice()
    {
        $engine = new Google2FA;
        $provider = new TwoFactorAuthenticationProvider($engine, new Repository(new ArrayStore));
        $secret = $engine->generateSecretKey();
        $code = $engine->oathTotp($secret, $engine->getTimestamp() + 1);

        $this->assertTrue($provider->verify($secret, $code));
        $this->assertFalse($provider->verify($secret, $code));
    }

    public function test_code_used_by_one_user_is_still_accepted_for_another()
    {
        $engine = new class extends Google2FA
        {
            public function oathTotp($secret, $counter)
            {
                return $counter === $this->getTimestamp() ? '123456' : '000000';
            }
        };

        $provider = new TwoFactorAuthenticationProvider($engine, new Repository(new ArrayStore));

        $this->assertTrue($provider->verify($engine->generateSecretKey(), '123456'));
        $this->assertTrue($provider->verify($engine->generateSecretKey(), '123456'));
    }

    public function test_valid_code_is_accepted_when_cache_store_fails()
    {
        $engine = new Google2FA;
        $provider = new TwoFactorAuthenticationProvider($engine, new Repository(new class extends ArrayStore
        {
            public function get($key)
            {
                throw new RuntimeException('Cache unavailable');
            }

            public function put($key, $value, $seconds)
            {
                throw new RuntimeException('Cache unavailable');
            }
        }));
        $secret = $engine->generateSecretKey();

        $this->assertTrue($provider->verify($secret, $engine->getCurrentOtp($secret)));
        $this->assertFalse($provider->verify($secret, 'invalid'));
    }
}
