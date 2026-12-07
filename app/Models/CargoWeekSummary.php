<?php

namespace App\Models;

/**
 * Súhrn trasy cargo vozidla za ISO týždeň, posiela ho damaro (SyncCargoWeekSummariesJob).
 * Zobrazuje sa v súhrne pod tabuľkou „Prepravy podľa vozidiel“.
 */
class CargoWeekSummary extends BaseModel
{
    protected $guarded = [];

    protected $casts = [
        'cargo_week'            => 'integer',
        'route_km'              => 'float',
        'route_km_outside_at'   => 'float',
        'route_km_at'           => 'float',
        'route_empty_km'        => 'float',
        'toll_eur'              => 'float',
        'route_missing'         => 'integer',
        'route_error'           => 'boolean',
        'rates'                 => 'array',
    ];
}
