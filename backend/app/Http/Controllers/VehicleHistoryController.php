<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\FuelUsageRecord;
use App\Models\PostTravelReport;
use App\Models\PreventiveMaintenanceChecklist;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Models\VehicleMaintenance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class VehicleHistoryController extends Controller
{
    private const PER_PAGE = 10;

    public function index(Vehicle $vehicle): JsonResponse
    {
        $streams = [
            DB::table('audit_logs')
                ->selectRaw("'audit' as source, id as source_id, created_at as occurred_at")
                ->where('target_table', 'vehicles')
                ->where('target_id', (string) $vehicle->id),
            DB::table('trips')
                ->selectRaw("'trip' as source, id as source_id, trip_date as occurred_at")
                ->where('vehicle_id', $vehicle->id),
            DB::table('vehicle_maintenance')
                ->selectRaw("'maintenance' as source, id as source_id, maintenance_date as occurred_at")
                ->where('vehicle_id', $vehicle->id),
            DB::table('fuel_usage_records')
                ->selectRaw("'fuel' as source, id as source_id, record_date as occurred_at")
                ->where('vehicle_id', $vehicle->id),
            DB::table('preventive_maintenance_checklists')
                ->selectRaw("'inspection' as source, id as source_id, inspection_date as occurred_at")
                ->where('vehicle_id', $vehicle->id),
            DB::table('post_travel_reports')
                ->selectRaw("'post_travel' as source, id as source_id, travel_date_from as occurred_at")
                ->where('vehicle_id', $vehicle->id),
        ];

        $historyQuery = array_shift($streams);
        foreach ($streams as $stream) {
            $historyQuery->unionAll($stream);
        }

        $page = DB::query()
            ->fromSub($historyQuery, 'vehicle_history')
            ->orderByDesc('occurred_at')
            ->orderByDesc('source_id')
            ->orderBy('source')
            ->paginate(self::PER_PAGE);

        $idsBySource = collect($page->items())
            ->groupBy('source')
            ->map(fn (Collection $items) => $items->pluck('source_id')->all());

        $records = [
            'audit' => $this->recordsFor(AuditLog::with('user'), $idsBySource, 'audit'),
            'trip' => $this->recordsFor(Trip::query(), $idsBySource, 'trip'),
            'maintenance' => $this->recordsFor(VehicleMaintenance::query(), $idsBySource, 'maintenance'),
            'fuel' => $this->recordsFor(FuelUsageRecord::query(), $idsBySource, 'fuel'),
            'inspection' => $this->recordsFor(PreventiveMaintenanceChecklist::query(), $idsBySource, 'inspection'),
            'post_travel' => $this->recordsFor(PostTravelReport::query(), $idsBySource, 'post_travel'),
        ];

        $events = collect($page->items())
            ->map(fn (object $item) => $this->formatEvent(
                $item->source,
                $records[$item->source][(int) $item->source_id] ?? null,
            ))
            ->filter()
            ->values();

        return response()->json([
            'data' => $events,
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    private function recordsFor(Builder $query, Collection $idsBySource, string $source): array
    {
        $ids = $idsBySource->get($source, []);
        if ($ids === []) {
            return [];
        }

        return $query->whereIn('id', $ids)->get()->keyBy('id')->all();
    }

    private function formatEvent(string $source, ?object $record): ?array
    {
        if ($record === null) {
            return null;
        }

        return match ($source) {
            'audit' => [
                'id' => "audit:{$record->id}",
                'type' => 'audit',
                'occurred_at' => $record->created_at?->toISOString(),
                'title' => match ($record->action) {
                    'CREATE_VEHICLE' => 'Vehicle added',
                    'UPDATE_VEHICLE' => 'Vehicle details updated',
                    'REMOVE_VEHICLES' => 'Vehicle removed',
                    default => ucfirst(strtolower(str_replace('_', ' ', $record->action))),
                },
                'description' => $record->action === 'REMOVE_VEHICLES'
                    ? ucfirst($record->metadata['disposition'] ?? 'removed')
                    : null,
                'actor' => $record->user?->full_name,
            ],
            'trip' => [
                'id' => "trip:{$record->id}",
                'type' => 'trip',
                'occurred_at' => $record->trip_date,
                'title' => "Trip to {$record->destination}",
                'description' => $this->joinDetails([
                    ucfirst(str_replace('_', ' ', $record->trip_status)),
                    $record->purpose,
                ]),
                'actor' => null,
            ],
            'maintenance' => [
                'id' => "maintenance:{$record->id}",
                'type' => 'maintenance',
                'occurred_at' => $record->maintenance_date,
                'title' => ucfirst(str_replace('_', ' ', $record->maintenance_type)),
                'description' => $this->joinDetails([
                    ucfirst(str_replace('_', ' ', $record->status)),
                    $record->description,
                    $record->performed_by ? "Performed by {$record->performed_by}" : null,
                    $record->cost !== null ? "Recorded cost: {$record->cost}" : null,
                ]),
                'actor' => null,
            ],
            'fuel' => [
                'id' => "fuel:{$record->id}",
                'type' => 'fuel',
                'occurred_at' => $record->record_date,
                'title' => 'Fuel usage record',
                'description' => $this->joinDetails([
                    "Fuel used: {$record->fuel_used}",
                    "Fuel purchased: {$record->fuel_purchased}",
                    $record->driver ? "Driver: {$record->driver->full_name}" : null,
                ]),
                'actor' => null,
            ],
            'inspection' => [
                'id' => "inspection:{$record->id}",
                'type' => 'inspection',
                'occurred_at' => $record->inspection_date,
                'title' => 'Preventive maintenance inspection',
                'description' => $this->joinDetails([
                    $record->pmuv_no ? "PMUV No. {$record->pmuv_no}" : null,
                    $record->inspector_mechanic ? "Inspector: {$record->inspector_mechanic}" : null,
                    $record->current_mileage !== null ? "Mileage: {$record->current_mileage}" : null,
                    $record->supervisor_recommendation,
                ]),
                'actor' => null,
            ],
            'post_travel' => [
                'id' => "post-travel:{$record->id}",
                'type' => 'post_travel',
                'occurred_at' => $record->travel_date_from,
                'title' => 'Post-travel report',
                'description' => $this->joinDetails([
                    $record->places_of_travel,
                    $record->defects_observed ? "Defects observed: {$record->defects_observed}" : null,
                    $record->defects_incurred ? "Defects incurred: {$record->defects_incurred}" : null,
                ]),
                'actor' => null,
            ],
            default => null,
        };
    }

    private function joinDetails(array $details): ?string
    {
        $details = array_values(array_filter(
            $details,
            fn ($detail) => $detail !== null && $detail !== '',
        ));

        return $details === [] ? null : implode(' · ', $details);
    }
}
