<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

it('reports healthy on /up', function () {
    $this->get('/up')->assertOk();
});

it('runs the test suite against real MySQL, not SQLite', function () {
    // Row locks (SELECT ... FOR UPDATE) only mean something on MySQL; SQLite ignores them.
    // The database name also proves tests never touch the dev database "shoplite".
    expect(DB::connection()->getDriverName())->toBe('mysql')
        ->and(DB::connection()->getDatabaseName())->toBe('shoplite_test')
        ->and(DB::selectOne('select 1 as ok')->ok)->toBe(1);
});

it('runs queued jobs in-process and keeps mail in memory, whatever the container sets', function () {
    // docker-compose sets QUEUE_CONNECTION=redis and MAIL_MAILER=smtp for the app (phpunit.xml).
    expect(config('queue.default'))->toBe('sync')
        ->and(config('mail.default'))->toBe('array');
});

it('uses Redis databases separate from dev', function () {
    // Dev uses Redis databases 0 (default) and 1 (cache); tests use 2 and 3.
    expect((int) config('database.redis.default.database'))->toBe(2)
        ->and((int) config('database.redis.cache.database'))->toBe(3)
        ->and(Redis::connection()->ping())->toBeTruthy();
});
