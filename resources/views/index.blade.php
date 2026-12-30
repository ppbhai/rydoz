@include('masterlayout.masterlayout', ['title' => 'Dashboard'])

<div class="content-page">
    <div class="content">
        <div class="container-fluid">
            <div class="py-3 d-flex align-items-center justify-content-between">
                <h4 class="fs-18 fw-semibold m-0">Dashboard</h4>
            </div>

            <div class="row g-3">
                <div class="col-md-6 col-xl-3">
                    <div class="card">
                        <div class="card-body">
                            <h6 class="text-muted mb-2">Branches</h6>
                            <h3 class="mb-0">{{ number_format($totalBranches) }}</h3>
                        </div>
                    </div>
                </div>
                <div class="col-md-6 col-xl-3">
                    <div class="card">
                        <div class="card-body">
                            <h6 class="text-muted mb-2">Branch Users</h6>
                            <h3 class="mb-0">{{ number_format($totalCustomers) }}</h3>
                        </div>
                    </div>
                </div>
                <div class="col-md-6 col-xl-3">
                    <div class="card">
                        <div class="card-body">
                            <h6 class="text-muted mb-2">Active Bookings</h6>
                            <h3 class="mb-0">{{ number_format($taskPending) }}</h3>
                        </div>
                    </div>
                </div>
                <div class="col-md-6 col-xl-3">
                    <div class="card">
                        <div class="card-body">
                            <h6 class="text-muted mb-2">Completed Bookings</h6>
                            <h3 class="mb-0">{{ number_format($totalDeals) }}</h3>
                        </div>
                    </div>
                </div>
                <div class="col-md-6 col-xl-6">
                    <div class="card">
                        <div class="card-body">
                            <h6 class="text-muted mb-2">Collected Revenue</h6>
                            <h3 class="mb-0">Rs {{ number_format($totalRevenue, 2) }}</h3>
                        </div>
                    </div>
                </div>
                <div class="col-md-6 col-xl-6">
                    <div class="card">
                        <div class="card-body">
                            <h6 class="text-muted mb-2">Vehicle Capacity</h6>
                            <h3 class="mb-0">{{ number_format($totalVehicles) }}</h3>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card mt-3" data-live-dashboard>
                <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <div>
                        <h5 class="card-title mb-0">Live Dashboard</h5>
                        <div class="text-muted small" data-live-reported-at>
                            {{ $liveDashboardStats['reported_at'] ? 'Last update: ' . $liveDashboardStats['reported_at'] : 'Waiting for live app update' }}
                        </div>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <div style="min-width: 220px;">
                            <select class="form-select" id="liveBranchSelect">
                                @foreach ($branches as $branch)
                                    <option value="{{ $branch->id }}" @selected($selectedBranchId === $branch->id)>{{ $branch->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div style="min-width: 220px;">
                            <select class="form-select" id="liveVehicleSelect">
                                <option value="">All vehicles</option>
                                @foreach ($liveDashboardStats['vehicles'] as $vehicle)
                                    <option value="{{ $vehicle['id'] }}" @selected($selectedVehicleId === $vehicle['id'])>
                                        {{ $vehicle['name'] }} ({{ $vehicle['quantity'] }})
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-md-6 col-xl">
                            <div class="border rounded p-3 h-100">
                                <h6 class="text-muted mb-2">Total</h6>
                                <h3 class="mb-0" data-live-stat="total_scooters">{{ number_format($liveDashboardStats['total_scooters']) }}</h3>
                                <small class="text-muted d-block mt-1">Vehicle set for this branch</small>
                            </div>
                        </div>
                        <div class="col-md-6 col-xl">
                            <div class="border rounded p-3 h-100">
                                <h6 class="text-muted mb-2">Ongoing Ride</h6>
                                <h3 class="mb-0" data-live-stat="ongoing_rides">{{ number_format($liveDashboardStats['ongoing_rides']) }}</h3>
                                <small class="text-muted d-block mt-1">Rented out right now</small>
                            </div>
                        </div>
                        <div class="col-md-6 col-xl">
                            <div class="border rounded p-3 h-100">
                                <h6 class="text-muted mb-2">Available</h6>
                                <h3 class="mb-0" data-live-stat="available_scooters">{{ number_format($liveDashboardStats['available_scooters']) }}</h3>
                                <small class="text-muted d-block mt-1">Not on a ride right now</small>
                            </div>
                        </div>
                        <div class="col-md-6 col-xl">
                            <div class="border rounded p-3 h-100">
                                <h6 class="text-muted mb-2">Online</h6>
                                <h3 class="mb-0" data-live-stat="online_scooters">{{ number_format($liveDashboardStats['online_scooters']) }}</h3>
                                <small class="text-muted d-block mt-1">Ready to connect now</small>
                            </div>
                        </div>
                        <div class="col-md-6 col-xl">
                            <div class="border rounded p-3 h-100">
                                <h6 class="text-muted mb-2">Offline</h6>
                                <h3 class="mb-0" data-live-stat="offline_scooters">{{ number_format($liveDashboardStats['offline_scooters']) }}</h3>
                                <small class="text-muted d-block mt-1">No Bluetooth signal in the last 2 min</small>
                            </div>
                        </div>
                        <div class="col-md-6 col-xl">
                            <div class="border rounded p-3 h-100">
                                <h6 class="text-muted mb-2">Low Battery</h6>
                                <h3 class="mb-0" data-live-stat="low_battery_scooters">{{ number_format($liveDashboardStats['low_battery_scooters']) }}</h3>
                                <small class="text-muted d-block mt-1">Online scooters at 10% or below</small>
                            </div>
                        </div>
                    </div>

                    <div class="table-responsive mt-3">
                        <table id="live-scooter-table" class="table table-bordered dt-responsive nowrap w-100">
                            <thead>
                                <tr>
                                    <th>Name</th>
                                    <th>Battery</th>
                                    <th>Status</th>
                                    <th>Assigned Ride Count (Today)</th>
                                    <th>Total Ride KM (Lifetime)</th>
                                </tr>
                            </thead>
                            <tbody></tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    document.addEventListener('DOMContentLoaded', () => {
        const branchSelect = document.getElementById('liveBranchSelect');
        const vehicleSelect = document.getElementById('liveVehicleSelect');
        const reportedAt = document.querySelector('[data-live-reported-at]');
        const statsUrl = @json(route('dashboard.live-stats'));
        let requestedVehicleId = vehicleSelect?.value || '';

        // Scooters without a battery reading stay at the bottom in both sort directions.
        const compareBattery = (left, right, direction) => {
            if (left === null || right === null) {
                return (left === null ? 1 : 0) - (right === null ? 1 : 0);
            }

            return (left - right) * direction;
        };
        $.fn.dataTable.ext.type.order['battery-level-asc'] = (left, right) => compareBattery(left, right, 1);
        $.fn.dataTable.ext.type.order['battery-level-desc'] = (left, right) => compareBattery(left, right, -1);

        // Sort on the raw number, show the formatted text.
        const formatted = (format) => (value, type) => (type === 'sort' || type === 'type' ? value : format(value));

        const scooterTable = $('#live-scooter-table').DataTable({
            data: @json($liveDashboardStats['scooters']),
            order: [[1, 'asc']],
            language: {
                emptyTable: 'No scooter data found for this branch.'
            },
            columns: [
                { data: 'scooter_name', render: $.fn.dataTable.render.text() },
                {
                    data: 'battery',
                    type: 'battery-level',
                    render: formatted((value) => (value === null ? '-' : `${Number(value)}%`))
                },
                { data: 'status', render: $.fn.dataTable.render.text() },
                {
                    data: 'assigned_24h_count',
                    type: 'num',
                    render: formatted((value) => new Intl.NumberFormat().format(Number(value || 0)))
                },
                {
                    data: 'lifetime_km',
                    type: 'num',
                    render: formatted((value) => `${Number(value || 0).toFixed(3)} km`)
                }
            ]
        });

        function setStat(key, value) {
            const target = document.querySelector(`[data-live-stat="${key}"]`);

            if (target) {
                target.textContent = new Intl.NumberFormat().format(Number(value || 0));
            }
        }

        function renderScooterRows(scooters, resetPaging) {
            scooterTable.clear();
            scooterTable.rows.add(Array.isArray(scooters) ? scooters : []);
            // The timed refresh keeps the current page; search and sort are always kept.
            scooterTable.draw(resetPaging ? 'full-reset' : 'full-hold');

            // Fewer scooters than before can leave the held page empty.
            const { start, recordsDisplay } = scooterTable.page.info();
            if (start > 0 && start >= recordsDisplay) {
                scooterTable.page('last').draw('page');
            }
        }

        function renderVehicleOptions(vehicles, selectedVehicleId) {
            if (!vehicleSelect) {
                return;
            }

            vehicleSelect.innerHTML = '';

            const allOption = document.createElement('option');
            allOption.value = '';
            allOption.textContent = 'All vehicles';
            vehicleSelect.appendChild(allOption);

            (Array.isArray(vehicles) ? vehicles : []).forEach((vehicle) => {
                const option = document.createElement('option');
                option.value = String(vehicle.id);
                option.textContent = `${vehicle.name} (${new Intl.NumberFormat().format(Number(vehicle.quantity || 0))})`;
                vehicleSelect.appendChild(option);
            });

            const resolvedVehicleId = selectedVehicleId ? String(selectedVehicleId) : '';
            vehicleSelect.value = resolvedVehicleId;
            requestedVehicleId = resolvedVehicleId;
            vehicleSelect.disabled = vehicleSelect.options.length <= 1;
        }

        async function refreshLiveDashboard(resetPaging = false) {
            if (!branchSelect) {
                return;
            }

            const url = new URL(statsUrl, window.location.origin);
            url.searchParams.set('branch_id', branchSelect.value);
            if (requestedVehicleId) {
                url.searchParams.set('vehicle_id', requestedVehicleId);
            }

            const response = await fetch(url, {
                headers: {
                    'Accept': 'application/json'
                }
            });
            const payload = await response.json();

            if (!payload.status || !payload.stats) {
                return;
            }

            Object.entries(payload.stats).forEach(([key, value]) => setStat(key, value));
            renderVehicleOptions(payload.stats.vehicles, payload.stats.vehicle_id);
            renderScooterRows(payload.stats.scooters, resetPaging);

            if (reportedAt) {
                reportedAt.textContent = payload.stats.reported_at
                    ? `Last update: ${payload.stats.reported_at}`
                    : 'Waiting for live app update';
            }
        }

        branchSelect?.addEventListener('change', () => {
            requestedVehicleId = '';
            refreshLiveDashboard(true);
        });
        vehicleSelect?.addEventListener('change', () => {
            requestedVehicleId = vehicleSelect.value;
            refreshLiveDashboard(true);
        });
        window.setInterval(() => refreshLiveDashboard(), 60000);
    });
</script>
