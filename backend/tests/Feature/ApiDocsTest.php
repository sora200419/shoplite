<?php

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Support\ErrorCode;
use App\Support\IdempotencyKey;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
| /docs/api and /docs/api.json. The document is generated from the routes and controllers, so these
| tests are mostly about its content: errors, keys, login, and whether real answers look the way the
| document says.
*/

/** GET as if APP_ENV were local (the docs are closed everywhere else, also in `testing`). */
function getAsLocal(string $uri): TestResponse
{
    app()->detectEnvironment(fn () => 'local');
    try {
        return test()->get($uri);
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
}

/** @return array<string, mixed> the OpenAPI document (generated once per test process) */
function apiDoc(): array
{
    static $doc = null;

    return $doc ??= getAsLocal('/docs/api.json')->assertOk()->json();
}

/** @return array<string, array<string, mixed>> operations by "METHOD /api/path" */
function operations(): array
{
    $operations = [];
    foreach (apiDoc()['paths'] as $path => $methods) {
        foreach ($methods as $method => $operation) {
            $operations[strtoupper($method).' /api'.$path] = $operation;
        }
    }

    return $operations;
}

/** @return array<string, RegisteredRoute> the routes of routes/api.php by "METHOD /api/path" */
function apiRoutes(): array
{
    $routes = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! Str::startsWith($route->uri(), 'api/')) {
            continue;
        }
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $routes["{$method} /{$route->uri()}"] = $route;
        }
    }

    return $routes;
}

function hasMiddleware(RegisteredRoute $route, string $prefix): bool
{
    return collect($route->gatherMiddleware())->contains(fn ($name) => is_string($name) && Str::startsWith($name, $prefix));
}

/** @return array<string, array<string, mixed>> header parameters by name */
function headerParameters(string $operation): array
{
    return collect(operations()[$operation]['parameters'] ?? [])->where('in', 'header')->keyBy('name')->all();
}

/**
 * What in $value does not match $schema. Strict: a field the schema does not name is an error too.
 * Knows only the keywords below, and reports any other, so nothing is skipped silently.
 *
 * @param  array<string, mixed>  $schema
 * @return list<string>
 */
function mismatches(mixed $value, array $schema, string $at = '$'): array
{
    if (isset($schema['$ref'])) {
        $name = Str::after($schema['$ref'], '#/components/schemas/');

        return mismatches($value, apiDoc()['components']['schemas'][$name] ?? ['missing schema' => $name], $at);
    }

    $known = ['type', 'properties', 'required', 'additionalProperties', 'items', 'enum', 'format', 'title', 'description'];
    if ($unknown = array_diff(array_keys($schema), $known)) {
        return ["{$at}: this test does not check ".implode(', ', $unknown)];
    }
    if (! isset($schema['type'])) {
        return ["{$at}: the document gives no type"];
    }

    $type = match (true) {
        $value === null => 'null',
        is_bool($value) => 'boolean',
        is_int($value) => 'integer',
        is_float($value) => 'number',
        is_string($value) => 'string',
        is_array($value) => 'array',
        default => 'object',
    };
    if (! in_array($type, (array) $schema['type'], true)) {
        return ["{$at}: is {$type}, documented as ".implode('|', (array) $schema['type'])];
    }

    $errors = [];
    if (isset($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
        $errors[] = "{$at}: ".json_encode($value).' is not one of the documented values';
    }
    if ($type === 'string' && ($schema['format'] ?? null) === 'date-time'
        && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $value) !== 1) {
        $errors[] = "{$at}: {$value} is not a date-time";
    }
    if ($type === 'array') {
        foreach ($value as $i => $item) {
            $errors = [...$errors, ...mismatches($item, $schema['items'] ?? [], "{$at}[{$i}]")];
        }
    }
    if ($type === 'object') {
        $fields = get_object_vars($value);
        foreach (array_diff($schema['required'] ?? [], array_keys($fields)) as $name) {
            $errors[] = "{$at}.{$name}: documented as always there, but missing";
        }
        foreach ($fields as $name => $field) {
            $property = $schema['properties'][$name] ?? $schema['additionalProperties'] ?? null;
            $errors = [...$errors, ...($property === null
                ? ["{$at}.{$name}: not in the document"]
                : mismatches($field, $property, "{$at}.{$name}"))];
        }
    }

    return $errors;
}

