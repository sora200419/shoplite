<?php

use App\Enums\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;

it('registers a customer, logs them in and returns 201 with the user', function () {
    $response = $this->postJson('/api/register', validRegistration());

    $user = User::sole();
    $response->assertCreated()->assertExactJson(['data' => [
        'id' => $user->id,
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.test',
        'role' => 'customer',
    ]]);
    expect($user->role)->toBe(Role::Customer);
    $this->assertAuthenticatedAs($user, 'web');
});

it('ignores a role sent by the client', function () {
    $this->postJson('/api/register', validRegistration(['role' => 'admin']))
        ->assertCreated()
        ->assertJsonPath('data.role', 'customer');

    expect(User::sole()->role)->toBe(Role::Customer);
});

it('stores the email trimmed and lower-case', function () {
    $this->postJson('/api/register', validRegistration(['email' => '  Ada@Example.TEST ']))
        ->assertCreated()
        ->assertJsonPath('data.email', 'ada@example.test');
});

it('refuses an email that is already taken in another case with 422', function () {
    User::factory()->create(['email' => 'ada@example.test']);

    $this->postJson('/api/register', validRegistration(['email' => 'ADA@example.test']))
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertJsonPath('error.fields.email.0', 'The email has already been taken.');

    expect(User::count())->toBe(1);
    $this->assertGuest('web');
});

it('refuses a short password with 422 and field errors', function () {
    $this->postJson('/api/register', validRegistration(['password' => 'short1', 'password_confirmation' => 'short1']))
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertJsonPath('error.message', 'The given data was invalid.')
        ->assertJsonStructure(['error' => ['fields' => ['password']]]);

    expect(User::count())->toBe(0);
});

it('refuses a password confirmation that does not match with 422', function () {
    $this->postJson('/api/register', validRegistration(['password_confirmation' => 'something-else-9']))
        ->assertUnprocessable()
        ->assertJsonStructure(['error' => ['fields' => ['password']]]);

    expect(User::count())->toBe(0);
});

it('answers 422, not 500, when a parallel registration takes the email first', function () {
    // Recreates the race deterministically: this request has already passed the unique rule,
    // then another request inserts the same email just before this insert runs. The unique
    // index rejects the insert. (scripts/smoke-auth.sh fires 10 real concurrent requests.)
    User::creating(function (User $user) {
        DB::table('users')->insert([
            'name' => 'Parallel request',
            'email' => $user->email,
            'password' => 'not-a-real-hash',
            'role' => 'customer',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    $this->postJson('/api/register', validRegistration())
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertJsonPath('error.fields.email.0', 'The email has already been taken.');

    expect(User::count())->toBe(1);
    $this->assertGuest('web');
});

it('refuses with 400 SESSION_REQUIRED when the request is not from the SPA origin', function () {
    $this->flushHeaders()
        ->postJson('/api/register', validRegistration())
        ->assertBadRequest()
        ->assertExactJson(['error' => [
            'code' => 'SESSION_REQUIRED',
            'message' => 'Send this request from the ShopLite web app, so a session can be started.',
        ]]);

    expect(User::count())->toBe(0);
});
