<?php

namespace App\Http\Controllers;

use App\Models\MaintenanceReportShare;
use App\Models\TripReportShare;
use App\Models\TripRequestShare;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Unread items on the "Shared With Me" page (trip requests, trip reports, maintenance reports).
 */
class ShareReadController extends Controller
{
    /** Share types listed on the Shared With Me page. */
    public const TYPES = [
        TripRequestShare::TYPE,
        TripReportShare::TYPE,
        MaintenanceReportShare::TYPE,
    ];

    /** Shares sent to this user that are still in the inbox and not opened yet. */
    public static function unreadCount(int $userId): int
    {
        return DB::table('shares')
            ->where('recipient_id', $userId)
            ->whereIn('share_type', self::TYPES)
            ->whereNull('dismissed_at')
            ->whereNull('read_at')
            ->count();
    }

    /**
     * POST /api/shares/{share}/read
     * Marks one shared item as opened. Only the recipient can do this.
     */
    public function store(Request $request, int $share): JsonResponse
    {
        $updated = DB::table('shares')
            ->where('id', $share)
            ->where('recipient_id', $request->user()->id)
            ->whereIn('share_type', self::TYPES)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        // Already read is fine; someone else's share is not found.
        abort_if(
            ! $updated && ! DB::table('shares')
                ->where('id', $share)
                ->where('recipient_id', $request->user()->id)
                ->exists(),
            404
        );

        return response()->json(['unread_shares' => self::unreadCount($request->user()->id)]);
    }
}
