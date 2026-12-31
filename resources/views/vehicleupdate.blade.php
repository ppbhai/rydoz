@include('masterlayout.masterlayout', ['title' => 'Edit Branch Vehicle'])

<div class="content-page">
    <div class="content">
        <div class="container-fluid">
            <div class="py-3 d-flex justify-content-between align-items-center">
                <h4 class="fs-18 fw-semibold m-0">Edit Branch Vehicle</h4>
            </div>

            <div class="card">
                <div class="card-body">
                    <form class="row g-3" action="{{ route('vehicleedit', $vehicle) }}" method="post">
                        @csrf
                        <div class="col-md-4">
                            <label class="form-label">Branch</label>
                            <select class="form-select" name="branch_id" required>
                                @foreach ($branches as $branch)
                                    <option value="{{ $branch->id }}" @selected($vehicle->branch_id == $branch->id)>{{ $branch->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Vehicle Name</label>
                            <input type="text" class="form-control" name="name" value="{{ $vehicle->name }}" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Quantity</label>
                            <input type="number" class="form-control" name="quantity" min="1" value="{{ $vehicle->quantity }}" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">First Minutes</label>
                            <input type="number" class="form-control" name="time" min="1" value="{{ $vehicle->time }}" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">First Price</label>
                            <input type="number" class="form-control" name="price" step="0.01" min="0" value="{{ $vehicle->price }}" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Every Minutes</label>
                            <input type="number" class="form-control" name="every_minutes" min="1" value="{{ $vehicle->every_minutes }}" placeholder="Blank = Same As First" data-every-field>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Every Price</label>
                            <input type="number" class="form-control" name="every_price" step="0.01" min="0" value="{{ $vehicle->every_price }}" placeholder="Blank = Same As First" data-every-field>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Buffer Time (min)</label>
                            <input type="number" class="form-control" name="buffer_time" min="0" value="{{ $vehicle->buffer_time }}" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Vehicle Id Scanner</label>
                            <select class="form-select" name="scanner_enabled">
                                <option value="0" @selected(!$vehicle->scanner_enabled)>Off</option>
                                <option value="1" @selected($vehicle->scanner_enabled)>On</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Vehicle Id Number</label>
                            <select class="form-select" name="vehicle_number_required">
                                <option value="0" @selected(!$vehicle->vehicle_number_required)>Off</option>
                                <option value="1" @selected($vehicle->vehicle_number_required)>On</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">IoT Control</label>
                            <select class="form-select" name="iot_enabled">
                                <option value="0" @selected(!$vehicle->iot_enabled)>Off</option>
                                <option value="1" @selected($vehicle->iot_enabled)>On</option>
                            </select>
                        </div>
                        <div class="col-12">
                            <button class="btn btn-primary" type="submit">Update Vehicle</button>
                        </div>
                    </form>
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
