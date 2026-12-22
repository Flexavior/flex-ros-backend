<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class HashingConfigurationTest extends TestCase
{
    public function test_default_password_hasher_is_argon2id(): void
    {
        $this->assertSame('argon2id', config('hashing.driver'));

        $hash = Hash::make('password');
        $this->assertStringStartsWith('$argon2id$', $hash);
        $this->assertTrue(Hash::check('password', $hash));
    }

    public function test_bcrypt_hashes_still_verify(): void
    {
        $legacy = Hash::driver('bcrypt')->make('password');
        $this->assertStringStartsWith('$2y$', $legacy);
        $this->assertTrue(Hash::check('password', $legacy));
    }
}