/** Asserts that a real answer has a documented status, body, error code and headers. */
function expectDocumented(TestResponse $response, int $status, string $operation, ?ErrorCode $code = null): void
{
    expect($response->getStatusCode())->toBe($status, "{$operation}: ".$response->getContent());
    $documented = operations()[$operation]['responses'][$status] ?? null;
    expect($documented)->not->toBeNull("{$operation} does not document {$status}");

    $schema = $documented['content']['application/json']['schema'] ?? null;
    if ($schema === null) {
        expect($response->getContent())->toBe('', "{$operation} {$status}: documented without a body");
    } else {
        expect(mismatches(json_decode((string) $response->getContent()), $schema))->toBe([], "{$operation} {$status}");
    }

    if ($code !== null) {
        expect($response->json('error.code'))->toBe($code->value)
            ->and($documented['x-error-codes'])->toContain($code->value);
    }
    foreach (['Retry-After', 'Idempotent-Replayed'] as $header) {
        if ($response->headers->has($header)) {
            expect($documented['headers'] ?? [])->toHaveKey($header);
        }
        if ($documented['headers'][$header]['required'] ?? false) {
            expect($response->headers->has($header))->toBeTrue("{$operation} {$status}: no {$header} header");
        }
    }
}

it('documents exactly the routes of routes/api.php', function () {
    $documented = array_keys(operations());
    $registered = array_keys(apiRoutes());

    expect($registered)->not->toBeEmpty()
        ->and(array_values(array_diff($registered, $documented)))->toBe([], 'routes missing from the document')
        ->and(array_values(array_diff($documented, $registered)))->toBe([], 'documented, but not a route');
});

it('explains the CSRF cookie, which is not a route of routes/api.php, on the first page', function () {
    expect(apiDoc()['info']['description'])->toContain('/sanctum/csrf-cookie')->toContain('X-XSRF-TOKEN')->toContain('XSRF-TOKEN');
    $this->get('/sanctum/csrf-cookie')->assertNoContent()->assertCookie('XSRF-TOKEN', encrypted: false);
});

it('describes every error with the one error envelope', function () {
    $checked = 0;
    foreach (operations() as $name => $operation) {
        foreach ($operation['responses'] as $status => $response) {
            if ($status < 400) {
                continue;
            }
            expect($response['content']['application/json']['schema'] ?? null)->toBe(['$ref' => '#/components/schemas/ApiError'], "{$name} {$status}")
                ->and($response['x-error-codes'] ?? [])->not->toBeEmpty("{$name} {$status}");
            foreach ($response['x-error-codes'] as $code) {
                expect($response['description'])->toContain("`{$code}`: ");
            }
            $checked++;
        }
    }
    expect($checked)->toBeGreaterThan(count(operations()));

    $error = apiDoc()['components']['schemas']['ApiError']['properties']['error'];
    expect(array_keys($error['properties']))->toBe(['code', 'message', 'fields'])
        ->and($error['required'])->toBe(['code', 'message'])
        ->and(apiDoc()['components'])->not->toHaveKey('responses'); // Laravel's default error answers
});

it('lists exactly the error codes of the ErrorCode enum', function () {
    expect(apiDoc()['components']['schemas']['ErrorCode']['enum'])->toBe(array_column(ErrorCode::cases(), 'value'))
        ->and(apiDoc()['components']['schemas']['ApiError']['properties']['error']['properties']['code'])
        ->toBe(['$ref' => '#/components/schemas/ErrorCode']);
});

it('lists what can go wrong when ordering, paying and logging in', function (string $operation, array $errors) {
    $documented = collect(operations()[$operation]['responses'])
        ->filter(fn ($response, $status) => $status >= 400)->map(fn ($response) => $response['x-error-codes'])->all();

    expect($documented)->toBe($errors);
})->with([
    'place' => ['POST /api/orders', [
        400 => ['IDEMPOTENCY_KEY_REQUIRED'],
        401 => ['UNAUTHENTICATED'],
        409 => ['INSUFFICIENT_STOCK'],
        419 => ['CSRF_TOKEN_MISMATCH'],
        422 => ['CART_EMPTY', 'VALIDATION_FAILED'],
        429 => ['TOO_MANY_ATTEMPTS'],
    ]],
    'pay' => ['POST /api/orders/{order}/pay', [
        400 => ['IDEMPOTENCY_KEY_REQUIRED'],
        401 => ['UNAUTHENTICATED'],
        404 => ['NOT_FOUND'],
        409 => ['ORDER_NOT_PENDING'],
        419 => ['CSRF_TOKEN_MISMATCH'],
        422 => ['IDEMPOTENCY_KEY_REUSED'],
        429 => ['TOO_MANY_ATTEMPTS'],
    ]],
    'login' => ['POST /api/login', [
        400 => ['SESSION_REQUIRED'],
        401 => ['INVALID_CREDENTIALS'],
        419 => ['CSRF_TOKEN_MISMATCH'],
        422 => ['VALIDATION_FAILED'],
        429 => ['TOO_MANY_ATTEMPTS'],
    ]],
]);

