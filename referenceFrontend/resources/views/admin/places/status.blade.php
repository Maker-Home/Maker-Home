{{--
    The status of a tool or an area, on its list and its page ($place, a PlaceShown): Deleted, In service,
    or Out of service with the reason of the mark in force and since when. A mark taken from an area above
    reads "Out of service because Wood shop is". $long adds what a scan there meets, and for a tool that is
    not deleted, after it, In use or Free (ACC-9).
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@if ($place->retired)
    Deleted
@elseif ($place->inService)
    In service
@else
    <span class="badge bg-danger-lt">Out of service</span>@if ($place->outOfServiceFrom !== null) because {{ $place->outOfServiceFrom->name }} is @endif
    <div>{{ $place->outOfServiceReason }}</div>
    @if ($place->outOfServiceSince !== null)
        <div class="form-hint">Since {{ $moments->show($place->outOfServiceSince) }}.@if ($long ?? false) Every scan here is refused until it is returned to service.@endif</div>
    @endif
@endif
@if (($long ?? false) && ! $place->retired && $place->inUse !== null)
    <div data-testid="placeInUse">{{ $place->inUse ? 'In use' : 'Free' }}</div>
@endif
