<?php

namespace Laravel\Fortify\Tests;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Laravel\Fortify\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;

class TwoFactorAuthenticationProviderTest extends OrchestraTestCase
{
    public function test_a_used_code_cannot_be_replayed_for_the_same_secret()
    {
        $provider = new TwoFactorAuthenticationProvider(new FixedTimestepGoogle2FA, new Repository(new ArrayStore));

        $this->assertTrue($provider->verify('first-secret', '123456'));
        $this->assertFalse($provider->verify('first-secret', '123456'));
    }

    public function test_a_code_used_by_one_secret_does_not_block_the_same_digits_for_another_secret()
    {
        $provider = new TwoFactorAuthenticationProvider(new FixedTimestepGoogle2FA, new Repository(new ArrayStore));

        $this->assertTrue($provider->verify('first-secret', '123456'));
        $this->assertTrue($provider->verify('second-secret', '123456'));
    }
}

/**
 * Accepts "123456" for every secret in time step 100, unless that step was
 * already used, so two secrets can share the same digits deterministically.
 */
class FixedTimestepGoogle2FA extends Google2FA
{
    public function verifyKeyNewer($secret, $key, $oldTimestamp, $window = null, $timestamp = null)
    {
        if ($key !== '123456') {
            return false;
        }

        return $oldTimestamp !== null && $oldTimestamp >= 100 ? false : 100;
    }
}
