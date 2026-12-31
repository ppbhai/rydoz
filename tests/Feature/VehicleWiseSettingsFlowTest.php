<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingRide;
use App\Models\Branch;
use App\Models\BranchVehicle;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class VehicleWiseSettingsFlowTest extends TestCase
{
    private Branch $branch;

    private Booking $booking;

    /** @var array<string, BranchVehicle> */
    private array $vehicles = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Own in-memory database: never touches (or resets) the configured one.
        config([
            'database.default' => 'vehicle_wise_test',
            'database.connections.vehicle_wise_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
        ]);
        if (DB::connection()->getDatabaseName() !== ':memory:') {
            $this->fail('Refusing to run against a real database.');
        }
        $this->artisan('migrate', ['--database' => 'vehicle_wise_test', '--force' => true])->assertSuccessful();

        // The old branch values are the opposite of the vehicles', to prove they are ignored.
        $this->branch = Branch::create(['name' => 'Branch', 'buffer_time' => 500, 'free_trial_enabled' => true]);
        $settings = [
            'Scooter' => ['buffer_time' => 5, 'scanner_enabled' => true, 'vehicle_number_required' => true, 'iot_enabled' => true],
            'Bike' => ['buffer_time' => 10, 'vehicle_number_required' => true],
            'Cycle' => ['buffer_time' => 0],
        ];
        foreach ($settings as $name => $values) {
            $this->vehicles[$name] = BranchVehicle::create($values + ['branch_id' => $this->branch->id, 'name' => $name, 'quantity' => 5, 'time' => 15, 'price' => 50])->fresh();
        }

        $user = User::create(['name' => 'Staff', 'email' => 'staff@example.com', 'phone_no' => '9000000000', 'password' => 'secret', 'branch_id' => $this->branch->id]);
        $this->actingAs($user)->withSession(['userdata' => $user])->withHeader('User-Agent', 'Android Mobile');

        $this->booking = (new Booking())->forceFill(['name' => 'Customer', 'mobile' => '9999999999', 'branch_id' => $this->branch->id, 'status' => 'pending', 'is_verified' => true]);
        $this->booking->save();
        $this->post("/save-booking/{$this->booking->id}", ['vehicles_json' => json_encode(
            array_map(fn ($vehicle) => ['branch_vehicle_id' => $vehicle->id, 'qty' => 1], array_values($this->vehicles))
        )])->assertSessionHasNoErrors();
    }

    private function ride(string $name): BookingRide
    {
        return $this->booking->rides()->where('vehicle_name', $name)->firstOrFail();
    }

    /** The form posting to $url, as HTML. */
    private function form(string $html, string $url, int $index = 0): string
    {
        preg_match_all('/<form[^>]*action="' . preg_quote($url, '/') . '".*?<\/form>/s', $html, $forms);

        return $forms[0][$index] ?? '';
    }

    private function save(string $name, string $html): void
    {
        if (getenv('OUT')) {
            file_put_contents(getenv('OUT') . "/$name.html", $html);
        }
    }

    private function assignAll(): void
    {
        $this->post('/assign-ride/' . $this->ride('Scooter')->id, ['ride_number' => 'SC1', 'iot_device_id' => 'SC1', 'iot_assign_expected' => 1, 'iot_battery_percent' => 80])->assertSessionHas('success');
        $this->post('/assign-ride/' . $this->ride('Bike')->id, ['ride_number' => 'B1'])->assertSessionHas('success');
        $this->post('/assign-ride/' . $this->ride('Cycle')->id)->assertSessionHas('success');
    }

    public function test_assign_screen_asks_each_vehicle_only_for_its_own_settings(): void
    {
        $html = $this->get('/index')->assertOk()->assertSee(route('free-trial'))->getContent();
        $this->save('assign', $html);

        foreach (['Scooter' => [true, true, true], 'Bike' => [false, true, false], 'Cycle' => [false, false, false]] as $name => [$iot, $number, $scanner]) {
            $form = $this->form($html, route('ride.assign.single', $this->ride($name)));
            $this->assertNotSame('', $form);
            $this->assertSame($iot, str_contains($form, 'data-iot-command="START"'), "$name iot");
            $this->assertSame($iot, str_contains($form, 'name="iot_device_id"'), "$name iot input");
            $this->assertSame($number, str_contains($form, 'name="ride_number"'), "$name number");
            $this->assertSame($scanner, str_contains($form, 'fa-barcode'), "$name scanner");
        }

        $this->post('/assign-ride/' . $this->ride('Scooter')->id)->assertSessionHas('error');
        $this->post('/assign-ride/' . $this->ride('Bike')->id)->assertSessionHas('error');
        $this->assignAll();
    }

    public function test_complete_screen_and_completion_follow_each_vehicle(): void
    {
        $this->assignAll();
        $html = $this->get('/ongoing')->assertOk()->getContent();
        $this->save('ongoing', $html);

        foreach (['Scooter' => [5, false], 'Bike' => [10, false], 'Cycle' => [0, true]] as $name => [$buffer, $plainButton]) {
            $form = $this->form($html, route('ride.finish.single', $this->ride($name)));
            $this->assertStringContainsString("data-buffer-minutes=\"$buffer\"", $form);
            $this->assertSame($plainButton, str_contains($form, "Complete $name"), $name);
        }

        $url = route('ride.finish.number', $this->booking);
        [$iotBox, $numberBox, $third] = [$this->form($html, $url), $this->form($html, $url, 1), $this->form($html, $url, 2)];
        $this->assertSame('', $third);
        $this->assertStringContainsString('data-iot-command="STOP"', $iotBox);
        $this->assertStringContainsString('Vehicle ID (Scooter)', $iotBox);
        $this->assertStringNotContainsString('iot', $numberBox);
        $this->assertStringNotContainsString('fa-barcode', $numberBox);
        $this->assertStringContainsString('Vehicle ID (Bike)', $numberBox);

        // The scooter cannot be ended without IoT, which would leave it powered on.
        $this->post($url, ['ride_number' => 'SC1'])->assertSessionHas('error');
        $this->post($url, ['ride_number' => 'NOPE'])->assertSessionHas('error');
        $this->assertSame('ongoing', $this->ride('Scooter')->status);

        $this->post($url, ['ride_number' => 'SC1', 'iot_completion_expected' => 1, 'iot_battery_percent' => 60, 'iot_distance_km' => 2])->assertSessionHas('success');
        $this->post($url, ['ride_number' => 'B1'])->assertSessionHas('success');
        $this->post('/finish-ride/' . $this->ride('Cycle')->id)->assertSessionHas('success');

        $this->assertSame(['finished'], $this->booking->rides()->pluck('status')->unique()->values()->all());
        $this->assertSame([60, null, null], [$this->ride('Scooter')->complete_battery_percent, $this->ride('Bike')->complete_battery_percent, $this->ride('Cycle')->complete_battery_percent]);
    }

    public function test_billing_uses_each_vehicles_buffer(): void
    {
        $this->freezeSecond();
        $this->assignAll();
        $this->travel(22)->minutes();
        $this->post('/finish-booking/' . $this->booking->id)->assertSessionHas('success');

        // 22 min: past Scooter's 15+5 and Cycle's 15+0, still inside Bike's 15+10.
        $this->assertEquals([100, 50, 100], array_map(fn ($name) => (float) $this->ride($name)->charge, ['Scooter', 'Bike', 'Cycle']));
    }

    public function test_same_number_on_two_vehicles_completes_the_right_one(): void
    {
        $this->booking->rides()->update(['status' => 'ongoing', 'start_time' => now(), 'ride_number' => '1']);

        $this->post(route('ride.finish.number', $this->booking), ['ride_number' => '1'])->assertSessionHas('success');
        $this->assertSame(['ongoing', 'finished', 'ongoing'], array_map(fn ($name) => $this->ride($name)->status, ['Scooter', 'Bike', 'Cycle']));
    }

    public function test_single_vehicle_booking_and_deleted_vehicle(): void
    {
        $this->assignAll();
        $this->booking->rides()->whereIn('vehicle_name', ['Bike', 'Cycle'])->update(['status' => 'finished']);
        $this->get('/ongoing')->assertSee('Vehicle ID')->assertDontSee('Vehicle ID (');

        $this->vehicles['Scooter']->delete();
        $this->get('/ongoing')->assertOk()->assertSee('Complete Scooter')->assertDontSee('data-iot-command="STOP"', false);
        $this->post('/finish-ride/' . $this->ride('Scooter')->id)->assertSessionHas('success');
    }

    public function test_free_trial_needs_an_iot_vehicle(): void
    {
        $this->get('/free-trial')->assertOk();
        $this->vehicles['Scooter']->update(['iot_enabled' => false]);
        $this->get('/free-trial')->assertForbidden();
        $this->get('/index')->assertOk()->assertDontSee(route('free-trial'));
    }
}
