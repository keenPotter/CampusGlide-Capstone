<?php

namespace App\Http\Controllers;

use App\Models\RescheduleRequest;
use App\Models\VehicleMaintenance;
use App\Models\VehicleRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/notifications/summary
 * The three numbers shown on the sidebar for motorpool roles (route middleware).
 *
 * This is one small call that only counts rows. Before, the frontend loaded three full lists
 * (requests, maintenance, date changes) on every page change just to count them.
 */
class NotificationSummaryController extends Controller
{
    public function summary(Request $request): JsonResponse
    {
        return response()->json([
            'data' => [
                // Vehicle requests waiting for a decision.
                'pending_requests' => VehicleRequest::where('status', 'pending')->count(),
                // Maintenance records that are in progress.
                'open_maintenance' => VehicleMaintenance::where('status', 'in_progress')->count(),
                // Faculty requests to change the date of a trip.
                'pending_date_changes' => RescheduleRequest::where('status', 'pending')->count(),
                // Trip requests and reports sent to me that I have not opened yet.
                'unread_shares' => ShareReadController::unreadCount($request->user()->id),
            ],
        ]);
    }
}