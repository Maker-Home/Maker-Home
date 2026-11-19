{{--
    The Messages tab of one person's page (App\Http\Controllers\Admin\People\ShowPersonMessages, ADM-2,
    MSG-8, SLK-2), under the person's head and tabs: the messages sent to them, and the channels that reach
    them. $messages is the include as the read answered it, or a later page of it ($cursor); each flag named
    may… holds whether the caller has the permission of one act the page draws, and $currentPerson what the
    caller may do, which the tabs are drawn from. Opened by its address where the tab is disabled, its panel
    holds the kit's sentence for a page the person lacks the permission for. It loads the scripts the
    Overview loads, so a tab switches to it and from it in place (<x-tab-panel>).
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

        @if (isset($tabs->disabled[PersonTabs::MESSAGES]))
            <x-empty testid="noPermission">{{ $tabs->disabled[PersonTabs::MESSAGES] }}</x-empty>
        @else
            <div class="space-y">
                @include('admin.people.messagesCard')
                @include('admin.people.channelsCard')
            </div>
        @endif
    </x-tab-panel>
</x-layouts.admin>
