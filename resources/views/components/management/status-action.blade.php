@props(['action', 'active'])

<form method="post" action="{{ $action }}" class="m-0">
    @csrf
    @method('PATCH')
    <input type="hidden" name="active" value="{{ $active ? 0 : 1 }}">
    <button type="submit" class="btn {{ $active ? 'btn-outline-danger' : 'btn-outline-success' }}">
        {{ $active ? 'Deactivate' : 'Activate' }}
    </button>
</form>
