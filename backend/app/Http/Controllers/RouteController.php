<?php

namespace App\Http\Controllers;

use App\Models\Place;
use App\Models\Route;
use App\Models\RouteStop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Predefined routes for shared rides. Each route starts at the campus; its stops are listed outward.
 * A route used by a trip keeps its stops (so trip history stays correct): it can be renamed or turned
 * off, and a new route is made for a different list of stops.
 */
class RouteController extends Controller
{
    /** GET /api/routes  (?include_inactive=1 for the route manager) */
    public function index(Request $request): JsonResponse
    {
        $routes = Route::with('stops.place')
            ->when(! $request->boolean('include_inactive'), fn ($query) => $query->where('is_active', true))
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $routes->map(fn (Route $route) => $this->present($route))]);
    }

    /** POST /api/routes  { name, stops: ["Solano", "Bagabag", ...] } */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        $route = DB::transaction(function () use ($data) {
            $route = Route::create(['name' => $data['name'], 'is_active' => true]);
            $this->replaceStops($route, $data['stops']);

            return $route;
        });

        return response()->json(['data' => $this->present($route->fresh('stops.place'))], 201);
    }

    /** PUT /api/routes/{route}  { name, is_active, stops } */
    public function update(Request $request, Route $route): JsonResponse
    {
        $data = $this->validated($request, $route);

        DB::transaction(function () use ($route, $data) {
            $route->update([
                'name' => $data['name'],
                'is_active' => $data['is_active'] ?? $route->is_active,
            ]);

            $current = $route->stops()->with('place')->get()->map(fn (RouteStop $stop) => $stop->name)->all();
            if ($current !== $data['stops']) {
                if ($route->isInUse()) {
                    throw ValidationException::withMessages([
                        'stops' => 'Trips already use this route, so its stops cannot change. Turn it off and add a new route instead.',
                    ]);
                }
                $this->replaceStops($route, $data['stops']);
            }
        });

        return response()->json(['data' => $this->present($route->fresh('stops.place'))]);
    }

    /** DELETE /api/routes/{route}  A route used by trips is turned off instead of deleted. */
    public function destroy(Route $route): JsonResponse
    {
        if ($route->isInUse()) {
            $route->update(['is_active' => false]);

            return response()->json(['message' => 'Trips use this route, so it was turned off instead of deleted.', 'archived' => true]);
        }

        $route->delete();

        return response()->json(['message' => 'Route deleted.', 'archived' => false]);
    }

    private function validated(Request $request, ?Route $route = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150', Rule::unique('routes', 'name')->ignore($route?->id)],
            'is_active' => ['sometimes', 'boolean'],
            'stops' => ['required', 'array', 'min:1', 'max:30'],
            'stops.*' => ['required', 'string', 'max:150', 'distinct:ignore_case'],
        ], [
            'stops.*.distinct' => 'A place can be listed only once on a route.',
        ]);

        $data['stops'] = array_values(array_map(fn ($name) => trim(preg_replace('/\s+/', ' ', $name)), $data['stops']));

        return $data;
    }

    private function replaceStops(Route $route, array $names): void
    {
        $route->stops()->delete();

        foreach ($names as $index => $name) {
            $place = Place::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first()
                ?? Place::create(['name' => $name]);

            RouteStop::create(['route_id' => $route->id, 'place_id' => $place->id, 'stop_order' => $index + 1]);
        }
    }

    private function present(Route $route): array
    {
        return [
            'id' => $route->id,
            'name' => $route->name,
            'is_active' => $route->is_active,
            'in_use' => $route->isInUse(),
            'stops' => $route->stops->map->toOption()->values(),
        ];
    }
}
