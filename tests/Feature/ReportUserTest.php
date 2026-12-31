<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Booking;
use App\Models\Branch;
use App\Models\ReportUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ReportUserTest extends TestCase
{
    private Branch $own;

    private Branch $other;

    protected function setUp(): void
    {
        parent::setUp();

        // Own in-memory database: never touches (or resets) the configured one.
        config([
            'database.default' => 'report_user_test',
            'database.connections.report_user_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
        ]);
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->fail('Refusing to run against a real database.');
        }
        $this->artisan('migrate', ['--database' => 'report_user_test', '--force' => true])->assertSuccessful();

        $this->own = Branch::create(['name' => 'Own Branch']);
        $this->other = Branch::create(['name' => 'Other Branch']);

        foreach ([[$this->own, 'Own Customer', 111], [$this->other, 'Other Customer', 222]] as [$branch, $name, $amount]) {
            $booking = (new Booking())->forceFill([
                'name' => $name, 'mobile' => '9999999999', 'branch_id' => $branch->id, 'status' => 'completed',
                'total_amount' => $amount, 'final_amount' => $amount, 'payment_method' => 'cash', 'paid_at' => now(),
            ]);
            $booking->save();
            $booking->rides()->make()->forceFill(['booking_id' => $booking->id, 'vehicle_name' => 'Scooter', 'charge' => $amount, 'final_charge' => $amount, 'status' => 'completed', 'payment_method' => 'cash', 'paid_at' => now()])->save();
        }
    }

    private function loginAsAdmin(): void
    {
        $this->withSession(['admindata' => Admin::first()]);
    }

    private function loginAsReportUser(): ReportUser
    {
        $user = ReportUser::create(['name' => 'Rita', 'email' => 'rita@example.com', 'password' => 'secret', 'branch_id' => $this->own->id]);
        $this->post('/loginprocess', ['email' => 'rita@example.com', 'password' => 'secret'])->assertRedirect(route('payment.report'));

        return $user;
    }

    public function test_admin_manages_report_users(): void
    {
        $this->loginAsAdmin();
        $data = ['name' => 'Rita', 'email' => 'rita@example.com', 'branch_id' => $this->own->id, 'password' => 'secret'];

        $this->post('/report-users', $data + ['password_confirmation' => 'wrong'])->assertSessionHasErrors('password');
        $this->post('/report-users', array_merge($data, ['email' => Admin::first()->email, 'password_confirmation' => 'secret']))->assertSessionHasErrors('email');
        $this->assertSame(0, ReportUser::count());
        $this->post('/report-users', $data + ['password_confirmation' => 'secret'])->assertRedirect(route('report-users.index'));

        $user = ReportUser::firstOrFail();
        $this->get('/report-users')->assertOk()->assertSee('rita@example.com');
        $this->get("/report-users/{$user->id}/edit")->assertOk()->assertSee('Branch Vehicles');

        $this->post("/report-users/{$user->id}", ['name' => 'New', 'email' => 'rita@example.com', 'branch_id' => $this->other->id, 'password' => '', 'password_confirmation' => '']);
        $this->assertSame([$user->password, 'New'], [$user->fresh()->password, $user->fresh()->name]);

        $this->post("/report-users/{$user->id}/delete");
        $this->assertSame(0, ReportUser::count());
    }

    public function test_report_user_sees_only_the_payment_report_of_own_branch(): void
    {
        $this->loginAsReportUser();

        foreach (['', '?branch_id=all', '?branch_id=' . $this->other->id] as $query) {
            $this->get('/payment-report' . $query)->assertOk()
                ->assertSee('Own Customer')->assertDontSee('Other Customer')->assertDontSee('Other Branch')
                ->assertDontSee('name="branch_id"', false)->assertDontSee('Branch Vehicles')->assertDontSee('Edit Profile');

            $csv = $this->get('/payment-report/export' . $query)->assertOk()->streamedContent();
            $this->assertStringContainsString('Own Customer', $csv);
            $this->assertStringNotContainsString('Other Customer', $csv);
        }
    }

    public function test_other_admin_pages_are_closed_to_report_users_and_guests(): void
    {
        $adminRoutes = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => in_array('admin.panel', $route->gatherMiddleware(), true)
            && in_array('GET', $route->methods(), true) && !str_contains($route->uri(), '{') && !str_starts_with($route->uri(), 'payment-report'));
        $this->assertGreaterThan(10, $adminRoutes->count());

        foreach ($adminRoutes as $route) {
            $this->get('/' . $route->uri())->assertRedirect('/login');
        }
        $this->get('/payment-report/export')->assertRedirect('/login');

        $user = $this->loginAsReportUser();
        foreach ($adminRoutes as $route) {
            $this->get('/' . $route->uri())->assertRedirect(route('payment.report'));
        }
        $this->post('/branchsave', ['name' => 'Hack'])->assertForbidden();

        $user->delete();
        $this->get('/payment-report')->assertRedirect('/login');
    }

    public function test_admin_still_sees_every_branch(): void
    {
        $this->post('/loginprocess', ['email' => 'nobody@example.com', 'password' => 'x'])->assertSessionHas('error', 'User Not Found');
        $this->loginAsAdmin();

        $this->get('/payment-report')->assertOk()->assertSee('Own Customer')->assertSee('Other Customer')->assertSee('name="branch_id"', false);
        $this->get('/dashboard')->assertOk()->assertSee('Report Users');
        $this->get('/vehicleshow')->assertOk()->assertSee('Every Price');
        $this->get('/branchshow')->assertOk();
        $this->get('/logout')->assertRedirect('/login');
        $this->get('/dashboard')->assertRedirect('/login');
    }
}
