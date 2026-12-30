@include('masterlayout.masterlayout', ['title' => 'Branch Vehicles'])

<div class="content-page">
    <div class="content">
        <div class="container-fluid">
            <div class="py-3 d-flex justify-content-between align-items-center">
                <h4 class="fs-18 fw-semibold m-0">Branch Vehicles</h4>
            </div>

            @if (session('success'))
                <div class="alert alert-success">{{ session('success') }}</div>
            @endif

            <div class="card mb-3">
                <div class="card-body">
                    <form class="row g-3" action="{{ route('vehiclesave') }}" method="post">
                        @csrf
                        <div class="col-md-3">
                            <label class="form-label">Branch</label>
                            <select class="form-select" name="branch_id" required>
                                <option value="">Select branch</option>
                                @foreach ($branches as $branch)
                                    <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Vehicle Name</label>
                            <input type="text" class="form-control" name="name" required>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">Quantity</label>
                            <input type="number" class="form-control" name="quantity" min="1" value="1" required>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">Price</label>
                            <input type="number" class="form-control" step="0.01" name="price" min="0" required>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">Time (min)</label>
                            <input type="number" class="form-control" name="time" min="1" required>
                        </div>
                        <div class="col-12">
                            <button class="btn btn-primary" type="submit">Add Vehicle</button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="card mb-3">
                <div class="card-header">
                    <h5 class="card-title mb-0">Branch Settings</h5>
                </div>
                <div class="card-body">
                    <form class="row g-3" id="branchSettingsForm" action="{{ route('vehicle.branch-settings.save') }}" method="post">
                        @csrf
                        <div class="col-md-3">
                            <label class="form-label">Branch</label>
                            <select class="form-select" name="branch_id" id="settingsBranchSelect" autocomplete="off" required>
                                <option value="">Select branch</option>
                                @foreach ($branches as $branch)
                                    <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-9 d-flex align-items-end">
                            <button class="btn btn-secondary d-none" type="button" id="getBranchSettings">Get Data</button>
                            <span class="text-danger ms-2 d-none" id="branchSettingsError">Could not load data. Please try again.</span>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Buffer Time (min)</label>
                            <input type="number" class="form-control" name="buffer_time" min="0" data-setting disabled required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Vehicle Id Scanner</label>
                            <select class="form-select" name="scanner_enabled" data-setting disabled>
                                <option value="0">Off</option>
                                <option value="1">On</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Vehicle Id Number</label>
                            <select class="form-select" name="vehicle_number_required" data-setting disabled>
                                <option value="0">Off</option>
                                <option value="1">On</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">IoT Control</label>
                            <select class="form-select" name="iot_enabled" data-setting disabled>
                                <option value="0">Off</option>
                                <option value="1">On</option>
                            </select>
                        </div>
                        <div class="col-12">
                            <button class="btn btn-primary" type="submit" data-setting disabled>Save</button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="card">
                <div class="card-header">
                    <h5 class="card-title mb-0">Branch Vehicle List</h5>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table id="datatable" class="table table-bordered dt-responsive nowrap">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Branch</th>
                                    <th>Vehicle</th>
                                    <th>Quantity</th>
                                    <th>Price</th>
                                    <th>Time</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($vehicles as $index => $vehicle)
                                    <tr>
                                        <td>{{ $index + 1 }}</td>
                                        <td>{{ $vehicle->branch?->name }}</td>
                                        <td>{{ $vehicle->name }}</td>
                                        <td>{{ number_format($vehicle->quantity) }}</td>
                                        <td>{{ $vehicle->price }}</td>
                                        <td>{{ $vehicle->time }} min</td>
                                        <td>
                                            <a href="{{ route('vehicleupdate', $vehicle) }}" class="btn btn-sm btn-primary">Edit</a>
                                            <a href="{{ route('vehicledelete', $vehicle) }}" class="btn btn-sm btn-danger">Delete</a>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    document.addEventListener('DOMContentLoaded', () => {
        const form = document.getElementById('branchSettingsForm');
        const branchSelect = document.getElementById('settingsBranchSelect');
        const getButton = document.getElementById('getBranchSettings');
        const error = document.getElementById('branchSettingsError');
        const controls = form.querySelectorAll('[data-setting]');
        const settingsUrl = @json(route('vehicle.branch-settings', ['branch' => '__ID__']));

        // Fields stay locked until the branch's data is loaded, so saved values are not overwritten by blanks.
        function lockFields() {
            controls.forEach((control) => {
                control.disabled = true;
                if (control.name) {
                    control.value = control.tagName === 'SELECT' ? '0' : '';
                }
            });
        }

        branchSelect.addEventListener('change', () => {
            lockFields();
            error.classList.add('d-none');
            getButton.classList.toggle('d-none', !branchSelect.value);
        });

        getButton.addEventListener('click', async () => {
            const branchId = branchSelect.value;
            error.classList.add('d-none');

            try {
                const response = await fetch(settingsUrl.replace('__ID__', branchId), {
                    headers: { 'Accept': 'application/json' }
                });

                if (!response.ok) {
                    throw new Error('Request failed');
                }

                const settings = await response.json();

                // Ignore a late answer for a branch that is no longer selected.
                if (branchSelect.value !== branchId) {
                    return;
                }

                controls.forEach((control) => {
                    if (control.name) {
                        control.value = String(settings[control.name]);
                    }
                    control.disabled = false;
                });
            } catch (e) {
                if (branchSelect.value === branchId) {
                    lockFields();
                    error.classList.remove('d-none');
                }
            }
        });
    });
</script>
