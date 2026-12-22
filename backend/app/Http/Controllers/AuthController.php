<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\OpenApi\Fails;
use App\Support\ApiError;
use App\Support\ErrorCode;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * SPA authentication with Sanctum cookie sessions. The current user always comes from the
 * session, never from the request body.
 */
#[Group('Account', weight: 1)]
class AuthController extends Controller
{
    #[Endpoint(title: 'Register', description: 'Creates a customer account and logs it in.')]
    #[Fails(400, ErrorCode::SessionRequired)]
    public function register(RegisterRequest $request): JsonResponse
    {
        if (! $request->hasSession()) {
            return $this->sessionRequired();
        }

        $data = $request->validated();

        try {
            // Only these three fields; `role` is never taken from the request (and is not fillable).
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
            ]);
        } catch (UniqueConstraintViolationException) {
            // Two registrations for one email can both pass the unique rule at the same time.
            // The unique index on users.email lets only one insert win; the other gets the
            // same 422 as an ordinary duplicate instead of a 500.
            throw ValidationException::withMessages([
                'email' => __('validation.unique', ['attribute' => 'email']),
            ]);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return (new UserResource($user))->response()->setStatusCode(201);
    }

    #[Endpoint(title: 'Log in')]
    #[Fails(400, ErrorCode::SessionRequired)]
    #[Fails(401, ErrorCode::InvalidCredentials)]
    public function login(LoginRequest $request): JsonResponse
    {
        if (! $request->hasSession()) {
            return $this->sessionRequired();
        }

        if (! Auth::guard('web')->attempt($request->credentials())) {
            // Same answer for an unknown email and a wrong password.
            return ApiError::response(ErrorCode::InvalidCredentials, 'The email or password is wrong.', 401);
        }

        // New session id and new CSRF token after login, so neither can be planted beforehand
        // (session fixation, login CSRF). Auth::attempt already does this in Laravel 13
        // (SessionGuard::updateSession); doing it here too, as the Laravel docs do, keeps it
        // from depending on that internal. LoginTest checks the result.
        $request->session()->regenerate();

        /** @var User $user */
        $user = Auth::guard('web')->user();

        return (new UserResource($user))->response();
    }

    #[Endpoint(title: 'Log out')]
    public function logout(Request $request): Response
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    #[Endpoint(title: 'Current user')]
    public function me(Request $request): UserResource
    {
        /** @var User $user */
        $user = $request->user();

        return new UserResource($user);
    }

    /**
     * Sanctum starts a session only for requests from a stateful domain (the SPA's Origin or
     * Referer, SANCTUM_STATEFUL_DOMAINS). Without one there is nothing to log in to, and no CSRF
     * check either, so register and login refuse instead of failing later with a 500.
     */
    private function sessionRequired(): JsonResponse
    {
        return ApiError::response(
            ErrorCode::SessionRequired,
            'Send this request from the ShopLite web app, so a session can be started.',
            400,
        );
    }
}
