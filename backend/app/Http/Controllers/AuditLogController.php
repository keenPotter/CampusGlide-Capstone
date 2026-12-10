<?php

namespace App\Http\Controllers;

use App\Http\Resources\AuditLogResource;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;

class AuditLogController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()?->hasRole(User::ROLE_SUPER_ADMIN), 403);

        $filters = $request->validate([
            'action' => ['nullable', 'string', 'max:100'],
            'username' => ['nullable', 'string', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
            // Same month and year ranges as the Reports page (on the log date).
            'month_from' => ['nullable', 'integer', 'between:1,12'],
            'month_to' => ['nullable', 'integer', 'between:1,12'],
            'year_from' => ['nullable', 'integer', 'between:1900,2200'],
            'year_to' => ['nullable', 'integer', 'between:1900,2200'],
        ]);

        $query = AuditLog::query()
            ->with('user:id,first_name,last_name,username');

        if (! empty($filters['month_from'])) {
            $query->whereMonth('created_at', '>=', $filters['month_from']);
        }
        if (! empty($filters['month_to'])) {
            $query->whereMonth('created_at', '<=', $filters['month_to']);
        }
        if (! empty($filters['year_from'])) {
            $query->whereYear('created_at', '>=', $filters['year_from']);
        }
        if (! empty($filters['year_to'])) {
            $query->whereYear('created_at', '<=', $filters['year_to']);
        }

        if (! empty($filters['action'])) {
            $query->where('action', $filters['action']);
        }

        if (! empty($filters['username'])) {
            $query->whereHas('user', function ($userQuery) use ($filters) {
                $userQuery->where('username', 'like', '%' . $filters['username'] . '%');
            });
        }

        $page = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 20)
            ->appends($request->query());

        return AuditLogResource::collection($page);
    }
}
