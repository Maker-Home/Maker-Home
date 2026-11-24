{{--
    The Access tab of one person's page (App\Http\Controllers\Admin\People\ShowPersonAccess, ADM-2, ACC-4,
    ACC-6, ACC-13, CERT-6, CERT-9), under the person's head and tabs: in one column the Certifications
    card, the Access cards card and the Badge card, and under them the way to the person's scans at doors
    and machines. $certifications, $accessCards and $phones are each card's read, null where the caller
    may not see it, which draws no card; each flag named may… holds whether the caller has the permission
    of one act the page draws, and $currentPerson what the caller may do, which the tabs are drawn from.
    $zone is the organization's time zone. Opened by its address by a caller who may open no part of it,
    the tab's panel holds the kit's sentence for a page the person lacks the permission for. It loads the scripts the Overview loads, so a tab switches to
    it and from it in place (<x-tab-panel>).
--}}
@use('App\Http\Controllers\Admin\People\ShowPersonAccess')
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

        @if (isset($tabs->disabled[PersonTabs::ACCESS]))
            <x-empty testid="noPermission">{{ $tabs->disabled[PersonTabs::ACCESS] }}</x-empty>
        @else
            <div class="space-y">
                @include('admin.certifications.personCard', ['holdings' => $certifications, 'personId' => $person->id, 'mayGrant' => $mayGrant, 'mayRevoke' => $mayRevoke, 'zone' => $zone])
                @include('admin.people.accessCardsCard')
                @include('admin.people.badgeCard')
                <div data-testid="scans">
                    <x-permitted-action operation="listAccessRecords" label="Scans at doors and machines" testid="scansLink">
                        <a class="btn btn-outline-secondary" href="{{ route('admin.accessRecords', ['personId' => $person->id, 'action' => \App\ApiClient\AccessAction::Start->value]) }}" data-testid="scansLink">Scans at doors and machines</a>
                    </x-permitted-action>
                </div>
            </div>
        @endif
    </x-tab-panel>
</x-layouts.admin>
