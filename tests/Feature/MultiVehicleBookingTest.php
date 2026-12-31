<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Booking;
use App\Models\BookingRide;
use App\Models\Branch;
use App\Models\BranchVehicle;
use App\Models\DiscountReason;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Each vehicle of one booking is assigned, completed, paid and deleted on its own. */
class MultiVehicleBookingTest extends TestCase
{
    private Branch $branch;

    private Booking $booking;

    protected function setUp(): void
    {
        parent::setUp();

        // Own in-memory database: never touches (or resets) the configured one.
        config([
            'database.default' => 'multi_vehicle_test',
            'database.connections.multi_vehicle_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
        ]);
        if (DB::connection()->getDatabaseName() !== ':memory:') {
            $this->fail('Refusing to run against a real database.');
        }
        $this->artisan('migrate', ['--database' => 'multi_vehicle_test', '--force' => true])->assertSuccessful();

        $this->branch = Branch::create(['name' => 'Branch']);
        $user = User::create(['name' => 'Staff', 'email' => 'staff@example.com', 'phone_no' => '9000000000', 'password' => 'secret', 'branch_id' => $this->branch->id]);
        $this->actingAs($user)->withSession(['userdata' => $user, 'admindata' => (new Admin())->forceFill(['id' => 1, 'unm' => 'Admin', 'email' => 'admin@example.com'])])->withHeader('User-Agent', 'Android Mobile');

        $rows = [];
        foreach (['Scooter' => 100, 'Bike' => 200, 'Cycle' => 50] as $name => $price) {
            $vehicle = BranchVehicle::create(['branch_id' => $this->branch->id, 'name' => $name, 'quantity' => 5, 'time' => 15, 'price' => $price]);
            $rows[] = ['branch_vehicle_id' => $vehicle->id, 'qty' => 1];
        }

        $this->booking = (new Booking())->forceFill(['name' => 'Customer', 'mobile' => '9999999999', 'branch_id' => $this->branch->id, 'status' => 'pending', 'is_verified' => true]);
        $this->booking->save();
        $this->post("/save-booking/{$this->booking->id}", ['vehicles_json' => json_encode($rows)])->assertRedirect(route('index'));
        $this->assertSame(3, $this->booking->rides()->count());
    }

    private function ride(string $name): BookingRide
    {
        return $this->booking->rides()->where('vehicle_name', $name)->firstOrFail();
    }

    private function complete(string ...$names): void
    {
        foreach ($names as $name) {
            $this->post('/assign-ride/' . $this->ride($name)->id)->assertSessionHas('success');
            $this->post('/finish-ride/' . $this->ride($name)->id)->assertSessionHas('success');
        }
    }

    private function pay(array $names, string $method = 'cash', array $extra = [])
    {
        return $this->post('/collect-payment/' . $this->booking->id, $extra + [
            'ride_ids' => array_map(fn ($name) => $this->ride($name)->id, $names),
            'payment_method' => $method,
        ]);
    }

    private function save(string $name, string $html): string
    {
        if (getenv('OUT')) {
            file_put_contents(getenv('OUT') . "/$name.html", $html);
        }

        return $html;
    }

    public function test_confirm_page_cannot_be_saved_again_after_a_vehicle_is_assigned(): void
    {
        $scooter = $this->ride('Scooter');
        $again = fn () => $this->post("/save-booking/{$this->booking->id}", ['vehicles_json' => json_encode([['branch_vehicle_id' => $scooter->branch_vehicle_id, 'qty' => 2]])]);
        $rides = fn () => DB::table('booking_rides')->orderBy('id')->get()->toArray();

        // Assigned, completed and paid: nothing may change any more.
        $steps = [
            'ongoing' => fn () => $this->post('/assign-ride/' . $scooter->id),
            'finished' => fn () => $this->post('/finish-ride/' . $scooter->id),
            'completed' => fn () => $this->pay(['Scooter']),
        ];
        foreach ($steps as $status => $step) {
            $step()->assertSessionHas('success');
            $this->assertSame($status, $scooter->fresh()->status);
            $before = [$rides(), $this->booking->fresh()->getAttributes()];

            $again()->assertRedirect(route('index'))->assertSessionHas('error', 'This booking has already started, so its vehicles cannot be changed.');
            $this->assertEquals($before, [$rides(), $this->booking->fresh()->getAttributes()]);
        }
        $this->assertNotNull($scooter->fresh()->paid_at);
    }

