{{--
    The No-shows card of a person's Registrations tab (App\Http\Controllers\Admin\People\ShowPersonRegistrations,
    EVT-21), drawn by admin.people.registrations under the Registrations card: $history is the person's no-shows and blocks as
    App\Http\Controllers\Admin\NoShows\NoShowHistory gives them, each or its refusal, or null where the
    admin may not read blocks, which draws nothing. It holds the two tables (admin.noShows.tables), with
    End block on a block that holds, or "None" where the person has no no-show and no block. Each form goes
    back to the person's Registrations tab ($personId), and redraws the history in place (NoShowHistory::PART), where a refusal of
    a form is shown at its top in the server's words; with nothing to show the part holds "None".
    Each act is drawn working or disabled by its own call, and $zone is the organization's time zone.
    $pagedParts and $pagerFilters, where given, are the page's paged parts and cursors, which the no-shows'
    pager redraws and keeps.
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
            @include('admin.noShows.tables', ['noShows' => $history['noShows'], 'blocks' => $history['blocks'], 'tableId' => 'person', 'endOnRows' => true, 'current' => null, 'from' => [NoShowForms::FROM_PERSON => $personId]])
        @endif
    </x-card>
@endif
