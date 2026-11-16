{{--
    An area's address on the Areas page and its own page ($place, a PlaceShown): the address in force, or
    None, with "From Main building" under one taken from the area above.
--}}
@if ($place->address === null)
    None
@else
    {{ implode(', ', [...$place->address->lines, $place->address->city, $place->address->region.' '.$place->address->postalCode, $place->address->country]) }}
    @if ($place->addressFrom !== null)
        <div class="form-hint">From {{ $place->addressFrom->name }}</div>
    @endif
@endif