    public function test_confirm_page_can_be_saved_again_while_every_vehicle_is_waiting(): void
    {
        $this->post("/save-booking/{$this->booking->id}", ['vehicles_json' => json_encode([['branch_vehicle_id' => $this->ride('Bike')->branch_vehicle_id, 'qty' => 2]])])
            ->assertRedirect(route('index'))->assertSessionHas('success');
        $this->assertSame(['Bike', 'Bike'], $this->booking->rides()->pluck('vehicle_name')->all());
    }

    public function test_one_vehicle_is_completed_and_paid_while_the_others_wait(): void
    {
        $this->complete('Scooter');

        // It used to vanish here until every other vehicle was completed as well.
        $this->save('collect', $this->get('/collect-payment')->assertOk()->assertSee('Customer')->assertSee('100/-')->assertSee('2 pending')->assertDontSee('not completed yet')->getContent());
        $this->get('/index')->assertOk()->assertSee('Assign')->assertSee(route('ride.assign.single', $this->ride('Bike')));
        $this->get('/collect-payment/' . $this->booking->id)->assertOk()->assertSee('Scooter')->assertDontSee('Bike')->assertDontSee('<input type="checkbox"', false);

        $this->pay(['Scooter'])->assertRedirect(route('payments.collect'))->assertSessionHas('success');
        $this->assertSame(['completed', 'pending', 'pending'], array_map(fn ($name) => $this->ride($name)->status, ['Scooter', 'Bike', 'Cycle']));
        $this->assertSame('pending', $this->booking->fresh()->status);
        $this->assertNull($this->booking->fresh()->paid_at);

        // Paid money counts at once, for staff and for the admin.
        $this->get('/today-payment')->assertOk()->assertViewHas('todayTotal', 100.0)->assertViewHas('totalRideCount', 1);
        $this->get('/completed-bookings')->assertOk()->assertSee('Customer')->assertSee('100/-');
        $this->get('/payment-report')->assertOk()->assertViewHas('totalAmount', 100.0)->assertViewHas('pendingBookingCount', 1)->assertViewHas('completedBookingCount', 0);
        $this->get('/booking-list')->assertOk()->assertViewHas('rides', fn ($rides) => $rides->pluck('vehicle_name')->all() === ['Scooter']);
        $this->get('/collect-payment')->assertDontSee('9999999999');
    }

    public function test_vehicles_paid_separately_keep_their_own_method_and_finish_the_booking(): void
    {
        $this->complete('Scooter');
        $this->pay(['Scooter'], 'cash');
        $this->travel(1)->days();
        $this->complete('Bike', 'Cycle');
        $this->save('collect-none', $this->get('/collect-payment')->assertOk()->assertSee('250/-')->assertDontSee(' pending</span>', false)->getContent());
        $this->pay(['Bike', 'Cycle'], 'online')->assertSessionHas('success');

        $booking = $this->booking->fresh();
        $this->assertSame(['completed', 'cash, online', 350.0], [$booking->status, $booking->payment_method, (float) $booking->final_amount]);
        $this->assertTrue($booking->paid_at->isToday());

        $this->get('/today-payment')->assertViewHas('cashTotal', 0.0)->assertViewHas('onlineTotal', 250.0)->assertViewHas('totalRideCount', 2);
        $this->get('/payment-report')->assertViewHas('cashAmount', 100.0)->assertViewHas('onlineAmount', 250.0)->assertViewHas('completedBookingCount', 1)->assertViewHas('totalBookingCount', 1);
        $yesterday = today()->subDay()->toDateString();
        $this->get("/payment-report?from_date=$yesterday&to_date=$yesterday")->assertViewHas('totalAmount', 100.0)->assertViewHas('totalRideCount', 1);
        $csv = $this->get('/booking-list/export')->assertOk()->streamedContent();
        $this->assertSame([1, 2], [substr_count($csv, ',cash'), substr_count($csv, ',online')]);
    }

