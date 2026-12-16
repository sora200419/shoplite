<?php

use App\Enums\Role;
use App\Models\User;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    // M1 has no admin endpoint yet (M2 adds the product admin). This stand-in route uses the
    // same middleware the real ones will use; the guard under test is the `admin` Gate.
    Route::middleware(['api', 'auth:sanctum', 'can:admin'])
        ->get('/api/test/admin-only', fn () => response()->json(['ok' => true]));
});

it('answers 403 FORBIDDEN to a customer on an admin route', function () {
    $this->actingAs(User::factory()->create())
        ->getJson('/api/test/admin-only')
        ->assertForbidden()
        ->assertExactJson(['error' => [
            'code' => 'FORBIDDEN',
            'message' => 'You are not allowed to do this.',
        ]]);
});

it('lets an admin through an admin route', function () {
    $this->actingAs(User::factory()->admin()->create())
        ->getJson('/api/test/admin-only')
        ->assertOk()
        ->assertExactJson(['ok' => true]);
});

it('answers 401 to a guest on an admin route', function () {
    $this->getJson('/api/test/admin-only')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
});

it('keeps role out of mass assignment', function () {
    $user = User::create([
        'name' => 'Mallory',
        'email' => 'mallory@example.test',
        'password' => TEST_PASSWORD,
        'role' => 'admin',
    ]);

    expect($user->fresh()?->role)->toBe(Role::Customer);
});
