<?php

namespace App\Http\Controllers;

use App\Http\Requests\TransferRoleRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RoleTransferController extends Controller
{
    public function options(Request $request)
    {
        $filters = $request->validate([
            'role' => ['required', Rule::in([User::ROLE_ADMINISTRATOR, User::ROLE_SUPER_ADMIN])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $role = $filters['role'];

        $holders = User::query()
            ->where('role', $role)
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        $candidates = User::query()
            ->where('is_active', true)
            ->whereNull('deletion_requested_at')
            ->whereNotIn('role', [User::ROLE_SUPER_ADMIN, User::ROLE_ADMINISTRATOR])
            ->when($request->filled('search'), function ($query) use ($filters) {
                $pattern = '%' . $filters['search'] . '%';
                $query->where(function ($searchQuery) use ($pattern) {
                    $searchQuery->where('first_name', 'like', $pattern)
                        ->orWhere('last_name', 'like', $pattern)
                        ->orWhere('username', 'like', $pattern);
                });
            })
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->limit(100)
            ->get(['id', 'first_name', 'last_name', 'username', 'role']);

        return response()->json([
            'holder_count' => $holders->count(),
            'current_holder' => $holders->count() === 1 ? new UserResource($holders->first()) : null,
            'current_holders' => $holders->map(
                fn (User $holder) => (new UserResource($holder))->resolve($request)
            )->values(),
            'candidates' => $candidates,
        ]);
    }

    public function store(TransferRoleRequest $request, AuditLogger $auditLogger)
    {
        $data = $request->validated();
        $role = $data['role'];
        $actorId = (int) $request->user()->id;

        return DB::transaction(function () use ($request, $data, $role, $actorId, $auditLogger) {
            $holders = User::query()
                ->whereIn('role', [User::ROLE_SUPER_ADMIN, User::ROLE_ADMINISTRATOR])
                ->where('is_active', true)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $currentHolders = $holders->where('role', $role)->values();

            $canAssignVacantAdmin = $role === User::ROLE_ADMINISTRATOR && $currentHolders->isEmpty();
            if ($currentHolders->isEmpty() && ! $canAssignVacantAdmin) {
                return response()->json([
                    'message' => 'An active holder is required to transfer this role; only a vacant Admin role can be assigned without an outgoing holder.',
                ], 409);
            }

            $actor = $holders->firstWhere('id', $actorId);

            if (! $actor || ! $actor->hasRole(User::ROLE_SUPER_ADMIN)) {
                return response()->json(['message' => 'An active Super Admin is required to transfer roles.'], 403);
            }

            if (! Hash::check($data['password'], $actor->password)) {
                throw ValidationException::withMessages([
                    'password' => ['The password is incorrect.'],
                ]);
            }

            $incomingHolder = User::query()
                ->whereKey($data['target_user_id'])
                ->lockForUpdate()
                ->first();

            if (
                ! $incomingHolder
                || ! $incomingHolder->is_active
                || $incomingHolder->deletion_requested_at !== null
                || $currentHolders->contains(fn (User $holder) => (int) $incomingHolder->id === (int) $holder->id)
                || in_array($incomingHolder->role, [User::ROLE_SUPER_ADMIN, User::ROLE_ADMINISTRATOR], true)
            ) {
                return response()->json([
                    'message' => 'Select an eligible active account that does not already hold the selected role.',
                ], 422);
            }

            $outgoingAction = $data['outgoing_action'] ?? null;
            if ($currentHolders->isNotEmpty()) {
                if (! $outgoingAction) {
                    throw ValidationException::withMessages([
                        'outgoing_action' => ['Choose what happens to the outgoing holder.'],
                    ]);
                }

                foreach ($currentHolders as $outgoingHolder) {
                    if ($outgoingAction === User::ROLE_STAFF) {
                        $outgoingHolder->role = User::ROLE_STAFF;
                        $outgoingHolder->driver_id = null;
                    } else {
                        $outgoingHolder->is_active = false;
                        $outgoingHolder->deletion_requested_at = null;
                    }
                    $outgoingHolder->save();
                    $outgoingHolder->tokens()->delete();
                }
            } elseif ($outgoingAction !== null) {
                throw ValidationException::withMessages([
                    'outgoing_action' => ['There is no outgoing holder for the vacant Admin role.'],
                ]);
            }

            $incomingHolder->role = $role;
            $incomingHolder->driver_id = null;
            $incomingHolder->save();

            $roleLabel = $role === User::ROLE_ADMINISTRATOR ? 'ADMINISTRATOR' : 'SUPER_ADMIN';
            $previousHolders = $currentHolders->map(fn (User $holder) => [
                'id' => $holder->id,
                'name' => $holder->full_name,
            ])->values()->all();
            $singlePreviousHolder = count($previousHolders) === 1 ? $previousHolders[0] : null;
            $auditLogger->logAction(
                $request,
                "TRANSFER_{$roleLabel}",
                'users',
                $incomingHolder->id,
                $actor,
                [
                    'role_transferred' => $role,
                    'previous_holder_id' => $singlePreviousHolder['id'] ?? null,
                    'previous_holder_name' => $singlePreviousHolder['name'] ?? null,
                    'previous_holders' => $previousHolders,
                    'new_holder_id' => $incomingHolder->id,
                    'new_holder_name' => $incomingHolder->full_name,
                    'outgoing_status' => $outgoingAction ?? 'none',
                ],
            );

            return response()->json([
                'message' => 'Role transfer completed. Any outgoing holder’s sessions have been revoked.',
                'previous_holder' => $currentHolders->count() === 1
                    ? new UserResource($currentHolders->first()->fresh())
                    : null,
                'previous_holders' => $currentHolders->map(
                    fn (User $holder) => new UserResource($holder->fresh())
                )->values(),
                'new_holder' => new UserResource($incomingHolder->fresh()),
                'outgoing_status' => $outgoingAction ?? 'none',
            ]);
        });
    }
}