it('requires an Idempotency-Key for placing and paying, and nowhere else', function () {
    $with = array_keys(array_filter(operations(), fn ($operation, $name) => isset(headerParameters($name)['Idempotency-Key']), ARRAY_FILTER_USE_BOTH));
    expect($with)->toEqualCanonicalizing(['POST /api/orders', 'POST /api/orders/{order}/pay']);

    foreach ($with as $name) {
        $parameter = headerParameters($name)['Idempotency-Key'];
        expect($parameter['required'])->toBeTrue();
        foreach (['a', (string) Str::uuid(), str_repeat('x', 64), 'A_b-9', '', str_repeat('x', 65), 'a b', 'ключ', 'a.b'] as $key) {
            // `D`: like JSON Schema, where $ matches only at the very end.
            expect(preg_match("/{$parameter['schema']['pattern']}/D", $key))->toBe(preg_match(IdempotencyKey::PATTERN, $key), "key '{$key}'");
        }
    }
});

it('marks the session cookie on the routes that need a login, and only there', function () {
    foreach (apiRoutes() as $name => $route) {
        expect(operations()[$name]['security'] ?? null)
            ->toBe(hasMiddleware($route, 'auth:') ? [['session' => []]] : [], $name);
    }

    $scheme = apiDoc()['components']['securitySchemes']['session'];
    expect($scheme['type'])->toBe('apiKey')->and($scheme['in'])->toBe('cookie')
        ->and($scheme['name'])->toBe(config('session.cookie'));
});

it('documents the CSRF header and 419 on every write, and only there', function () {
    foreach (array_keys(apiRoutes()) as $name) {
        $writes = ! Str::startsWith($name, 'GET ');
        expect(headerParameters($name)['X-XSRF-TOKEN']['required'] ?? false)->toBe($writes, $name)
            ->and(isset(operations()[$name]['responses'][419]))->toBe($writes, $name);
    }
});

it('documents 429 with Retry-After on every rate limited route, and only there', function () {
    foreach (apiRoutes() as $name => $route) {
        $response = operations()[$name]['responses'][429] ?? null;
        expect($response !== null)->toBe(hasMiddleware($route, 'throttle:'), $name);
        if ($response !== null) {
            expect($response['headers']['Retry-After']['required'])->toBeTrue()
                ->and($response['headers']['Retry-After']['schema']['type'])->toBe('integer');
        }
    }
});

it('describes real account answers', function () {
    $register = 'POST /api/register';
    expectDocumented($this->postJson('/api/register', validRegistration()), 201, $register);
    // A real next request loads the user again; here the guard would still hold the one just
    // created, and Laravel answers 201 for a resource of a model created in this process.
    app('auth')->forgetGuards();
    expectDocumented($this->getJson('/api/user'), 200, 'GET /api/user');
    expectDocumented($this->postJson('/api/logout'), 204, 'POST /api/logout');
    app('auth')->forgetGuards();
    expectDocumented($this->getJson('/api/user'), 401, 'GET /api/user', ErrorCode::Unauthenticated);
    expectDocumented($this->postJson('/api/register', validRegistration()), 422, $register, ErrorCode::ValidationFailed);

    $login = 'POST /api/login';
    $wrong = ['email' => 'ada@example.test', 'password' => 'wrong-password'];
    expectDocumented($this->postJson('/api/login', ['password' => TEST_PASSWORD] + $wrong), 200, $login);
    expectDocumented($this->postJson('/api/login', ['email' => 'ada@example.test']), 422, $login, ErrorCode::ValidationFailed);
    foreach (range(1, 3) as $i) {
        expectDocumented($this->postJson('/api/login', $wrong), 401, $login, ErrorCode::InvalidCredentials);
    }
    expectDocumented($this->postJson('/api/login', $wrong), 429, $login, ErrorCode::TooManyAttempts);

    $this->flushHeaders();
    expectDocumented($this->postJson('/api/login', ['email' => 'bob@example.test', 'password' => 'x']), 400, $login, ErrorCode::SessionRequired);
    expectDocumented($this->postJson('/api/register', validRegistration(['email' => 'bob@example.test'])), 400, $register, ErrorCode::SessionRequired);
});

