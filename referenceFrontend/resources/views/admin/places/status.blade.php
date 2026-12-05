{{--
    The status of a tool or an area, on its list and its page ($place, a PlaceShown): Deleted, In service,
    or Access stopped with the reason of the mark in force and since when (the mark the design calls out of
    service, ACC-12). A mark taken from an area above reads "Access stopped at Wood shop". $long adds what a scan there meets, and for a tool that is
    not deleted, after it, In use or Free (ACC-9).
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@if ($place->retired)
    Deleted
@elseif ($place->inService)
    In service
@else
    <x-status tone="danger">Access stopped</x-status>@if ($place->outOfServiceFrom !== null) at {{ $place->outOfServiceFrom->name }}@endif
    <div>{{ $place->outOfServiceReason }}</div>
    @if ($place->outOfServiceSince !== null)
        <div class="form-hint">Since {{ $moments->show($place->outOfServiceSince) }}.@if ($long ?? false) Every scan here is refused until access is allowed again.@endif</div>
    @endif
@endif
@if (($long ?? false) && ! $place->retired && $place->inUse !== null)
    <div data-testid="placeInUse">{{ $place->inUse ? 'In use' : 'Free' }}</div>
@endif
