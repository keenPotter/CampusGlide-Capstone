<?php

namespace App\Http\Controllers;

use App\Models\Trip;
use App\Models\TripView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TripViewController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = TripView::query()->where('user_id', $user->id);

        if ($user->hasRole('driver')) {
            abort_unless($user->driver?->is_active, 403, 'The linked driver profile is inactive or unavailable.');
            $query->whereIn('trip_id', Trip::query()->select('id')->where('driver_id', $user->driver_id));
        }

        return response()->json([
            'trip_ids' => $query->pluck('trip_id'),
        ]);
    }

    public function store(Request $request, Trip $trip): JsonResponse
    {
        $user = $request->user();

        if ($user->hasRole('driver')) {
            abort_unless(
                $user->driver?->is_active && (int) $trip->driver_id === (int) $user->driver_id,
                403,
                'You may only mark trips assigned to you as viewed.'
            );
        }

        TripView::firstOrCreate(
            [
                'user_id' => $user->id,
                'trip_id' => $trip->id,
            ],
            ['viewed_at' => now()],
        );

        return response()->json([
            'trip_id' => $trip->id,
            'viewed' => true,
        ]);
    }
}
