{{--
    The No-shows card of the Registrations section of a person's page: the two tables of the person's no-shows
    and blocks, with End block on a block that holds, or "None" (EVT-21). $history is the person's no-shows and
    blocks, each or its refusal, or null where the admin may not read blocks, when nothing is drawn; $personId
    the person, whose Registrations section each form goes back to; $zone the organization's time zone;
    $pagedParts and $pagerFilters, where given, the page's paged parts and cursors, which the no-shows' pager
    redraws and keeps. Each form redraws the history in place, a refusal shown at its top in the server's words,
    and each act is drawn working or disabled by its own call.
--}}
@use('App\Http\Controllers\Admin\NoShows\NoShowForms')
@use('App\Support\Api\ShownRefusal')
@if ($history !== null)
    @php
        $isEmpty = static fn (object $read): bool => ! $read instanceof ShownRefusal && $read->items === [];
    @endphp
    <x-card title="No-shows" id="personNoShowsTitle" testid="personNoShows">
        @if ($isEmpty($history['noShows']) && $isEmpty($history['blocks']))
            <div id="noShowHistory" data-mh-part>
                @include('admin.noShows.refused')
                <x-empty testid="noNoShows">None</x-empty>
            </div>
        @else
            @include('admin.noShows.tables', ['noShows' => $history['noShows'], 'blocks' => $history['blocks'], 'tableId' => 'person', 'endOnRows' => true, 'current' => null, 'from' => [NoShowForms::FROM_PERSON => $personId, ...($fromList ?? [])]])
        @endif
    </x-card>
@else
    <div id="noShowHistory" data-mh-part hidden></div>
@endif
