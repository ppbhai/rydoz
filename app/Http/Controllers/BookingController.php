<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\BookingRide;
use App\Models\Branch;
use App\Models\BranchVehicle;
use App\Models\FreeTrial;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BookingController extends Controller
{
    public function bookingList(Request $request)
    {
        $rides = $this->paidRideQuery($request)->get();
        $branches = Branch::orderBy('name')->get();

        return view('complete-booking', compact('rides', 'branches'));
    }

    public function pendingBookingList(Request $request)
    {
        $bookings = $this->pendingBookingQuery($request)->get();
        $branches = Branch::orderBy('name')->get();

        return view('pending-booking', compact('bookings', 'branches'));
    }

    /** Remove one vehicle that is not assigned yet. The other vehicles of the booking stay. */
    public function deletePendingRide(BookingRide $ride): RedirectResponse
    {
        $deleted = DB::transaction(function () use ($ride) {
            // Checked by the delete itself, because staff may assign the vehicle at this moment.
            if (!BookingRide::whereKey($ride->id)->where('status', 'pending')->delete()) {
                return false;
            }

            $ride->booking->refreshFromRides();

            return true;
        });

        return $deleted
            ? back()->with('success', $ride->vehicle_name . ' deleted from the booking of ' . $ride->booking->name . '.')
            : back()->with('error', $ride->vehicle_name . ' is already assigned, so it cannot be deleted.');
    }

    public function discountedBookingList(Request $request)
    {
        $rides = $this->discountedRideQuery($request)->get();
        $branches = Branch::orderBy('name')->get();

        return view('discounted-booking', compact('rides', 'branches'));
    }

    public function exportCompletedBookings(Request $request): StreamedResponse
    {
        $rides = $this->paidRideQuery($request)->get();

        return $this->streamPaidRidesCsv($rides, 'completed-bookings-' . now()->format('Ymd-His') . '.csv');
    }

    public function exportPendingBookings(Request $request): StreamedResponse
    {
        $bookings = $this->pendingBookingQuery($request)->get();

        return $this->streamPendingBookingsCsv($bookings, 'pending-bookings-' . now()->format('Ymd-His') . '.csv');
    }

    public function exportDiscountedBookings(Request $request): StreamedResponse
    {
        $rides = $this->discountedRideQuery($request)->get();

        return $this->streamPaidRidesCsv($rides, 'discounted-bookings-' . now()->format('Ymd-His') . '.csv');
    }

    public function paymentReport(Request $request)
    {
        $branches = Branch::orderBy('name')->get();

        return view('payment-report', array_merge(
            $this->paymentReportData($request),
            compact('branches')
        ));
    }

    public function exportPaymentReport(Request $request): StreamedResponse
    {
        return $this->streamPaymentReportCsv(
            $this->paymentReportData($request),
            'payment-report-' . now()->format('Ymd-His') . '.csv'
        );
    }

    public function freeTrialList(Request $request)
    {
        $freeTrials = $this->freeTrialQuery($request)->get();
        $branches = Branch::orderBy('name')->get();
        $vehicleNamesByBranch = $this->vehicleNamesByBranch();
        $allVehicleNames = $vehicleNamesByBranch->flatten()->unique()->sort()->values();

        return view('free-trials', compact('freeTrials', 'branches', 'vehicleNamesByBranch', 'allVehicleNames'));
    }

    public function exportFreeTrials(Request $request): StreamedResponse
    {
        $freeTrials = $this->freeTrialQuery($request)->get();

        return $this->streamFreeTrialsCsv($freeTrials, 'free-trials-' . now()->format('Ymd-His') . '.csv');
    }

    protected function freeTrialQuery(Request $request)
    {
        return FreeTrial::with('branch')
            ->when($request->filled('branch_id') && $request->branch_id !== 'all', function ($query) use ($request) {
                $query->where('branch_id', $request->branch_id);
            })
            ->when($request->filled('vehicle_name') && $request->vehicle_name !== 'all', function ($query) use ($request) {
                $query->where('vehicle_name', $request->vehicle_name);
            })
            ->when($request->filled('from_date'), function ($query) use ($request) {
                $query->whereDate('assigned_at', '>=', $this->limitedReportDate($request->from_date));
            })
            ->when($request->filled('to_date'), function ($query) use ($request) {
                $query->whereDate('assigned_at', '<=', $this->limitedReportDate($request->to_date));
            })
            ->latest('assigned_at');
    }

    /**
     * Distinct vehicle names per branch, used to populate the vehicle filter
     * once a branch is chosen (or every vehicle name across branches when
     * "All branches" is selected).
     */
    protected function vehicleNamesByBranch(): \Illuminate\Support\Collection
    {
        return BranchVehicle::query()
            ->orderBy('name')
            ->get(['branch_id', 'name'])
            ->groupBy('branch_id')
            ->map(fn ($vehicles) => $vehicles->pluck('name')->unique()->values());
    }

    protected function streamFreeTrialsCsv($freeTrials, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($freeTrials) {
            $handle = fopen('php://output', 'w');

            fputcsv($handle, [
                'No.',
                'Branch',
                'Vehicle',
                'Vehicle ID',
                'Assigned At',
                'Battery % Start',
                'Battery % End',
                'Status',
            ]);

            $rowNumber = 1;

            foreach ($freeTrials as $freeTrial) {
                fputcsv($handle, [
                    $rowNumber++,
                    $freeTrial->branch?->name ?: '-',
                    $freeTrial->vehicle_name ?: '-',
                    $freeTrial->scooter_id ?: '-',
                    $freeTrial->assigned_at?->format('Y-m-d H:i:s') ?: '-',
                    $freeTrial->battery_percent_start !== null ? $freeTrial->battery_percent_start . '%' : '-',
                    $freeTrial->battery_percent_end !== null ? $freeTrial->battery_percent_end . '%' : '-',
                    ucfirst($freeTrial->status),
                ]);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Paid vehicles. A vehicle is listed as soon as it is paid, also when other
     * vehicles of the same booking are still open.
     */
    protected function paidRideQuery(Request $request)
    {
        return BookingRide::with('booking.branchRelation')
            ->whereNotNull('paid_at')
            ->when($request->filled('branch_id') && $request->branch_id !== 'all', function ($query) use ($request) {
                $query->whereHas('booking', fn ($booking) => $booking->where('branch_id', $request->branch_id));
            })
            ->when($request->filled('from_date'), function ($query) use ($request) {
                $query->whereDate('paid_at', '>=', $this->limitedReportDate($request->from_date));
            })
            ->when($request->filled('to_date'), function ($query) use ($request) {
                $query->whereDate('paid_at', '<=', $this->limitedReportDate($request->to_date));
            })
            ->latest('paid_at')
            ->latest('booking_id')
            ->orderBy('id');
    }

    protected function discountedRideQuery(Request $request)
    {
        return $this->paidRideQuery($request)
            ->whereHas('booking', fn ($booking) => $booking->where('discount_amount', '>', 0));
    }

    protected function allBookingReportQuery(Request $request)
    {
        return Booking::query()
            ->where('status', '!=', 'cancelled')
            ->when($request->filled('branch_id') && $request->branch_id !== 'all', function ($query) use ($request) {
                $query->where('branch_id', $request->branch_id);
            })
            ->when($request->filled('from_date') || $request->filled('to_date'), function ($query) use ($request) {
                $query->where(function ($dateQuery) use ($request) {
                    $dateQuery
                        ->where(function ($createdQuery) use ($request) {
                            $this->applyDateRange($createdQuery, $request, 'created_at');
                        })
                        ->orWhere(function ($paidQuery) use ($request) {
                            $this->applyDateRange($paidQuery, $request, 'paid_at');
                        });
                });
            });
    }

    /** Bookings with every vehicle paid. */
    protected function completedBookingQuery(Request $request)
    {
        return Booking::query()
            ->where('status', 'completed')
            ->when($request->filled('branch_id') && $request->branch_id !== 'all', function ($query) use ($request) {
                $query->where('branch_id', $request->branch_id);
            })
            ->when($request->filled('from_date'), function ($query) use ($request) {
                $query->whereDate('paid_at', '>=', $this->limitedReportDate($request->from_date));
            })
            ->when($request->filled('to_date'), function ($query) use ($request) {
                $query->whereDate('paid_at', '<=', $this->limitedReportDate($request->to_date));
            })
            ->latest('paid_at')
            ->latest('id');
    }

    protected function applyDateRange($query, Request $request, string $column): void
    {
        if ($request->filled('from_date')) {
            $query->whereDate($column, '>=', $this->limitedReportDate($request->from_date));
        }

        if ($request->filled('to_date')) {
            $query->whereDate($column, '<=', $this->limitedReportDate($request->to_date));
        }
    }

    protected function limitedReportDate(?string $date): string
    {
        return min((string) $date, today()->toDateString());
    }

    /** Open bookings with only their unpaid vehicles; the paid ones are in the completed list. */
    protected function pendingBookingQuery(Request $request)
    {
        return Booking::with(['rides' => fn ($query) => $query->whereNull('paid_at')->orderBy('id'), 'branchRelation'])
            ->whereIn('status', ['otp_pending', 'pending', 'ongoing', 'payment_pending'])
            ->when($request->filled('branch_id') && $request->branch_id !== 'all', function ($query) use ($request) {
                $query->where('branch_id', $request->branch_id);
            })
            ->when($request->filled('from_date'), function ($query) use ($request) {
                $query->whereDate('created_at', '>=', $this->limitedReportDate($request->from_date));
            })
            ->when($request->filled('to_date'), function ($query) use ($request) {
                $query->whereDate('created_at', '<=', $this->limitedReportDate($request->to_date));
            })
            ->latest('id');
    }

    protected function paymentReportData(Request $request): array
    {
        $rides = $this->paidRideQuery($request)->get();

        return [
            'rides' => $rides,
            'totalAmount' => (float) $rides->sum('final_charge'),
            'onlineAmount' => (float) $rides->where('payment_method', 'online')->sum('final_charge'),
            'cashAmount' => (float) $rides->where('payment_method', 'cash')->sum('final_charge'),
            'discountAmount' => (float) $rides->sum('discount_amount'),
            'totalRideCount' => $rides->count(),
            'vehicleBookingCounts' => $rides
                ->groupBy('vehicle_name')
                ->map(fn ($vehicleRides) => $vehicleRides->count())
                ->sortKeys(),
            'totalBookingCount' => $this->allBookingReportQuery($request)->count(),
            'pendingBookingCount' => $this->pendingBookingQuery($request)->count(),
            'completedBookingCount' => $this->completedBookingQuery($request)->count(),
            'discountedBookingCount' => $this->discountedRideQuery($request)->reorder()->distinct()->count('booking_id'),
        ];
    }

    /** One line per paid vehicle, for the completed and discounted lists. */
    protected function streamPaidRidesCsv($rides, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($rides) {
            $handle = fopen('php://output', 'w');

            fputcsv($handle, [
                'No.',
                'Branch',
                'Booking ID',
                'Date',
                'Name',
                'Mobile No.',
                'Vehicle',
                'Vehicle ID',
                'Assign Ride Time',
                'Actual Time',
                'Actual Vehicle On Time',
                'Battery Percentage When Assign',
                'Battery Percentage When Complete',
                'Used Battery',
                'Total KM',
                'Average Speed',
                'Total Amount',
                'Discount',
                'Final Payment',
                'Payment Method',
            ]);

            $rowNumber = 1;

            foreach ($rides as $ride) {
                $booking = $ride->booking;
                $usedBattery = $ride->assign_battery_percent !== null && $ride->complete_battery_percent !== null
                    ? max(0, (int) $ride->assign_battery_percent - (int) $ride->complete_battery_percent)
                    : null;

                fputcsv($handle, [
                    $rowNumber++,
                    $booking->branchRelation?->name ?: $booking->branch_name ?: $booking->branch ?: '-',
                    $booking->id,
                    $ride->paid_at->format('Y-m-d H:i:s'),
                    $booking->name,
                    $booking->mobile,
                    $ride->vehicle_name ?: '-',
                    $ride->ride_number ?: '-',
                    $ride->start_time?->format('Y-m-d H:i:s') ?: '-',
                    $ride->actual_minutes ? $ride->actual_minutes . ' min' : '-',
                    $this->formatActualScooterOnTime($ride->actual_scooter_on_seconds),
                    $ride->assign_battery_percent !== null ? $ride->assign_battery_percent . '%' : '-',
                    $ride->complete_battery_percent !== null ? $ride->complete_battery_percent . '%' : '-',
                    $usedBattery !== null ? $usedBattery . '%' : '-',
                    $ride->trip_distance_km !== null ? number_format((float) $ride->trip_distance_km, 3, '.', '') : '-',
                    $ride->average_speed_kph !== null ? number_format((float) $ride->average_speed_kph, 2, '.', '') : '-',
                    number_format((float) $ride->charge, 2, '.', ''),
                    number_format((float) $ride->discount_amount, 2, '.', ''),
                    number_format((float) $ride->final_charge, 2, '.', ''),
                    $ride->payment_method ?: '-',
                ]);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /** One line per unpaid vehicle. A booking without vehicles yet still gets one line. */
    protected function streamPendingBookingsCsv($bookings, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($bookings) {
            $handle = fopen('php://output', 'w');

            fputcsv($handle, [
                'Booking ID',
                'Branch',
                'Name',
                'Mobile',
                'Sent OTP',
                'Status',
                'Vehicle',
                'Vehicle ID',
                'Actual Time',
                'Actual Vehicle On Time',
                'Total KM',
                'Average Speed',
                'Document Type',
                'Total Amount',
                'Discount Amount',
                'Discount Reason',
                'Final Amount',
                'Payment Method',
                'Created At',
                'Paid At',
            ]);

            foreach ($bookings as $booking) {
                foreach ($booking->rides->all() ?: [null] as $ride) {
                    fputcsv($handle, [
                        $booking->id,
                        $booking->branchRelation?->name ?: $booking->branch_name ?: $booking->branch ?: '-',
                        $booking->name,
                        $booking->mobile,
                        $booking->otp ?: '-',
                        $ride ? Booking::statusForRides(collect([$ride])) : $booking->status,
                        $ride?->vehicle_name ?: '-',
                        $ride?->ride_number ?: '-',
                        $ride?->actual_minutes ? $ride->actual_minutes . ' min' : '-',
                        $this->formatActualScooterOnTime($ride?->actual_scooter_on_seconds),
                        $ride?->trip_distance_km !== null ? number_format((float) $ride->trip_distance_km, 3, '.', '') . ' km' : '-',
                        $ride?->average_speed_kph !== null ? number_format((float) $ride->average_speed_kph, 2, '.', '') . ' km/h' : '-',
                        $booking->document_type ?: 'Not selected',
                        number_format((float) $ride?->charge, 2, '.', ''),
                        // Not paid yet, so there is no discount, method or payment date.
                        '0.00',
                        '-',
                        number_format((float) $ride?->charge, 2, '.', ''),
                        '-',
                        $booking->created_at?->format('Y-m-d H:i:s'),
                        null,
                    ]);
                }
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    protected function streamPaymentReportCsv(array $reportData, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($reportData) {
            $handle = fopen('php://output', 'w');

            fputcsv($handle, ['Payment Report Summary']);
            fputcsv($handle, ['Total Ride', $reportData['totalRideCount']]);

            foreach ($reportData['vehicleBookingCounts'] as $vehicleName => $vehicleCount) {
                fputcsv($handle, [$vehicleName, $vehicleCount]);
            }

            fputcsv($handle, ['Total Booking', $reportData['totalBookingCount']]);
            fputcsv($handle, ['Pending Booking', $reportData['pendingBookingCount']]);
            fputcsv($handle, ['Completed Booking', $reportData['completedBookingCount']]);
            fputcsv($handle, ['Discounted Booking', $reportData['discountedBookingCount']]);
            fputcsv($handle, ['Total Payment', number_format($reportData['totalAmount'], 2, '.', '')]);
            fputcsv($handle, ['Cash Payment', number_format($reportData['cashAmount'], 2, '.', '')]);
            fputcsv($handle, ['Online Payment', number_format($reportData['onlineAmount'], 2, '.', '')]);
            fputcsv($handle, ['Discount Amount', number_format($reportData['discountAmount'], 2, '.', '')]);
            fputcsv($handle, []);

            fputcsv($handle, [
                '#',
                'Booking ID',
                'Branch',
                'Name',
                'Mobile',
                'Vehicle',
                'Vehicle ID',
                'Total',
                'Discount',
                'Final',
                'Method',
                'Reason',
                'Paid At',
            ]);

            $rowNumber = 1;

            foreach ($reportData['rides'] as $ride) {
                $booking = $ride->booking;

                fputcsv($handle, [
                    $rowNumber++,
                    $booking->id,
                    $booking->branchRelation?->name ?: $booking->branch_name ?: $booking->branch ?: '-',
                    $booking->name,
                    $booking->mobile,
                    $ride->vehicle_name ?: '-',
                    $ride->ride_number ?: '-',
                    number_format((float) $ride->charge, 2, '.', ''),
                    number_format((float) $ride->discount_amount, 2, '.', ''),
                    number_format((float) $ride->final_charge, 2, '.', ''),
                    $ride->payment_method ?: '-',
                    $ride->discount_reason ?: ($booking->discount_reason ?: '-'),
                    $ride->paid_at->format('Y-m-d H:i:s'),
                ]);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    protected function formatActualScooterOnTime($seconds): string
    {
        if ($seconds === null || $seconds === '') {
            return '-';
        }

        return gmdate('H:i:s', max(0, (int) $seconds));
    }
}