    public function test_staff_choose_which_completed_vehicles_are_paid(): void
    {
        $reason = DiscountReason::create(['reason' => 'Regular', 'is_active' => true]);
        $this->complete('Scooter', 'Bike');

        $html = $this->save('payment', $this->get('/collect-payment/' . $this->booking->id)->assertOk()->getContent());
        $this->assertSame([2, 2], [substr_count($html, '<input type="checkbox"'), preg_match_all('/name="ride_ids\[\]"\s+value="\d+"\s+checked/', $html)]);
        $html = $this->get('/collect-payment/' . $this->booking->id . '?ride=' . $this->ride('Bike')->id)->getContent();
        $this->assertSame(1, preg_match_all('/name="ride_ids\[\]"\s+value="' . $this->ride('Bike')->id . '"\s+checked/', $html));
        $this->assertSame(1, preg_match_all('/name="ride_ids\[\]"\s+value="\d+"\s+checked/', $html));

        // The discount must be for a vehicle that is paid now.
        $discount = ['discount_reason_id' => $reason->id, 'discount_amount' => 30];
        $this->pay(['Bike'], 'cash', $discount + ['discount_ride_id' => $this->ride('Scooter')->id])->assertSessionHas('error');
        $this->pay([])->assertSessionHasErrors('ride_ids');
        $this->assertSame('finished', $this->ride('Bike')->status);

        $this->pay(['Bike'], 'online', $discount + ['discount_ride_id' => $this->ride('Bike')->id])->assertSessionHas('success');
        $this->assertSame(['completed', 'finished'], [$this->ride('Bike')->status, $this->ride('Scooter')->status]);
        $this->assertSame([170.0, 'online'], [(float) $this->ride('Bike')->final_charge, $this->ride('Bike')->payment_method]);
        $this->get('/discounted-bookings')->assertOk()->assertViewHas('rides', fn ($rides) => $rides->pluck('vehicle_name')->all() === ['Bike']);

        // A second tap, a vehicle still waiting, or one of another booking takes no money.
        $paidAt = $this->ride('Bike')->paid_at;
        $this->travel(1)->minutes();
        foreach ([['Bike'], ['Bike', 'Scooter'], ['Cycle']] as $names) {
            $this->pay($names)->assertSessionHas('error');
        }
        $this->assertEquals([$paidAt, 'finished', 'pending'], [$this->ride('Bike')->paid_at, $this->ride('Scooter')->status, $this->ride('Cycle')->status]);
    }

    public function test_finished_vehicle_can_be_paid_from_the_ongoing_page(): void
    {
        $this->complete('Scooter');
        $this->post('/assign-ride/' . $this->ride('Bike')->id)->assertSessionHas('success');
        $url = route('payments.show', ['booking' => $this->booking, 'ride' => $this->ride('Scooter')->id]);

        $this->save('ongoing-multi', $this->get('/ongoing')->assertOk()->assertSee($url)->assertSee('Complete Bike')->getContent());
        $this->pay(['Scooter']);
        $this->get('/ongoing')->assertOk()->assertDontSee($url)->assertSee('Complete Bike');
    }

