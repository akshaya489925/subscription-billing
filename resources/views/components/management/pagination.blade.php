@props(['records'])

@if($records->total() > 0)
    <div class="border-top px-3 py-2 px-md-4">
        {{ $records->links() }}
        @unless($records->hasPages())
            <p class="small text-body-secondary m-0">{{ $records->total() }} {{ Str::plural('record', $records->total()) }}</p>
        @endunless
    </div>
@endif
