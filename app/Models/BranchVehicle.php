<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BranchVehicle extends Model
{
    protected $fillable = [
        'branch_id',
        'name',
        'quantity',
        'price',
        'time',
        'every_minutes',
        'every_price',
        'buffer_time',
        'scanner_enabled',
        'vehicle_number_required',
        'iot_enabled',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'price' => 'decimal:2',
            'every_minutes' => 'integer',
            'every_price' => 'decimal:2',
            'buffer_time' => 'integer',
            'scanner_enabled' => 'boolean',
            'vehicle_number_required' => 'boolean',
            'iot_enabled' => 'boolean',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function bookingRides(): HasMany
    {
        return $this->hasMany(BookingRide::class, 'branch_vehicle_id');
    }
}
