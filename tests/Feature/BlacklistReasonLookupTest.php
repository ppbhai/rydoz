<?php

namespace Tests\Feature;

use App\Models\BlacklistReason;
use App\Models\Booking;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BlacklistReasonLookupTest extends TestCase
{
    public function test_lookup_returns_reason_text_instead_of_id(): void
    {
        // Own in-memory database: never touches (or resets) the configured one.
        config([
            'database.default' => 'blacklist_test',
            'database.connections.blacklist_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
        ]);
        if (DB::connection()->getDatabaseName() !== ':memory:') {
            $this->fail('Refusing to run against a real database.');
        }
        $this->artisan('migrate', ['--database' => 'blacklist_test', '--force' => true])->assertSuccessful();

        $branch = Branch::create(['name' => 'Branch']);
        $user = User::create(['name' => 'Staff', 'email' => 'staff@example.com', 'phone_no' => '9000000000', 'password' => 'secret', 'branch_id' => $branch->id]);
        $reason = BlacklistReason::create(['reason' => 'Damaged scooter', 'is_active' => true]);
        $booking = (new Booking())->forceFill(['name' => 'Customer', 'mobile' => '9999999999', 'branch_id' => $branch->id, 'status' => 'completed', 'blacklist_reason' => (string) $reason->id]);
        $booking->save();

        $this->actingAs($user)->withSession(['userdata' => $user])->withHeader('User-Agent', 'Android Mobile');
        $lookup = fn () => $this->getJson('/booking-customer?mobile=9999999999')->assertOk()->assertJson(['blacklisted' => true]);

        $lookup()->assertJson(['blacklist_reason' => 'Damaged scooter']);

        $booking->forceFill(['blacklist_reason' => 'Typed reason'])->save();
        $lookup()->assertJson(['blacklist_reason' => 'Typed reason']);

        $booking->forceFill(['blacklist_reason' => (string) $reason->id])->save();
        $reason->delete();
        $lookup()->assertJson(['blacklist_reason' => null]);
    }
}
