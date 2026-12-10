<?php

namespace App\Http\Controllers;

use App\Http\Resources\UserResource;
use App\Models\Driver;
use App\Models\Trip;
use App\Models\User;
use App\Services\AllocationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'role' => ['nullable', Rule::in(['administrator', 'faculty', 'staff', 'driver'])],
            'deletion_status' => ['nullable', Rule::in(['pending'])],
        ]);

        $query = User::query()->where('role', '!=', User::ROLE_SUPER_ADMIN);

        if (!empty($filters['role'])) {
            $query->where('role', $filters['role']);
        }

        if (($filters['deletion_status'] ?? null) === 'pending') {
            $query->whereNotNull('deletion_requested_at');
        }

        if ($request->filled('search')) {
            $terms = preg_split('/\s+/', trim($request->query('search')));
            $query->where(function ($searchQuery) use ($terms) {
                foreach ($terms as $term) {
                    $searchQuery->where(function ($termQuery) use ($term) {
                        $pattern = "%{$term}%";
                        $roleTerm = str_contains('user', strtolower($term)) ? 'faculty' : $term;
                        $termQuery
                            ->where('first_name', 'like', $pattern)
                            ->orWhere('last_name', 'like', $pattern)
                            ->orWhere('username', 'like', $pattern)
                            ->orWhere('role', 'like', "%{$roleTerm}%")
                            ->orWhere('position', 'like', $pattern)
                            ->orWhere('phone_number', 'like', $pattern);
                    });
                }
            });
        }

        return UserResource::collection(
            $query->orderByRaw('deletion_requested_at IS NOT NULL')
                ->orderBy('last_name')->orderBy('first_name')
                ->paginate(10)
                ->appends($request->query())
        );
    }

    public function update(Request $request, User $user)
    {
        if ($user->role === User::ROLE_SUPER_ADMIN) {
            return response()->json(['message' => 'Super Admin accounts can only be changed through a role transfer.'], 403);
        }

        $editableRoles = [User::ROLE_FACULTY, User::ROLE_STAFF, User::ROLE_DRIVER];
        if ($user->role === User::ROLE_ADMINISTRATOR) {
            $editableRoles = [User::ROLE_ADMINISTRATOR];
        }

        if (is_string($request->input('username'))) {
            $request->merge(['username' => strtolower(trim($request->input('username')))]);
        }

        $isDriver = $request->input('role') === User::ROLE_DRIVER;
        // The driver profile being edited: the one picked, or the one already linked.
        $profileId = $isDriver ? ($request->input('driver_id') ?: $user->driver_id) : null;
        $needsNewProfile = $isDriver && ! $profileId;

        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100', 'regex:/^[\p{L}\p{M}]+(?:[ .’\'-][\p{L}\p{M}]+)*$/u'],
            'last_name' => ['required', 'string', 'max:100', 'regex:/^[\p{L}\p{M}]+(?:[ .’\'-][\p{L}\p{M}]+)*$/u'],
            'username' => ['required', 'string', 'min:3', 'max:50', 'regex:' . User::USERNAME_PATTERN, Rule::unique('users', 'username')->ignore($user->id)],
            'position' => ['nullable', 'string', 'max:255'],
            'phone_number' => $isDriver
                ? ['required', 'string', 'regex:/^09\d{9}$/']
                : ['nullable', 'string', 'max:20', 'regex:/^(?=(?:[^0-9]*[0-9]){7})[0-9+(). -]{7,20}$/'],
            'role' => ['required', Rule::in($editableRoles)],
            'driver_id' => [
                'nullable',
                'integer',
                Rule::exists('drivers', 'id'),
                Rule::unique('users', 'driver_id')->ignore($user->id),
            ],
            // Driver profile details, edited together with the Driver account.
            'license_number' => [
                Rule::requiredIf($needsNewProfile),
                'nullable', 'string', 'max:50',
                Rule::unique('drivers', 'license_number')->ignore($profileId),
            ],
            'license_expiry_date' => [Rule::requiredIf($needsNewProfile), 'nullable', 'date_format:Y-m-d'],
            'address' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'min:8'],
        ], [
            'phone_number.regex' => $isDriver
                ? 'Enter an 11-digit mobile number starting with 09.'
                : 'Use 7 to 20 digits, spaces, parentheses, plus signs, hyphens, or periods.',
        ]);

        $profile = array_filter([
            'license_number' => $data['license_number'] ?? null,
            'license_expiry_date' => $data['license_expiry_date'] ?? null,
        ]) + (array_key_exists('address', $data) ? ['address' => $data['address']] : []);
        unset($data['license_number'], $data['license_expiry_date'], $data['address']);

        $data['driver_id'] = $isDriver ? $profileId : null;
        if (array_key_exists('password', $data) && blank($data['password'])) unset($data['password']);
        if (!empty($data['password'])) $data['password'] = Hash::make($data['password']);

        $user = DB::transaction(function () use ($user, $data, $profile) {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $driverLinkChanging = $user->role === User::ROLE_DRIVER
                && $user->driver_id
                && (
                    $data['role'] !== User::ROLE_DRIVER
                    || (int) $data['driver_id'] !== (int) $user->driver_id
                );

            // The driver profile holds only the license details; the name and contact number
            // are the account's own fields.
            if ($data['role'] === User::ROLE_DRIVER) {
                if ($data['driver_id']) {
                    if ($profile) {
                        Driver::whereKey($data['driver_id'])->update($profile);
                    }
                } else {
                    $data['driver_id'] = Driver::create([...$profile, 'is_available' => true])->id;
                }
            }

            if (
                $driverLinkChanging
                && Trip::query()
                    ->where('driver_id', $user->driver_id)
                    ->whereIn('trip_status', AllocationService::ACTIVE)
                    ->exists()
            ) {
                throw ValidationException::withMessages([
                    'driver_id' => 'Reassign all scheduled or in-progress trips before changing this Driver account or profile.',
                ]);
            }

            $user->update($data);

            return $user;
        });

        return new UserResource($user->fresh());
    }

    public function requestDeletion(Request $request, User $user)
    {
        $user = DB::transaction(function () use ($request, $user) {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);

            if (in_array($user->role, [User::ROLE_SUPER_ADMIN, User::ROLE_ADMINISTRATOR], true)) {
                abort(403, 'Administrator accounts can only be deactivated through a role transfer.');
            }
            if ($user->deletion_requested_at) {
                throw ValidationException::withMessages([
                    'account' => 'This account is already pending deletion.',
                ]);
            }
            if ((int) $request->user()->id === (int) $user->id) {
                throw ValidationException::withMessages([
                    'account' => 'You cannot schedule your own account for deletion.',
                ]);
            }

            if ($user->role === User::ROLE_DRIVER && $user->driver_id && $this->hasActiveDriverTrips($user->driver_id)) {
                throw ValidationException::withMessages([
                    'driver_id' => 'This Driver account has scheduled or in-progress trips. Reassign all active trips before deactivating the account.',
                ]);
            }

            $user->deletion_requested_at = now();
            $user->is_active = false;
            $user->save();
            $user->tokens()->delete();

            return $user;
        });

        return response()->json([
            'message' => 'Account deactivated. Personal details are scheduled to be anonymized after 30 days; the account record and historical references will remain. The account can be restored during this period.',
            'user' => new UserResource($user->fresh()),
        ]);
    }

    private function hasActiveDriverTrips(int $driverId): bool
    {
        return Trip::query()
            ->where('driver_id', $driverId)
            ->whereIn('trip_status', AllocationService::ACTIVE)
            ->exists();
    }

    public function cancelDeletion(Request $request, User $user)
    {
        if (in_array($user->role, [User::ROLE_SUPER_ADMIN, User::ROLE_ADMINISTRATOR], true)) {
            return response()->json(['message' => 'Administrator accounts can only be reactivated through a role transfer.'], 403);
        }
        if (!$user->deletion_requested_at) {
            return response()->json(['message' => 'This account is not pending deletion.'], 422);
        }
        if ($user->deletion_requested_at->copy()->addDays(30)->lte(now())) {
            return response()->json(['message' => 'The 30-day deletion period has expired.'], 422);
        }
        $user->deletion_requested_at = null;
        $user->is_active = true;
        $user->save();

        return new UserResource($user);
    }
}
