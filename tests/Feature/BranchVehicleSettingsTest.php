<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Branch;
use App\Models\BranchVehicle;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BranchVehicleSettingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Own in-memory database: never touches (or resets) the configured one.
        config([
            'database.default' => 'branch_vehicle_test',
            'database.connections.branch_vehicle_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
        ]);
        if (DB::connection()->getDatabaseName() !== ':memory:') {
            $this->fail('Refusing to run against a real database.');
        }
        $this->artisan('migrate', ['--database' => 'branch_vehicle_test', '--force' => true])->assertSuccessful();
        $this->withSession(['admindata' => Admin::first()]);
    }

    private function settings(BranchVehicle $vehicle): array
    {
        return array_values($vehicle->fresh()->only(['buffer_time', 'scanner_enabled', 'vehicle_number_required', 'iot_enabled']));
    }

    public function test_each_vehicle_of_a_branch_keeps_its_own_settings(): void
    {
        $branch = Branch::create(['name' => 'Branch', 'buffer_time' => 3, 'iot_enabled' => true]);
        $base = ['branch_id' => $branch->id, 'quantity' => 10, 'price' => 50, 'time' => 15];

        $this->post('/vehiclesave', $base + ['name' => 'Scooter', 'buffer_time' => 5, 'scanner_enabled' => 1, 'vehicle_number_required' => 1, 'iot_enabled' => 1])->assertSessionHasNoErrors();
        $this->post('/vehiclesave', $base + ['name' => 'Cycle', 'buffer_time' => 0, 'scanner_enabled' => 0, 'vehicle_number_required' => 0, 'iot_enabled' => 0])->assertSessionHasNoErrors();
        $this->post('/vehiclesave', $base + ['name' => 'Invalid'])->assertSessionHasErrors('buffer_time');

        [$scooter, $cycle] = [BranchVehicle::firstWhere('name', 'Scooter'), BranchVehicle::firstWhere('name', 'Cycle')];
        $this->assertSame([5, true, true, true], $this->settings($scooter));
        $this->assertSame([0, false, false, false], $this->settings($cycle));

        $this->get('/vehicleshow')->assertOk();
        $this->get("/vehicleupdate/{$scooter->id}")->assertOk()->assertSee('name="buffer_time" min="0" value="5"', false);
        $this->post("/vehicleedit/{$scooter->id}", $base + ['name' => 'Scooter', 'buffer_time' => 8, 'scanner_enabled' => 0, 'vehicle_number_required' => 1, 'iot_enabled' => 1])->assertSessionHasNoErrors();

        $this->assertSame([8, false, true, true], $this->settings($scooter));
        $this->assertSame([0, false, false, false], $this->settings($cycle));
        $this->assertSame([3, true], [$branch->fresh()->buffer_time, $branch->fresh()->iot_enabled]);
    }

    public function test_existing_vehicles_start_with_their_branch_settings(): void
    {
        $migration = require database_path('migrations/2026_12_31_000001_add_settings_to_branch_vehicles_table.php');
        $migration->down();

        foreach ([['A', 4, true], ['B', 0, false]] as [$name, $buffer, $on]) {
            $branch = Branch::create(['name' => $name, 'buffer_time' => $buffer, 'scanner_enabled' => $on, 'iot_enabled' => $on]);
            DB::table('branch_vehicles')->insert(['branch_id' => $branch->id, 'name' => $name, 'quantity' => 1, 'price' => 1, 'time' => 1]);
        }

        $migration->up();
        $migration->up();

        $this->assertSame([4, true, false, true], $this->settings(BranchVehicle::firstWhere('name', 'A')));
        $this->assertSame([0, false, false, false], $this->settings(BranchVehicle::firstWhere('name', 'B')));
    }
}
