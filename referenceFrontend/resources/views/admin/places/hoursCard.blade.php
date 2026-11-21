{{--
    The Hours card of an area's page (ACC-16), drawn by admin.places.show after the Age rules card, and on
    no tool's page: $place as read, whose hours are its own periods and whose hoursAbove are each area
    above it that has hours of its own, the nearest first, as the API answered them. Its own periods, one
    row each in words (App\Support\Admin\HoursWords), or "Every hour" where it has none; then, for each area
    above, "Also limited by" that area, named with a link to its page where the person may see areas, and
    its periods; then a line that says who the hours hold for. The card works out nothing: it draws what the
    server answered. Edit hours in the head, for an area not deleted, opens the form in a modal
    (admin.places.hoursForm), drawn disabled, with the kit's sentence, where $mayManage says the person
    may not manage the area. The card is a part of the area's page (placeHours): the form's save redraws
    it in place. It is drawn empty where the read left the hours out.
--}}
@inject('access', 'App\Services\Admin\CurrentPerson')
@use('App\ApiClient\PermissionKey')
@use('App\Support\Admin\HoursWords')
@if ($place->hours !== null)
    @php
        $areaLinks = $access->holds(PermissionKey::AccessAreaView);
    @endphp
    <section id="placeHours" data-mh-part class="card" aria-labelledby="placeHoursTitle" data-testid="placeHours">
        <div class="card-header">
            <h2 class="card-title" id="placeHoursTitle">Hours</h2>
            @if (! $place->retired)
                <div class="card-actions">
                    <x-permitted-action :when="$mayManage" label="Edit hours" testid="editHours">
                        <a class="btn btn-outline-primary" href="{{ route('admin.areas.hours.edit', ['placeId' => $place->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Places\ShowPlace::HOURS }}" data-testid="editHours">Edit hours</a>
                    </x-permitted-action>
                </div>
            @endif
        </div>
        <div class="card-body">
            @if ($place->hours === [])
                <p class="mb-0" data-testid="everyHour">Every hour</p>
            @else
                <ul class="list-unstyled mb-0" data-testid="ownHours">
                    @foreach ($place->hours as $period)
                        <li data-testid="hoursPeriod">{{ HoursWords::period($period) }}</li>
                    @endforeach
                </ul>
            @endif
            @foreach ($place->hoursAbove ?? [] as $above)
                <div class="mt-3" data-testid="hoursAbove">
                    <div class="fw-bold">Also limited by
                        @if ($areaLinks)
                            <a href="{{ route('admin.areas.show', ['placeId' => $above->area->id]) }}">{{ $above->area->name }}</a>:
                        @else
                            {{ $above->area->name }}:
                        @endif
                    </div>
                    <ul class="list-unstyled mb-0">
                        @foreach ($above->hours as $period)
                            <li data-testid="hoursAbovePeriod">{{ HoursWords::period($period) }}</li>
                        @endforeach
                    </ul>
                </div>
            @endforeach
            <p class="form-hint mt-3 mb-0">These hours hold for members. A class's registration and a class pass keep to the class's times.</p>
        </div>
    </section>
@else
    <div id="placeHours" data-mh-part></div>
@endif
