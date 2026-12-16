<?php

use App\Models\User;

/*
| The login limit: 5 attempts per minute per (lower-case email, IP), then 429.
| These tests use the array cache (phpunit.xml); scripts/smoke-auth.sh repeats the check on the
| real stack, where the counter lives in Redis and is shared by all PHP-FPM workers.
*/

it('refuses the 6th attempt in a minute with 429 and Retry-After, even with the right password', function () {
    User::factory()->create(['email' => 'ada@example.test', 'password' => TEST_PASSWORD]);

    foreach (range(1, 5) as $attempt) {
        $this->postJson('/api/login', ['email' => 'ada@example.test', 'password' => 'wrong-password'])
            ->assertUnauthorized();
    }

    $response = $this->postJson('/api/login', ['email' => 'ada@example.test', 'password' => TEST_PASSWORD]);

    $response->assertTooManyRequests()->assertExactJson(['error' => [
        'code' => 'TOO_MANY_ATTEMPTS',
        'message' => 'Too many attempts. Try again later.',
    ]]);
    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60);
    $this->assertGuest('web');
});

it('counts other spellings of the email and a trailing slash in the same bucket', function () {
    $attempts = [
        ['/api/login', 'ada@example.test'],
        ['/api/login/', 'ADA@example.test'],
        ['/api/login', ' Ada@Example.TEST '],
        ['/api/login/', 'ada@EXAMPLE.test'],
        ['/api/login', 'ada@example.test'],
    ];
    foreach ($attempts as [$path, $email]) {
        $this->postJson($path, ['email' => $email, 'password' => 'wrong-password'])->assertUnauthorized();
    }

    $this->postJson('/api/login/', ['email' => 'Ada@example.test', 'password' => 'wrong-password'])
        ->assertTooManyRequests();
});

it('keeps a separate bucket for another email from the same IP', function () {
    foreach (range(1, 6) as $attempt) {
        $this->postJson('/api/login', ['email' => 'ada@example.test', 'password' => 'wrong-password']);
    }

    $this->postJson('/api/login', ['email' => 'grace@example.test', 'password' => 'wrong-password'])
        ->assertUnauthorized();
});

it('lets the user try again once the minute has passed', function () {
    foreach (range(1, 6) as $attempt) {
        $this->postJson('/api/login', ['email' => 'ada@example.test', 'password' => 'wrong-password']);
    }
    $this->postJson('/api/login', ['email' => 'ada@example.test', 'password' => 'wrong-password'])
        ->assertTooManyRequests();

    $this->travel(61)->seconds();

    $this->postJson('/api/login', ['email' => 'ada@example.test', 'password' => 'wrong-password'])
        ->assertUnauthorized();
});
