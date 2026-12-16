<?php

use App\Models\User;

it('answers 401 UNAUTHENTICATED in the error envelope on /api/user when logged out', function () {
    $this->getJson('/api/user')
        ->assertUnauthorized()
        ->assertExactJson(['error' => [
            'code' => 'UNAUTHENTICATED',
            'message' => 'You are not logged in.',
        ]]);
});

it('returns the logged-in user on /api/user', function () {
    $user = User::factory()->create(['email' => 'ada@example.test']);

    $this->actingAs($user)
        ->getJson('/api/user')
        ->assertOk()
        ->assertExactJson(['data' => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => 'ada@example.test',
            'role' => 'customer',
        ]]);
});

it('logs out with 204, after which /api/user answers 401', function () {
    User::factory()->create(['email' => 'ada@example.test', 'password' => TEST_PASSWORD]);
    $this->postJson('/api/login', ['email' => 'ada@example.test', 'password' => TEST_PASSWORD])->assertOk();
    $this->getJson('/api/user')->assertOk();

    $this->postJson('/api/logout')->assertNoContent();

    $this->assertGuest('web');
    // A real request starts a fresh app; in a test the sanctum guard would keep the user it
    // resolved on the earlier /api/user call, so drop the resolved guards as a new request would.
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/user')->assertUnauthorized();
});

it('answers 401 on logout when nobody is logged in', function () {
    $this->postJson('/api/logout')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

it('answers 404 NOT_FOUND in the error envelope for an unknown API route', function () {
    $this->getJson('/api/does-not-exist')
        ->assertNotFound()
        ->assertExactJson(['error' => ['code' => 'NOT_FOUND', 'message' => 'Not found.']]);
});

it('uses the error envelope for /api itself and for upper-case /API paths', function (string $path) {
    $this->postJson($path)
        ->assertNotFound()
        ->assertExactJson(['error' => ['code' => 'NOT_FOUND', 'message' => 'Not found.']]);
})->with(['/api', '/API/login', '/Api/user']);

it('answers 405 METHOD_NOT_ALLOWED in the error envelope for a wrong method', function () {
    $this->getJson('/api/login')
        ->assertMethodNotAllowed()
        ->assertJsonPath('error.code', 'METHOD_NOT_ALLOWED');
});
