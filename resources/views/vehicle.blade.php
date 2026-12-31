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
                        <div class="col-md-4">
                            <label class="form-label">Branch</label>
                            <select class="form-select" name="branch_id" required>
                                <option value="">Select branch</option>
                                @foreach ($branches as $branch)
                                    <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Vehicle Name</label>
                            <input type="text" class="form-control" name="name" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Quantity</label>
                            <input type="number" class="form-control" name="quantity" min="1" value="1" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">First Minutes</label>
                            <input type="number" class="form-control" name="time" min="1" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">First Price</label>
                            <input type="number" class="form-control" name="price" step="0.01" min="0" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Every Minutes</label>
                            <input type="number" class="form-control" name="every_minutes" min="1" placeholder="Blank = Same As First" data-every-field>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Every Price</label>
                            <input type="number" class="form-control" name="every_price" step="0.01" min="0" placeholder="Blank = Same As First" data-every-field>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Buffer Time (min)</label>
                            <input type="number" class="form-control" name="buffer_time" min="0" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Vehicle Id Scanner</label>
                            <select class="form-select" name="scanner_enabled">
                                <option value="0">Off</option>
                                <option value="1">On</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Vehicle Id Number</label>
                            <select class="form-select" name="vehicle_number_required">
                                <option value="0">Off</option>
                                <option value="1">On</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">IoT Control</label>
                            <select class="form-select" name="iot_enabled">
                                <option value="0">Off</option>
                                <option value="1">On</option>
                            </select>
                        </div>
                        <div class="col-12">
                            <button class="btn btn-primary" type="submit">Add Vehicle</button>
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
                                    <th>First Minutes</th>
                                    <th>First Price</th>
                                    <th>Every Minutes</th>
                                    <th>Every Price</th>
                                    <th data-priority="10003">Buffer</th>
                                    <th data-priority="10003">Scanner</th>
                                    <th data-priority="10003">Vehicle No.</th>
                                    <th data-priority="10003">IoT</th>
                                    <th data-priority="1">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($vehicles as $index => $vehicle)
                                    <tr>
                                        <td>{{ $index + 1 }}</td>
                                        <td>{{ $vehicle->branch?->name }}</td>
                                        <td>{{ $vehicle->name }}</td>
                                        <td>{{ number_format($vehicle->quantity) }}</td>
                                        <td>{{ $vehicle->time }} min</td>
                                        <td>{{ $vehicle->price }}</td>
                                        <td>{{ $vehicle->every_minutes ? $vehicle->every_minutes . ' min' : '-' }}</td>
                                        <td>{{ $vehicle->every_price ?? '-' }}</td>
                                        <td>{{ $vehicle->buffer_time }} min</td>
                                        <td>{{ $vehicle->scanner_enabled ? 'On' : 'Off' }}</td>
                                        <td>{{ $vehicle->vehicle_number_required ? 'On' : 'Off' }}</td>
                                        <td>{{ $vehicle->iot_enabled ? 'On' : 'Off' }}</td>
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
        // Every Minutes and Every Price only work together: filling one makes the other required.
        const everyFields = Array.from(document.querySelectorAll('[data-every-field]'));
        const syncEveryFields = () => {
            const needed = everyFields.some((field) => field.value !== '');
            everyFields.forEach((field) => field.required = needed);
        };
        everyFields.forEach((field) => field.addEventListener('input', syncEveryFields));
        syncEveryFields();
    });
</script>
