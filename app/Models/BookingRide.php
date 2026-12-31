<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BookingRide extends Model
{
    protected $fillable = [
        'booking_id',
        'vehicle_id',
        'branch_vehicle_id',
        'vehicle_name',
        'vehicle_price',
        'vehicle_time',
        'vehicle_every_minutes',
        'vehicle_every_price',
        'qty',
        'requested_minutes',
        'ride_number',
        'start_time',
        'end_time',
        'actual_minutes',
        'trip_distance_km',
        'average_speed_kph',
        'assign_battery_percent',
        'complete_battery_percent',
        'actual_scooter_on_seconds',
        'charge',
        'discount_reason',
        'discount_amount',
        'final_charge',
        'payment_method',
        'paid_at',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'start_time' => 'datetime',
            'end_time' => 'datetime',
            'charge' => 'decimal:2',
            'vehicle_every_minutes' => 'integer',
            'vehicle_every_price' => 'decimal:2',
            'trip_distance_km' => 'decimal:3',
            'average_speed_kph' => 'decimal:2',
            'assign_battery_percent' => 'integer',
            'complete_battery_percent' => 'integer',
            'actual_scooter_on_seconds' => 'integer',
            'discount_amount' => 'decimal:2',
            'final_charge' => 'decimal:2',
            'paid_at' => 'datetime',
        ];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function branchVehicle(): BelongsTo
    {
        return $this->belongsTo(BranchVehicle::class, 'branch_vehicle_id');
    }

    // Scanner, id number, IoT and buffer time are set per vehicle. A ride whose
    // vehicle was deleted counts as all Off, so staff can still complete it.

    public function usesIot(): bool
    {
        return (bool) $this->branchVehicle?->iot_enabled;
    }

    public function usesScanner(): bool
    {
        return (bool) $this->branchVehicle?->scanner_enabled;
    }

    public function needsRideNumber(): bool
    {
        return $this->usesScanner() || (bool) $this->branchVehicle?->vehicle_number_required;
    }

    /** Completed by entering/scanning its id or over IoT, not with the plain button. */
    public function needsCompletionBox(): bool
    {
        return $this->needsRideNumber() || $this->usesIot();
    }

    public function bufferMinutes(): int
    {
        return (int) $this->branchVehicle?->buffer_time;
    }
}
