<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('branch_vehicles') || Schema::hasColumn('branch_vehicles', 'buffer_time')) {
            return;
        }

        Schema::table('branch_vehicles', function (Blueprint $table) {
            $table->unsignedInteger('buffer_time')->default(0)->after('time');
            $table->boolean('scanner_enabled')->default(false)->after('buffer_time');
            $table->boolean('vehicle_number_required')->default(false)->after('scanner_enabled');
            $table->boolean('iot_enabled')->default(false)->after('vehicle_number_required');
        });

        // Existing vehicles start with the settings their branch has today.
        foreach (DB::table('branches')->get() as $branch) {
            DB::table('branch_vehicles')->where('branch_id', $branch->id)->update([
                'buffer_time' => $branch->buffer_time,
                'scanner_enabled' => $branch->scanner_enabled,
                'vehicle_number_required' => $branch->vehicle_number_required,
                'iot_enabled' => $branch->iot_enabled,
            ]);
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('branch_vehicles') || !Schema::hasColumn('branch_vehicles', 'buffer_time')) {
            return;
        }

        Schema::table('branch_vehicles', function (Blueprint $table) {
            $table->dropColumn(['buffer_time', 'scanner_enabled', 'vehicle_number_required', 'iot_enabled']);
        });
    }
};
