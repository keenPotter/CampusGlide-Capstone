<?php

namespace App\Http\Controllers;

use App\Http\Resources\TripReportShareResource;
use App\Models\MaintenanceReportShare;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Sending the Maintenance report to another administrator.
 * Works like TripReportShareController; recipients come from /trip-report-recipients.
 */
class MaintenanceReportShareController extends Controller
{
    /**
     * GET /api/maintenance-report-shares
     * Maintenance reports sent to the authenticated administrator.
     */
    public function index(Request $request)
    {
        $shares = MaintenanceReportShare::with('sender')
            ->where('recipient_id', $request->user()->id)
            ->whereNull('dismissed_at')
            ->latest()
            ->orderByDesc('id')
            ->paginate(min(max((int) $request->query('per_page', 10), 1), 100));

        return TripReportShareResource::collection($shares);
    }

    /**
     * POST /api/maintenance-report-shares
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
            'filters' => ['required', 'array:status,vehicle_id,type,month_from,month_to,year_from,year_to,search'],
            'filters.status' => ['nullable', 'in:completed,upcoming,overdue,in_progress,cancelled'],
            'filters.vehicle_id' => ['nullable', 'integer', 'exists:vehicles,id'],
            'filters.type' => ['nullable', 'string', 'max:50'],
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

        $share = MaintenanceReportShare::create([
            'sender_id' => $request->user()->id,
            'recipient_id' => $validated['recipient_id'],
            'filters' => array_filter(
                $validated['filters'],
                fn ($value) => $value !== null && $value !== ''
            ),
        ]);

        return (new TripReportShareResource($share->load('sender')))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * DELETE /api/maintenance-report-shares/{share}
     */
    public function destroy(Request $request, MaintenanceReportShare $share)
    {
        abort_unless((int) $share->recipient_id === (int) $request->user()->id, 404);

        $share->forceFill(['dismissed_at' => now()])->save();

        return response()->json(['message' => 'Report removed from your inbox.']);
    }
}
