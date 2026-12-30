<?php

namespace App\Http\Middleware;

use App\Models\ReportUser;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;

/**
 * Admins can open every admin page. Report users can only open the payment
 * report, always limited to their own branch. Everyone else must log in.
 */
class AdminPanelAccess
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->session()->has('admindata')) {
            return $next($request);
        }

        // Read fresh on every request, so a branch change or delete applies at once.
        $reportUser = ReportUser::find($request->session()->get('report_user_id'));

        if (!$reportUser) {
            $request->session()->forget('report_user_id');

            return $request->expectsJson() ? abort(401) : redirect('/login');
        }

        if (!$request->routeIs('payment.report', 'payment.report.export')) {
            return $request->isMethod('GET') && !$request->expectsJson()
                ? redirect()->route('payment.report')
                : abort(403);
        }

        // The report queries filter on branch_id, so overwrite whatever the URL asked for.
        $request->merge(['branch_id' => $reportUser->branch_id]);
        View::share('panelReportUser', $reportUser);

        return $next($request);
    }
}
