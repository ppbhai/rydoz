<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('branch_vehicles', 'every_minutes')) {
            Schema::table('branch_vehicles', function (Blueprint $table) {
                $table->unsignedInteger('every_minutes')->nullable()->after('time');
                $table->decimal('every_price', 10, 2)->nullable()->after('every_minutes');
            });
        }

        // Copied from the vehicle at booking time, like vehicle_price and vehicle_time.
        if (!Schema::hasColumn('booking_rides', 'vehicle_every_minutes')) {
            Schema::table('booking_rides', function (Blueprint $table) {
                $table->unsignedInteger('vehicle_every_minutes')->nullable()->after('vehicle_time');
                $table->decimal('vehicle_every_price', 10, 2)->nullable()->after('vehicle_every_minutes');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('branch_vehicles', 'every_minutes')) {
            Schema::table('branch_vehicles', function (Blueprint $table) {
                $table->dropColumn(['every_minutes', 'every_price']);
            });
        }

        if (Schema::hasColumn('booking_rides', 'vehicle_every_minutes')) {
            Schema::table('booking_rides', function (Blueprint $table) {
                $table->dropColumn(['vehicle_every_minutes', 'vehicle_every_price']);
            });
        }
    }
};
