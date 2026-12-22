<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Hash Driver
    |--------------------------------------------------------------------------
    |
    | MSS-CRM uses Argon2id for password hashing (OWASP / NIST-aligned default).
    | Existing bcrypt hashes remain valid; rehash_on_login upgrades on sign-in.
    |
    | Supported: "bcrypt", "argon", "argon2id"
    |
    */

    'driver' => env('HASH_DRIVER', 'argon2id'),

    'bcrypt' => [
        'rounds' => env('BCRYPT_ROUNDS', 12),
        'verify' => env('HASH_VERIFY', false),
        'limit' => env('BCRYPT_LIMIT', null),
    ],

    'argon' => [
        'memory' => env('ARGON_MEMORY', 65536),
        'threads' => env('ARGON_THREADS', 1),
        'time' => env('ARGON_TIME', 4),
        // false = accept legacy bcrypt on Hash::check until rows are rehashed (login/seed).
        'verify' => env('HASH_VERIFY', false),
    ],

    'rehash_on_login' => true,

];