<?php

namespace App\Models;

/**
 * A Maintenance report (from the Reports page) sent to another administrator.
 * Stored in the shared `shares` table; `filters` holds the report filters.
 */
class MaintenanceReportShare extends Share
{
    public const TYPE = 'maintenance_report';

    protected $fillable = [
        'sender_id',
        'recipient_id',
        'filters',
    ];

    protected function casts(): array
    {
        return [
            'filters' => 'array',
        ];
    }
}
