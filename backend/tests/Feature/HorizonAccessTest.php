<?php

use App\Models\User;

/*
| The Horizon dashboard (/horizon) is for admins only, in every environment, even with APP_ENV
| local, where Horizon's own default lets everyone in (App\Providers\HorizonServiceProvider).
*/

it('refuses guests', function () {
    $this->get('/horizon')->assertForbidden();
    $this->getJson('/horizon/api/stats')->assertForbidden();
});

it('refuses customers', function () {
    signIn(User::factory()->create());

    $this->get('/horizon')->assertForbidden();
    $this->getJson('/horizon/api/stats')->assertForbidden();
});

it('lets admins in', function () {
    signIn(User::factory()->admin()->create());

    $this->get('/horizon')->assertOk();
});

it('stays closed to customers with APP_ENV local', function () {
    app()->detectEnvironment(fn () => 'local');
    signIn(User::factory()->create());

    $this->get('/horizon')->assertForbidden();
});
