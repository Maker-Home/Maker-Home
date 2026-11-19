{{--
    The Activity tab of one person's page (App\Http\Controllers\Admin\People\ShowPersonActivity, ADM-2,
    SEC-8, AUD-7), under the person's head and tabs: the Activity card (admin.people.activityCard), and
    under it the History card, the two ways to the audit trail. $activity is the list's read, a ShownRefusal
    where it was refused, or null where the caller may not read the person's activity, where the kit's
    sentence stands in the card's place; $types the type the
    list is narrowed to, null for all; $mayViewAudit whether the caller may read the audit trail; each other
    flag named may… holds whether the caller has the permission of one act the head draws, and
    $currentPerson what the caller may do, which the tabs and the lines' links are drawn from. Opened by its
    address by a caller who may not read the person's activity, the tab's panel holds the kit's sentence
    for a page the person lacks the permission for; that is a caller who may read neither the activity nor
    the audit trail. It loads the scripts the Overview loads, so a tab
    switches to it and from it in place (<x-tab-panel>).
--}}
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

        @if (isset($tabs->disabled[PersonTabs::ACTIVITY]))
            <x-empty testid="noPermission">{{ $tabs->disabled[PersonTabs::ACTIVITY] }}</x-empty>
        @else
            <div class="space-y">
                @include('admin.people.activityCard')
                @include('admin.people.historyCard')
            </div>
        @endif
    </x-tab-panel>
</x-layouts.admin>
