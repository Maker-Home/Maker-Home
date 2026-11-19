{{--
    The Messages tab of one person's page (App\Http\Controllers\Admin\People\ShowPersonMessages, ADM-2,
    MSG-8, SLK-2), under the person's head and tabs: the messages sent to them, and the channels that reach
    them. $messages is the include as the read answered it, or a later page of it ($cursor); $may holds each
    permission the caller has.
--}}
@use('App\Support\Admin\PersonTabs')
<x-layouts.admin :title="$person->displayName">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.people.head', [
        'tabs' => PersonTabs::of($person, $may['money.account.view']),
        'maySuspend' => $may['members.person.suspend'] && $person->suspended !== null,
        'mayReset' => $person->secondFactorSetUp === true && $may['members.secondFactor.reset'],
        'mayMerge' => $may['members.person.list'] && ($may['members.person.merge'] || $may['members.person.mergeWithSignIn']),
    ])

    @include('admin.shared.done')
    @include('admin.shared.formRefusal', ['form' => 'suspend'])
    @include('admin.shared.formRefusal', ['form' => 'reinstate'])

    <div class="space-y">
        @include('admin.people.messagesCard')
        @include('admin.people.channelsCard')
    </div>
</x-layouts.admin>
