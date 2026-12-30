<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\BranchVehicle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;

class VehicleController extends Controller
{
    public function vehicleshow()
    {
        $vehicles = BranchVehicle::with('branch')->orderByDesc('id')->get();
        $branches = Branch::orderBy('name')->get();

        return view('vehicle', compact('vehicles', 'branches'));
    }

    public function vehiclesave(Request $request): RedirectResponse
    {
        BranchVehicle::create($this->validated($request));

        return redirect()->route('vehicleshow')->with('success', 'Branch vehicle added successfully.');
    }

    public function vehicleupdate(BranchVehicle $vehicle)
    {
        $branches = Branch::orderBy('name')->get();

        return view('vehicleupdate', compact('vehicle', 'branches'));
    }

    public function vehicleedit(Request $request, BranchVehicle $vehicle): RedirectResponse
    {
        $vehicle->update($this->validated($request));

        return redirect()->route('vehicleshow')->with('success', 'Branch vehicle updated successfully.');
    }

    public function vehicledelete(BranchVehicle $vehicle): RedirectResponse
    {
        $vehicle->delete();

        return redirect()->route('vehicleshow')->with('success', 'Branch vehicle deleted successfully.');
    }

    public function branchSettings(Branch $branch): JsonResponse
    {
        return response()->json([
            'buffer_time' => (int) $branch->buffer_time,
            'scanner_enabled' => (int) $branch->scanner_enabled,
            'vehicle_number_required' => (int) $branch->vehicle_number_required,
            'iot_enabled' => (int) $branch->iot_enabled,
        ]);
    }

    public function branchSettingsSave(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'exists:branches,id'],
            'buffer_time' => ['required', 'integer', 'min:0'],
            'scanner_enabled' => ['nullable', 'boolean'],
            'vehicle_number_required' => ['nullable', 'boolean'],
            'iot_enabled' => ['nullable', 'boolean'],
        ]);

        Branch::findOrFail($validated['branch_id'])->update([
            'buffer_time' => $validated['buffer_time'],
            'scanner_enabled' => $request->boolean('scanner_enabled'),
            'vehicle_number_required' => $request->boolean('vehicle_number_required'),
            'iot_enabled' => $request->boolean('iot_enabled'),
        ]);

        return redirect()->route('vehicleshow')->with('success', 'Branch settings saved successfully.');
    }

    protected function validated(Request $request): array
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'exists:branches,id'],
            'name' => ['required', 'string', 'max:255'],
            'quantity' => ['required', 'integer', 'min:1'],
            'price' => ['required', 'numeric', 'min:0'],
            'time' => ['required', 'integer', 'min:1'],
        ]);

        return $validated;
    }
}
