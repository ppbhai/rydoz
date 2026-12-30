@include('masterlayout.masterlayout', ['title' => 'Edit Report User'])

<div class="content-page">
    <div class="content">
        <div class="container-fluid">
            <div class="py-3 d-flex justify-content-between align-items-center">
                <h4 class="fs-18 fw-semibold m-0">Edit Report User</h4>
            </div>

            @if ($errors->any())
                <div class="alert alert-danger" id="formErrors">
                    @foreach ($errors->all() as $error)
                        <div>{{ $error }}</div>
                    @endforeach
                </div>
            @endif

            <div class="card mb-3">
                <div class="card-body">
                    <form class="row g-3" action="{{ route('report-users.update', $reportUser) }}" method="post">
                        @csrf
                        <div class="col-md">
                            <label class="form-label">Name</label>
                            <input type="text" class="form-control" name="name" value="{{ old('name', $reportUser->name) }}" required>
                        </div>
                        <div class="col-md">
                            <label class="form-label">Branch</label>
                            <select class="form-select" name="branch_id" required>
                                <option value="">Select branch</option>
                                @foreach ($branches as $branch)
                                    <option value="{{ $branch->id }}" @selected(old('branch_id', $reportUser->branch_id) == $branch->id)>{{ $branch->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md">
                            <label class="form-label">Email</label>
                            <input type="email" class="form-control" name="email" value="{{ old('email', $reportUser->email) }}" required>
                        </div>
                        <div class="col-md">
                            <label class="form-label">New Password</label>
                            <input type="password" class="form-control" name="password" minlength="4" autocomplete="new-password" placeholder="Leave blank to keep old">
                        </div>
                        <div class="col-md">
                            <label class="form-label">Confirm Password</label>
                            <input type="password" class="form-control" name="password_confirmation" minlength="4" autocomplete="new-password" placeholder="Leave blank to keep old">
                        </div>
                        <div class="col-12">
                            <button class="btn btn-primary" type="submit">Update User</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
