<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class Booking extends Model
{
    protected $fillable = [
        'name',
        'mobile',
        'otp',
        'is_verified',
        'vehicles',
        'document_type',
        'front_image',
        'back_image',
        'status',
        'discount_reason',
        'blacklist_reason',
        'discount_amount',
        'total_amount',
        'final_amount',
        'payment_method',
        'paid_at',
        'branch',
        'branch_id',
        'branch_name',
    ];

    protected function casts(): array
    {
        return [
            'is_verified' => 'boolean',
            'vehicles' => 'array',
            'discount_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'final_amount' => 'decimal:2',
            'paid_at' => 'datetime',
        ];
    }

    public function branchRelation(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function rides(): HasMany
    {
        return $this->hasMany(BookingRide::class);
    }

    /**
     * Each vehicle of a booking is assigned, completed and paid on its own. The
     * booking follows the vehicle that is furthest behind, and is cancelled when
     * its last vehicle was deleted.
     */
    public static function statusForRides(Collection $rides): string
    {
        return match (true) {
            $rides->isEmpty() => 'cancelled',
            $rides->contains('status', 'pending') => 'pending',
            $rides->contains('status', 'ongoing') => 'ongoing',
            $rides->contains('status', 'finished') => 'payment_pending',
            default => 'completed',
        };
    }

    /** Update the booking's status, totals and payment after one of its vehicles changed. */
    public function refreshFromRides(): void
    {
        $rides = $this->rides()->orderBy('id')->get();
        $status = self::statusForRides($rides);
        $isCompleted = $status === 'completed';

        $this->update([
            'status' => $status,
            'total_amount' => (float) $rides->sum('charge'),
            'discount_amount' => (float) $rides->sum('discount_amount'),
            'final_amount' => (float) $rides->sum(fn (BookingRide $ride) => $ride->paid_at ? $ride->final_charge : $ride->charge),
            // Vehicles paid in different ways are listed together, like "cash, online".
            'payment_method' => $isCompleted ? $rides->pluck('payment_method')->filter()->unique()->implode(', ') : null,
            'paid_at' => $isCompleted ? $rides->max('paid_at') : null,
        ]);

        $this->setRelation('rides', $rides);
    }
}