it('describes real catalogue answers, with and without the optional fields', function () {
    $full = Product::factory()->create(['description' => 'With a description']);
    $full->image_key = 'products/5e0d0000-0000-4000-8000-000000000001.webp';
    $full->save();
    $bare = Product::factory()->create(['description' => null]);

    $list = $this->getJson('/api/products');
    expectDocumented($list, 200, 'GET /api/products');
    expect($list->json('data'))->toHaveCount(2);
    foreach ([$full, $bare] as $product) {
        expectDocumented($this->getJson("/api/products/{$product->id}"), 200, 'GET /api/products/{product}');
    }
    expectDocumented($this->getJson('/api/products?page=0'), 422, 'GET /api/products', ErrorCode::ValidationFailed);
    expectDocumented($this->getJson('/api/products/999999'), 404, 'GET /api/products/{product}', ErrorCode::NotFound);
});

it('describes real cart, order and payment answers', function () {
    $this->travelTo(Carbon::parse('2026-03-02 10:00:00'));
    Mail::fake();
    signIn(User::factory()->create());
    $product = Product::factory()->create(['stock' => 10]);
    $scarce = Product::factory()->create(['stock' => 1]);
    [$cart, $set, $place, $pay, $cancel] = ['GET /api/cart', 'PUT /api/cart/items/{product}', 'POST /api/orders', 'POST /api/orders/{order}/pay', 'POST /api/orders/{order}/cancel'];

    // Cart
    expectDocumented(setCart($product, 2), 200, $set);
    $shown = $this->getJson('/api/cart');
    expectDocumented($shown, 200, $cart);
    expect($shown->json('data.items'))->toHaveCount(1);
    expectDocumented(setCart($product, 100), 422, $set, ErrorCode::ValidationFailed);
    expectDocumented($this->putJson('/api/cart/items/999999', ['quantity' => 1]), 404, $set, ErrorCode::NotFound);

    // Placing
    expectDocumented($this->postJson('/api/orders'), 400, $place, ErrorCode::IdempotencyKeyRequired);
    $placed = placeOrder('order-1');
    expectDocumented($placed, 201, $place);
    expect($placed->json('data.items'))->toHaveCount(1);
    expectDocumented(placeOrder('order-1'), 200, $place);
    expectDocumented(placeOrder('order-2'), 422, $place, ErrorCode::CartEmpty);
    setCart($scarce, 1)->assertOk();
    $scarce->newQuery()->whereKey($scarce->id)->update(['stock' => 0]);
    expectDocumented(placeOrder('order-3'), 409, $place, ErrorCode::InsufficientStock);
    $scarce->delete();
    expectDocumented(placeOrder('order-4'), 422, $place, ErrorCode::ValidationFailed);
    expectDocumented($this->deleteJson("/api/cart/items/{$scarce->id}"), 200, 'DELETE /api/cart/items/{product}');

    // Paying and cancelling
    $id = (int) $placed->json('data.id');
    setCart($product, 1)->assertOk();
    $second = (int) placeOrder('order-5')->assertCreated()->json('data.id');
    $payWith = fn (int $order, array $headers) => $this->postJson("/api/orders/{$order}/pay", [], $headers);
    expectDocumented($payWith($id, []), 400, $pay, ErrorCode::IdempotencyKeyRequired);
    expectDocumented($payWith($id, ['Idempotency-Key' => 'pay-1']), 200, $pay);
    $replay = $payWith($id, ['Idempotency-Key' => 'pay-1'])->assertHeader('Idempotent-Replayed', 'true');
    expectDocumented($replay, 200, $pay);
    expectDocumented($payWith($id, ['Idempotency-Key' => 'pay-2']), 409, $pay, ErrorCode::OrderNotPending);
    expectDocumented($payWith($second, ['Idempotency-Key' => 'pay-1']), 422, $pay, ErrorCode::IdempotencyKeyReused);
    expectDocumented($payWith(999999, ['Idempotency-Key' => 'pay-3']), 404, $pay, ErrorCode::NotFound);
    expectDocumented($this->postJson("/api/orders/{$id}/cancel"), 409, $cancel, ErrorCode::OrderNotPending);
    expectDocumented($this->postJson("/api/orders/{$second}/cancel"), 200, $cancel);

    // Reading: one paid and one cancelled order, so every optional field is seen with a value
    expectDocumented($this->getJson('/api/orders'), 200, 'GET /api/orders');
    expectDocumented($this->getJson("/api/orders/{$id}"), 200, 'GET /api/orders/{order}');
    expectDocumented($this->getJson('/api/orders/999999'), 404, 'GET /api/orders/{order}', ErrorCode::NotFound);
    expect(Order::count())->toBe(2);

    $attempts = 0;
    do {
        $response = $this->postJson("/api/orders/{$second}/cancel");
    } while ($response->getStatusCode() === 200 && ++$attempts < 20);
    expectDocumented($response, 429, $cancel, ErrorCode::TooManyAttempts);
});

