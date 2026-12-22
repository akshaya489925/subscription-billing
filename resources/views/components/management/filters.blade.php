@props(['action', 'filters', 'placeholder' => 'Search by name'])

<form method="get" action="{{ $action }}" class="row g-3 align-items-end p-3 p-md-4">
    <div class="col-12 col-sm-5">
        <label class="form-label" for="q">Search</label>
        <input class="form-control" type="search" id="q" name="q" maxlength="100"
               value="{{ $filters['q'] ?? '' }}" placeholder="{{ $placeholder }}">
    </div>
    <div class="col-12 col-sm-3">
        <label class="form-label" for="status">Status</label>
        <select class="form-select" id="status" name="status">
            <option value="">All statuses</option>
            <option value="active" @selected(($filters['status'] ?? null) === 'active')>Active</option>
            <option value="inactive" @selected(($filters['status'] ?? null) === 'inactive')>Inactive</option>
        </select>
    </div>
    <div class="col-auto d-flex gap-2">
        <button type="submit" class="btn btn-primary">Apply filters</button>
        @if(isset($filters['q']) || isset($filters['status']))
            <a href="{{ $action }}" class="btn btn-outline-secondary">Clear</a>
        @endif
    </div>
</form>
