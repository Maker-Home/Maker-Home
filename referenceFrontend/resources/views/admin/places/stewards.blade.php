{{--
    An area's stewards on the Areas page and its own page: $stewards, the area's own or those of the
    nearest area above with some, with "From Main building" under ones taken from above; with none above,
    a system admin looks after it.
--}}
@if ($stewards['names'] === [])
    None. A system admin looks after it.
@else
    {{ implode(', ', $stewards['names']) }}
    @if ($stewards['from'] !== null)
        <div class="form-hint">From {{ $stewards['from'] }}</div>
    @endif
@endif
