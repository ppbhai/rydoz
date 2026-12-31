<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Booking;
use App\Models\Branch;
use App\Models\BranchVehicle;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class VehicleEveryRateTest extends TestCase
{
    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        // Own in-memory database: never touches (or resets) the configured one.
        config([
            'database.default' => 'every_rate_test',
            'database.connections.every_rate_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
        ]);
        if (DB::connection()->getDatabaseName() !== ':memory:') {
            $this->fail('Refusing to run against a real database.');
        }
        $this->artisan('migrate', ['--database' => 'every_rate_test', '--force' => true])->assertSuccessful();
        $this->branch = Branch::create(['name' => 'Branch']);
    }

    /** Books, assigns and completes one ride through the app; returns its charge. */
    private function chargeAfter(BranchVehicle $vehicle, int $minutes, ?callable $duringRide = null): float
    {
        $user = User::firstOrCreate(['email' => 'staff@example.com'], ['name' => 'Staff', 'phone_no' => '9000000000', 'password' => 'secret', 'branch_id' => $this->branch->id]);
        $this->actingAs($user)->withSession(['userdata' => $user]);

        $booking = (new Booking())->forceFill(['name' => 'Customer', 'mobile' => '9999999999', 'branch_id' => $this->branch->id, 'status' => 'pending', 'is_verified' => true]);
        $booking->save();
        $this->post("/save-booking/{$booking->id}", ['vehicles_json' => json_encode([['branch_vehicle_id' => $vehicle->id, 'qty' => 1]])])->assertSessionHasNoErrors();

        $ride = $booking->rides()->firstOrFail();
        $this->freezeSecond();
        $this->post("/assign-ride/{$ride->id}")->assertSessionHas('success');
        $duringRide && $duringRide();
        $this->travel($minutes)->minutes();
        $this->post("/finish-ride/{$ride->id}")->assertSessionHas('success');
        $this->travelBack();

        return (float) $ride->fresh()->charge;
    }

    private function vehicle(array $attributes = []): BranchVehicle
    {
        return BranchVehicle::create($attributes + ['branch_id' => $this->branch->id, 'name' => 'Scooter', 'quantity' => 10, 'time' => 15, 'price' => 50]);
    }

    public function test_every_rate_applies_after_the_first_minutes(): void
    {
        $vehicle = $this->vehicle(['every_minutes' => 20, 'every_price' => 40]);

        foreach ([1 => 50, 15 => 50, 16 => 90, 35 => 90, 36 => 130, 55 => 130, 56 => 170, 75 => 170] as $minutes => $charge) {
            $this->assertEquals($charge, $this->chargeAfter($vehicle, $minutes), "{$minutes} min");
        }

        $vehicle->update(['buffer_time' => 5]);
        foreach ([20 => 50, 21 => 90, 40 => 90, 41 => 130] as $minutes => $charge) {
            $this->assertEquals($charge, $this->chargeAfter($vehicle, $minutes), "{$minutes} min with buffer");
        }
    }

    public function test_blank_every_rate_keeps_repeating_the_first_rate(): void
    {
        $vehicle = $this->vehicle();

        foreach ([15 => 50, 16 => 100, 30 => 100, 31 => 150, 40 => 150] as $minutes => $charge) {
            $this->assertEquals($charge, $this->chargeAfter($vehicle, $minutes), "{$minutes} min");
        }
    }

    public function test_changing_the_vehicle_rate_does_not_change_a_running_ride(): void
    {
        $vehicle = $this->vehicle(['every_minutes' => 20, 'every_price' => 40]);

        $this->assertEquals(90, $this->chargeAfter($vehicle, 30, fn () => $vehicle->update(['every_minutes' => 5, 'every_price' => 100])));
    }

    public function test_admin_form_saves_the_every_rate_and_needs_both_fields(): void
    {
        $this->withSession(['admindata' => Admin::first()]);
        $data = ['branch_id' => $this->branch->id, 'name' => 'Scooter', 'quantity' => 10, 'time' => 15, 'price' => 50, 'buffer_time' => 0];

        $this->post('/vehiclesave', $data + ['every_minutes' => 20, 'every_price' => ''])->assertSessionHasErrors('every_price');
        $this->post('/vehiclesave', $data + ['every_minutes' => '', 'every_price' => 40])->assertSessionHasErrors('every_minutes');
        $this->assertSame(0, BranchVehicle::count());

        $this->post('/vehiclesave', $data + ['every_minutes' => 20, 'every_price' => 40])->assertSessionHasNoErrors();
        $vehicle = BranchVehicle::firstOrFail();
        $this->assertSame([20, '40.00'], [$vehicle->every_minutes, $vehicle->every_price]);
        $this->get('/vehicleshow')->assertOk()->assertSee('20 min');
        $this->get("/vehicleupdate/{$vehicle->id}")->assertOk()->assertSee('value="40.00"', false);

        $this->post("/vehicleedit/{$vehicle->id}", $data + ['every_minutes' => '', 'every_price' => ''])->assertSessionHasNoErrors();
        $this->assertSame([null, null], [$vehicle->fresh()->every_minutes, $vehicle->fresh()->every_price]);
    }
}
