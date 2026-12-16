<?php

use App\Models\User;
use Illuminate\Support\Str;

it('logs in, returns the user and rotates the session id and CSRF token', function () {
    $user = User::factory()->create(['email' => 'ada@example.test', 'password' => TEST_PASSWORD]);
    $cookie = (string) config('session.cookie');
    $oldId = Str::random(40);
    $oldToken = Str::random(40);

    // A session id and CSRF token that existed before login (e.g. planted by an attacker).
    $response = $this->withSession(['_token' => $oldToken])
        ->withCookie($cookie, $oldId)
        ->postJson('/api/login', ['email' => 'ada@example.test', 'password' => TEST_PASSWORD]);

    $response->assertOk()->assertExactJson(['data' => [
        'id' => $user->id,
        'name' => $user->name,
        'email' => 'ada@example.test',
        'role' => 'customer',
    ]]);
    $this->assertAuthenticatedAs($user, 'web');

    $newId = $response->getCookie($cookie)?->getValue();
    expect($newId)->not->toBeNull()
        ->and($newId)->not->toBe($oldId)
        ->and(session()->token())->not->toBe($oldToken);
});

it('answers 401 INVALID_CREDENTIALS for a wrong password and stays logged out', function () {
    User::factory()->create(['email' => 'ada@example.test', 'password' => TEST_PASSWORD]);

    $this->postJson('/api/login', ['email' => 'ada@example.test', 'password' => 'wrong-password'])
        ->assertUnauthorized()
        ->assertExactJson(['error' => [
            'code' => 'INVALID_CREDENTIALS',
            'message' => 'The email or password is wrong.',
        ]]);

    $this->assertGuest('web');
});

it('gives an unknown email the same 401 as a wrong password', function () {
    $this->postJson('/api/login', ['email' => 'nobody@example.test', 'password' => TEST_PASSWORD])
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'INVALID_CREDENTIALS')
        ->assertJsonPath('error.message', 'The email or password is wrong.');
});

it('accepts the email in any case', function () {
    $user = User::factory()->create(['email' => 'ada@example.test', 'password' => TEST_PASSWORD]);

    $this->postJson('/api/login', ['email' => ' ADA@Example.Test ', 'password' => TEST_PASSWORD])
        ->assertOk()
        ->assertJsonPath('data.id', $user->id);
});

it('answers 422 with field errors when the password is missing', function () {
    $this->postJson('/api/login', ['email' => 'ada@example.test'])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertJsonStructure(['error' => ['fields' => ['password']]]);
});

it('answers 422, not 500, when the email is not a string', function () {
    $this->postJson('/api/login', ['email' => ['ada@example.test'], 'password' => TEST_PASSWORD])
        ->assertUnprocessable()
        ->assertJsonStructure(['error' => ['fields' => ['email']]]);
});

it('refuses with 400 SESSION_REQUIRED when the request is not from the SPA origin', function () {
    User::factory()->create(['email' => 'ada@example.test', 'password' => TEST_PASSWORD]);

    $this->flushHeaders()
        ->postJson('/api/login', ['email' => 'ada@example.test', 'password' => TEST_PASSWORD])
        ->assertBadRequest()
        ->assertJsonPath('error.code', 'SESSION_REQUIRED');
});