    public function test_admin_sees_one_row_per_vehicle_and_deletes_only_waiting_ones(): void
    {
        $noVehicles = (new Booking())->forceFill(['name' => 'Otp Only', 'mobile' => '8888888888', 'branch_id' => $this->branch->id, 'status' => 'otp_pending']);
        $noVehicles->save();
        $this->complete('Scooter');
        $this->post('/assign-ride/' . $this->ride('Bike')->id);

        $html = $this->save('pending', $this->get('/pending-bookings')->assertOk()->getContent());
        $body = substr($html, strpos($html, '<tbody>'), strpos($html, '</tbody>') - strpos($html, '<tbody>'));
        $this->assertSame([4, 3, 1], [substr_count($body, '<tr>'), substr_count($body, '9999999999'), substr_count($body, 'btn-danger')]);
        foreach (['Payment Pending', 'Ongoing', 'Pending', 'Otp Pending'] as $status) {
            $this->assertStringContainsString("<td>$status</td>", $body);
        }
        $this->assertSame(5, count(array_filter(explode("\n", $this->get('/pending-bookings/export')->streamedContent()))));

        $delete = fn (string $name) => '/pending-bookings/ride/' . $this->ride($name)->id . '/delete';
        foreach (['Scooter', 'Bike'] as $name) {
            $this->from('/pending-bookings')->post($delete($name))->assertRedirect('/pending-bookings')->assertSessionHas('error');
        }
        $url = $delete('Cycle');
        $cycleId = $this->ride('Cycle')->id;
        $this->from('/pending-bookings?branch_id=all')->post($url)->assertRedirect('/pending-bookings?branch_id=all')->assertSessionHas('success');
        $this->assertSame(['Scooter', 'Bike'], $this->booking->rides()->orderBy('id')->pluck('vehicle_name')->all());
        $this->assertSame('ongoing', $this->booking->fresh()->status);

        // Old pages that still show the deleted vehicle get a message, not a 404.
        $this->post($url)->assertRedirect(route('booking.pending'))->assertSessionHas('error');
        $this->post('/assign-ride/' . $cycleId)->assertRedirect(route('index'))->assertSessionHas('error');
    }

    public function test_deleting_the_last_waiting_vehicle_closes_the_booking(): void
    {
        $delete = fn (string $name) => $this->post('/pending-bookings/ride/' . $this->ride($name)->id . '/delete')->assertSessionHas('success');

        // The rest is already paid: the booking is completed with that payment.
        $this->complete('Scooter', 'Bike');
        $this->pay(['Scooter', 'Bike'], 'online');
        $delete('Cycle');
        $booking = $this->booking->fresh();
        $this->assertSame(['completed', 'online', 300.0], [$booking->status, $booking->payment_method, (float) $booking->final_amount]);
        $this->assertEquals($this->ride('Bike')->paid_at, $booking->paid_at);

        // Nothing is left: cancelled, so it is in no list and in no total.
        $empty = $booking->replicate()->fill(['name' => 'Gone', 'status' => 'pending', 'paid_at' => null, 'payment_method' => null]);
        $empty->save();
        $this->booking = $empty;
        $empty->rides()->create(['vehicle_name' => 'Scooter', 'status' => 'pending']);
        $delete('Scooter');
        $this->assertSame(['cancelled', 0.0], [$empty->fresh()->status, (float) $empty->fresh()->final_amount]);
        $this->get('/pending-bookings')->assertSee('deleted from the booking of Gone'); // the message, shown once
        foreach (['/pending-bookings', '/booking-list', '/payment-report', '/index', '/ongoing', '/collect-payment'] as $page) {
            $this->get($page)->assertOk()->assertDontSee('Gone');
        }
        $this->get('/payment-report')->assertViewHas('totalBookingCount', 1)->assertViewHas('totalAmount', 300.0);
    }

    public function test_only_admins_delete_vehicles(): void
    {
        $this->withSession(['admindata' => null]);
        session()->forget('admindata');
        $this->post('/pending-bookings/ride/' . $this->ride('Cycle')->id . '/delete')->assertRedirect('/login');
        $this->assertSame(3, $this->booking->rides()->count());
    }

    public function test_migration_copies_the_payment_of_old_bookings_to_their_vehicles(): void
    {
        $paidAt = now()->subDays(10)->startOfSecond();
        $this->booking->rides()->update(['status' => 'completed', 'updated_at' => $paidAt]);
        $this->booking->forceFill(['status' => 'completed', 'payment_method' => 'online', 'paid_at' => $paidAt])->save();
        $open = (new Booking())->forceFill(['name' => 'Open', 'mobile' => '7777777777', 'branch_id' => $this->branch->id, 'status' => 'pending']);
        $open->save();
        $open->rides()->create(['vehicle_name' => 'Scooter', 'status' => 'pending']);

        $migration = require database_path('migrations/2026_12_31_000003_add_payment_to_booking_rides.php');
        $migration->down();
        $migration->up();

        foreach ($this->booking->rides()->get() as $ride) {
            $this->assertEquals(['online', $paidAt, $paidAt], [$ride->payment_method, $ride->paid_at, $ride->updated_at]);
        }
        $this->assertNull($open->rides()->first()->paid_at);
    }
}
