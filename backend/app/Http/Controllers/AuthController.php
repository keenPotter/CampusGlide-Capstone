<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\Driver;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /**
     * POST /api/register
     * Creates a user account. Super Admin only (route middleware and RegisterRequest).
     */
    public function register(RegisterRequest $request)
    {
        $data = $request->validated();

        return DB::transaction(function () use ($data) {
            // A Driver account without a linked profile gets a new driver profile from the same form,
            // so drivers are managed in one place (the Users page).
            if ($data['role'] === User::ROLE_DRIVER && empty($data['driver_id'])) {
                // The name, contact number and active state stay on the account (stored once).
                $driver = Driver::create([
                    'license_number' => $data['license_number'],
                    'license_expiry_date' => $data['license_expiry_date'],
                    'address' => $data['address'] ?? null,
                    'is_available' => true,
                ]);
                $data['driver_id'] = $driver->id;
            }

            if ($data['role'] !== User::ROLE_DRIVER) {
                $data['driver_id'] = null;
            }

            unset($data['license_number'], $data['license_expiry_date'], $data['address']);

            // The User model hashes the password (see casts), so the plain value is passed here.
            $user = User::create($data);

            return (new UserResource($user))
                ->additional(['message' => 'User registered successfully'])
                ->response()
                ->setStatusCode(201);
        });
    }

    /**
     * POST /api/login
     */
    public function login(LoginRequest $request, AuditLogger $auditLogger)
    {
        $user = User::where('username', strtolower(trim((string) $request->username)))->first();

        if (! $user) {
            throw ValidationException::withMessages([
                'username' => ['The provided username is incorrect.'],
            ]);
        }

        if (! Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'password' => ['The provided password is incorrect.'],
            ]);
        }

        if (! $user->is_active) {
            throw ValidationException::withMessages([
                'username' => ['This account has been deactivated.'],
            ]);
        }

        if ($user->hasRole(User::ROLE_DRIVER) && ! $user->driver?->is_active) {
            throw ValidationException::withMessages([
                'username' => ['The linked driver profile is inactive or unavailable.'],
            ]);
        }

        // Identify this browser tab/session so a repeat login replaces only
        // the token from this same session, not tokens on other devices.
        $clientSession = (string) $request->header('X-Client-Session', '');
        if ($clientSession === '' || ! preg_match('/^[a-f0-9-]{16,80}$/i', $clientSession)) {
            throw ValidationException::withMessages([
                'session' => ['The login session could not be identified. Please refresh the page and try again.'],
            ]);
        }

        return DB::transaction(function () use ($request, $user, $clientSession, $auditLogger) {
            // A repeat login replaces only this browser session's token.
            $tokenName = 'campusglide:' . $clientSession;
            $user->tokens()->where('name', $tokenName)->delete();
            $token = $user->createToken($tokenName)->plainTextToken;

            $auditLogger->logAction($request, 'LOGIN', 'users', $user->id, $user);

            return response()->json([
                'token' => $token,
                'user' => new UserResource($user),
            ]);
        });
    }

    /**
     * POST /api/logout
     */
    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }

    /**
     * GET /api/user
     */
    public function user(Request $request)
    {
        return new UserResource($request->user());
    }
}