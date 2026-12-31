<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // The vehicles of one booking can be paid separately, so each keeps its own payment.
    public function up(): void
    {
        if (!Schema::hasColumn('booking_rides', 'paid_at')) {
            Schema::table('booking_rides', function (Blueprint $table) {
                $table->string('payment_method')->nullable()->after('final_charge');
                $table->timestamp('paid_at')->nullable()->after('payment_method');
            });
        }

        DB::table('booking_rides')
            ->whereNull('paid_at')
            ->whereIn('booking_id', DB::table('bookings')->select('id')->where('status', 'completed'))
            ->update([
                'payment_method' => DB::raw('(select b.payment_method from bookings b where b.id = booking_rides.booking_id)'),
                'paid_at' => DB::raw('(select coalesce(b.paid_at, b.updated_at) from bookings b where b.id = booking_rides.booking_id)'),
            ]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('booking_rides', 'paid_at')) {
            Schema::table('booking_rides', function (Blueprint $table) {
                $table->dropColumn(['payment_method', 'paid_at']);
            });
        }
    }
};
