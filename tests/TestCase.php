<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Throwaway keys per run: no key is committed, and CI has no .env.
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'identity.signing_key' => base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())),
        ]);
    }
}
