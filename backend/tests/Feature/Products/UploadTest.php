<?php

use App\Models\User;
use App\Support\ProductImages;
use Illuminate\Support\Facades\Storage;

/*
| The upload form is a signed S3 POST policy: storage refuses any file whose key, Content-Type or
| size breaks its conditions. These tests read the policy the API signs; the real refusals by
| SeaweedFS are checked by scripts/smoke-products.sh.
*/

beforeEach(function () {
    // Fixed test values, so the result does not depend on the machine's .env.
    config([
        'filesystems.disks.s3_public.endpoint' => 'http://localhost:8333',
        'filesystems.disks.s3_public.bucket' => 'shoplite',
        'filesystems.disks.s3_public.key' => 'test-access-key',
        'filesystems.disks.s3_public.secret' => 'test-secret-key',
    ]);
    Storage::forgetDisk('s3_public');
});

/**
 * @return array{expiration: string, conditions: list<mixed>}
 */
function signedPolicy(array $form): array
{
    return json_decode(base64_decode($form['fields']['Policy']), true, flags: JSON_THROW_ON_ERROR);
}

it('signs an upload form with a server-chosen key, the exact type and the size limit', function () {
    $form = $this->actingAs(User::factory()->admin()->create())
        ->postJson('/api/admin/uploads', ['content_type' => 'image/png', 'size' => 1234])
        ->assertCreated()
        ->json();

    expect($form['key'])->toMatch('#^products/[0-9a-f-]{36}\.png$#')
        ->and($form['url'])->toBe('http://localhost:8333/shoplite')
        ->and($form['fields']['key'])->toBe($form['key'])
        ->and($form['fields']['Content-Type'])->toBe('image/png')
        ->and($form['max_bytes'])->toBe(ProductImages::MAX_BYTES)
        ->and($form['expires_in'])->toBe(300);

    $policy = signedPolicy($form);
    expect($policy['conditions'])
        ->toContain(['bucket' => 'shoplite'])
        ->toContain(['eq', '$key', $form['key']])
        ->toContain(['eq', '$Content-Type', 'image/png'])
        ->toContain(['content-length-range', 1, ProductImages::MAX_BYTES]);

    $secondsLeft = strtotime($policy['expiration']) - time();
    expect($secondsLeft)->toBeGreaterThan(280)->toBeLessThanOrEqual(300);
});

it('gives every upload a new key and ignores a key sent by the client', function () {
    $admin = User::factory()->admin()->create();
    $send = fn () => $this->actingAs($admin)->postJson('/api/admin/uploads', [
        'content_type' => 'image/jpeg',
        'size' => 10,
        'key' => 'products/chosen-by-client.jpg',
    ])->assertCreated()->json('key');

    $first = $send();
    $second = $send();

    expect($first)->not->toBe($second)
        ->and($first)->toEndWith('.jpg')
        ->and($first)->not->toContain('chosen-by-client');
});

it('refuses a type that is not an allowed image, or a file over 2 MB', function (array $body, string $field) {
    $this->actingAs(User::factory()->admin()->create())
        ->postJson('/api/admin/uploads', $body)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field, 'error.fields');
})->with([
    'html' => [['content_type' => 'text/html', 'size' => 10], 'content_type'],
    'svg (can carry scripts)' => [['content_type' => 'image/svg+xml', 'size' => 10], 'content_type'],
    'too big' => [['content_type' => 'image/png', 'size' => ProductImages::MAX_BYTES + 1], 'size'],
    'empty' => [['content_type' => 'image/png', 'size' => 0], 'size'],
]);
