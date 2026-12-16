<?php

use App\Support\ApiError;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Sanctum SPA auth: /api requests whose Origin or Referer is a stateful domain
        // (SANCTUM_STATEFUL_DOMAINS, set in docker-compose.yml) get the session cookie and the
        // CSRF check. See docs/SECURITY.md.
        $middleware->statefulApi();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // /api, /api/... and near misses such as /API/login (routes are case-sensitive, so those
        // 404) all count as API requests, so none of them falls back to Laravel's default JSON.
        $isApi = fn (Request $request): bool => preg_match('#^api(/|$)#i', $request->path()) === 1;

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $isApi($request) || $request->expectsJson(),
        );
        // One error envelope for every /api error; codes are listed in app/Support/ErrorCode.php.
        $exceptions->render(
            fn (Throwable $e, Request $request) => $isApi($request) ? ApiError::fromException($e) : null,
        );
    })->create();
