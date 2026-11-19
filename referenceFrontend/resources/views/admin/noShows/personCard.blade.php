{{--
    The No-shows card of a person's page (App\Http\Controllers\Admin\People\ShowPerson, EVT-21), drawn by
    admin.people.show after the certifications: $blocks is the person's blocks as listRegistrationBlocks
    answers them, a refusal where it was refused, or null where the admin may not read blocks, which draws
    nothing. It holds the person's no-shows and blocks (admin.noShows.tables), with End block on a block
    that holds, or "None" where the person has no block. Each form goes back to this page ($personId). A
    refusal of a form is shown at the card's top in the server's words. $mayDecide draws each act working
    or disabled, and $zone is the organization's time zone.
--}}
@use('App\Http\Controllers\Admin\NoShows\NoShowForms')
@use('App\Support\Api\ShownRefusal')
@if ($blocks !== null)
    <x-card title="No-shows" id="personNoShowsTitle" testid="personNoShows">
        @include('admin.noShows.refused')
        @if ($blocks instanceof ShownRefusal)
            <x-refusal :refusal="$blocks" />
        @elseif ($blocks->items === [])
            <x-empty testid="noNoShows">None</x-empty>
        @else
            @include('admin.noShows.tables', ['tableId' => 'person', 'endOnRows' => true, 'from' => [NoShowForms::FROM_PERSON => $personId]])
        @endif
    </x-card>
@endif
