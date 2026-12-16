<?php

use App\Enums\Role;
use App\Models\User;

it('promotes an existing user to admin, whatever the case of the email', function () {
    $user = User::factory()->create(['email' => 'ada@example.test']);

    $this->artisan('shoplite:make-admin', ['email' => 'ADA@example.test'])
        ->expectsOutputToContain('ada@example.test is now an admin.')
        ->assertSuccessful();

    expect($user->fresh()?->role)->toBe(Role::Admin);
});

it('fails with a non-zero exit code for an unknown email', function () {
    $this->artisan('shoplite:make-admin', ['email' => 'nobody@example.test'])
        ->expectsOutputToContain('No user with the email nobody@example.test.')
        ->assertFailed();

    expect(User::count())->toBe(0);
});

it('leaves an admin as it is and succeeds', function () {
    $user = User::factory()->admin()->create(['email' => 'ada@example.test']);

    $this->artisan('shoplite:make-admin', ['email' => 'ada@example.test'])
        ->expectsOutputToContain('is already an admin')
        ->assertSuccessful();

    expect($user->fresh()?->role)->toBe(Role::Admin);
});
