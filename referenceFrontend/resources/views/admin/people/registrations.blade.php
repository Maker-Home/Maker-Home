{{--
    The Registrations tab of one person's page (App\Http\Controllers\Admin\People\ShowPersonRegistrations,
    ADM-2, EVT-7, EVT-8, EVT-21), under the person's head and tabs: the Registrations card, and under it the
    No-shows card (admin.noShows.personCard). $registrations and $noShowHistory are each card's read, null
    where the caller may not see it, which draws no card; each flag named may… holds whether the caller has
    the permission of one act the page draws, and $currentPerson what the caller may do, which the tabs are
    drawn from. $zone is the organization's time zone. The two cards page apart, each pager keeping the
    other's cursor and redrawing both (ShowPersonRegistrations::PAGED). Opened by its address by a caller
    who may open no part of it, the tab's panel holds the kit's sentence for a page the person lacks the
    permission for. It loads the scripts the Overview loads, so a tab switches to it and from it in place
    (<x-tab-panel>).
--}}
@use('App\Http\Controllers\Admin\People\ShowPersonRegistrations')
@use('App\Support\Admin\PersonTabs')
<x-layouts.admin :title="$person->displayName">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
    </x-slot:scripts>
    @php($tabs = PersonTabs::of($person, $currentPerson))
    @include('admin.people.head', ['tabs' => $tabs])

    <x-tab-panel>
        @include('admin.shared.done')

        @if (isset($tabs->disabled[PersonTabs::REGISTRATIONS]))
            <x-empty testid="noPermission">{{ $tabs->disabled[PersonTabs::REGISTRATIONS] }}</x-empty>
        @else
            <div class="space-y">
                @include('admin.people.registrationsCard')
                @include('admin.noShows.personCard', ['history' => $noShowHistory, 'personId' => $person->id, 'mayDecide' => $mayDecide, 'zone' => $zone, 'pagedParts' => ShowPersonRegistrations::PAGED, 'pagerFilters' => ShowPersonRegistrations::CURSORS])
            </div>
        @endif
    </x-tab-panel>
</x-layouts.admin>
