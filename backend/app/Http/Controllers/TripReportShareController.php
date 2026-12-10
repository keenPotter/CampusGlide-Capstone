<?php

namespace App\Http\Controllers;

use App\Http\Resources\TripReportShareResource;
use App\Models\TripReportShare;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TripReportShareController extends Controller
{
    /**
     * GET /api/trip-report-recipients
     * Active administrators and super administrators other than the sender.
     */
    public function recipients(Request $request)
    {
        $recipients = User::query()
            ->whereIn('role', [User::ROLE_ADMINISTRATOR, User::ROLE_SUPER_ADMIN])
            ->where('is_active', true)
            ->where('id', '!=', $request->user()->id)
            ->orderBy('username')
            ->get()
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->full_name,
                'username' => $user->username,
            ])
            ->values();

        return response()->json(['data' => $recipients]);
    }

    /**
     * GET /api/trip-report-shares
     * Reports sent to the authenticated administrator.
     */
    public function index(Request $request)
    {
        $shares = TripReportShare::with('sender')
            ->where('recipient_id', $request->user()->id)
            ->whereNull('dismissed_at')
            ->latest()
            ->orderByDesc('id')
            ->paginate(min(max((int) $request->query('per_page', 10), 1), 100));

        return TripReportShareResource::collection($shares);
    }

    /**
     * POST /api/trip-report-shares
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'recipient_id' => [
                'required',
                'integer',
                Rule::exists('users', 'id')
                    ->whereIn('role', [User::ROLE_ADMINISTRATOR, User::ROLE_SUPER_ADMIN])
                    ->where('is_active', true),
            ],
            'filters' => ['required', 'array:date_from,date_to,status,vehicle_id,driver_id,trip_type,month_from,month_to,year_from,year_to,search'],
            'filters.date_from' => ['nullable', 'date_format:Y-m-d'],
            'filters.date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:filters.date_from'],
            'filters.status' => ['nullable', 'in:scheduled,in_progress,completed,cancelled'],
            'filters.vehicle_id' => ['nullable', 'integer', 'exists:vehicles,id'],
            'filters.driver_id' => ['nullable', 'integer', 'exists:drivers,id'],
            'filters.trip_type' => ['nullable', 'in:inclusive,exclusive'],
            'filters.month_from' => ['nullable', 'integer', 'between:1,12'],
            'filters.month_to' => ['nullable', 'integer', 'between:1,12'],
            'filters.year_from' => ['nullable', 'integer', 'between:1900,2200'],
            'filters.year_to' => ['nullable', 'integer', 'between:1900,2200'],
            'filters.search' => ['nullable', 'string', 'max:255'],
        ]);

        abort_if(
            (int) $validated['recipient_id'] === (int) $request->user()->id,
            422,
            'Choose another administrator.'
        );

        $filters = array_filter(
            $validated['filters'],
            fn ($value) => $value !== null && $value !== ''
        );

        $share = TripReportShare::create([
            'sender_id' => $request->user()->id,
            'recipient_id' => $validated['recipient_id'],
            'filters' => $filters,
        ]);

        return (new TripReportShareResource($share->load('sender')))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * DELETE /api/trip-report-shares/{share}
     */
    public function destroy(Request $request, TripReportShare $share)
    {
        abort_unless((int) $share->recipient_id === (int) $request->user()->id, 404);

        $share->forceFill(['dismissed_at' => now()])->save();

        return response()->json(['message' => 'Report removed from your inbox.']);
    }
}
