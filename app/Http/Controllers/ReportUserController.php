<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\ReportUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReportUserController extends Controller
{
    public function index()
    {
        $reportUsers = ReportUser::with('branch')->orderBy('name')->get();
        $branches = Branch::orderBy('name')->get();

        return view('report-user', compact('reportUsers', 'branches'));
    }

    public function store(Request $request): RedirectResponse
    {
        ReportUser::create($this->validated($request));

        return redirect()->route('report-users.index')->with('success', 'User added successfully.');
    }

    public function edit(ReportUser $reportUser)
    {
        $branches = Branch::orderBy('name')->get();

        return view('report-user-update', compact('reportUser', 'branches'));
    }

    public function update(Request $request, ReportUser $reportUser): RedirectResponse
    {
        $validated = $this->validated($request, $reportUser);

        if (empty($validated['password'])) {
            unset($validated['password']);
        }

        $reportUser->update($validated);

        return redirect()->route('report-users.index')->with('success', 'User updated successfully.');
    }

    public function destroy(ReportUser $reportUser): RedirectResponse
    {
        $reportUser->delete();

        return redirect()->route('report-users.index')->with('success', 'User deleted successfully.');
    }

    protected function validated(Request $request, ?ReportUser $reportUser = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'branch_id' => ['required', 'exists:branches,id'],
            // Admins log in on the same page, so an email can belong to only one of them.
            'email' => ['required', 'email', 'max:255', Rule::unique('report_users', 'email')->ignore($reportUser?->id), Rule::unique('admins', 'email')],
            'password' => [$reportUser ? 'nullable' : 'required', 'string', 'min:4', 'confirmed'],
        ]);
    }
}