it('describes real admin answers', function () {
    Storage::fake('s3');
    $uploads = 'POST /api/admin/uploads';
    $form = ['content_type' => 'image/png', 'size' => 1000];

    signIn(User::factory()->create());
    expectDocumented($this->postJson('/api/admin/uploads', $form), 403, $uploads, ErrorCode::Forbidden);

    signIn(User::factory()->admin()->create());
    expectDocumented($this->postJson('/api/admin/uploads', $form), 201, $uploads);
    expectDocumented($this->postJson('/api/admin/uploads', ['size' => 0]), 422, $uploads, ErrorCode::ValidationFailed);

    $created = $this->postJson('/api/admin/products', ['name' => 'Mug', 'price_cents' => 900, 'stock' => 2]);
    expectDocumented($created, 201, 'POST /api/admin/products');
    $url = '/api/admin/products/'.$created->json('data.id');
    expectDocumented($this->patchJson($url, ['name' => 'Cup']), 200, 'PATCH /api/admin/products/{product}');
    expectDocumented($this->patchJson($url, ['stock' => 5]), 422, 'PATCH /api/admin/products/{product}', ErrorCode::ValidationFailed);
    expectDocumented($this->postJson("{$url}/stock", ['delta' => 3]), 200, 'POST /api/admin/products/{product}/stock');
    expectDocumented($this->postJson("{$url}/stock", ['delta' => -9]), 409, 'POST /api/admin/products/{product}/stock', ErrorCode::InsufficientStock);
    expectDocumented($this->deleteJson($url), 204, 'DELETE /api/admin/products/{product}');
    expectDocumented($this->deleteJson($url), 404, 'DELETE /api/admin/products/{product}', ErrorCode::NotFound);

    config(['filesystems.disks.s3.endpoint' => 'http://127.0.0.1:1', 'filesystems.disks.s3.retries' => 0]);
    Storage::forgetDisk('s3');
    $withImage = ['name' => 'Mug', 'price_cents' => 900, 'stock' => 2, 'image_key' => 'products/5e0d0000-0000-4000-8000-000000000001.webp'];
    expectDocumented($this->postJson('/api/admin/products', $withImage), 503, 'POST /api/admin/products', ErrorCode::StorageUnavailable);
});

it('is closed outside the local environment', function (string $uri) {
    $this->get($uri)->assertForbidden();
    app()->detectEnvironment(fn () => 'production');
    $this->get($uri)->assertForbidden();
    // Also for a logged-in admin.
    signIn(User::factory()->admin()->create());
    $this->get($uri)->assertForbidden();
})->with(['/docs/api', '/docs/api.json']);

it('shows a page that pins the viewer, without "Try it" and developer tools', function () {
    $html = (string) getAsLocal('/docs/api')->assertOk()->getContent();

    preg_match_all('#<(?:script|link)\b[^>]*https?://[^>]*>#', $html, $tags);
    expect($tags[0])->toHaveCount(2);
    foreach ($tags[0] as $tag) {
        expect($tag)->toContain('https://unpkg.com/@stoplight/elements@8.4.2/')
            ->toMatch('/integrity="sha384-[A-Za-z0-9+\/]{64}"/')
            ->toContain('crossorigin="anonymous"')
            // Deferred, the viewer never gets the document and the page stays blank.
            ->not->toContain('defer');
    }
    expect($html)->toContain('hideTryIt="true"')
        ->not->toContain('_scramble')
        ->not->toContain('tryItCredentialsPolicy');
});
