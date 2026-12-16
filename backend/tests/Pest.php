<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
| Every Pest test in tests/Feature runs on Laravel's TestCase, inside a transaction that is
| rolled back afterwards. Tests run on MySQL (database shoplite_test), set in phpunit.xml.
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/** A test-only password for test accounts. */
const TEST_PASSWORD = 'correct-horse-9';

/**
 * A valid registration body.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function validRegistration(array $overrides = []): array
{
    return array_merge([
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.test',
        'password' => TEST_PASSWORD,
        'password_confirmation' => TEST_PASSWORD,
    ], $overrides);
}
