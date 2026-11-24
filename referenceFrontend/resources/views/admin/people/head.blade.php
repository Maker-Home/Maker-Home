{{--
    The head of the admin's pages for one person, the same on every tab (docs/design.md ADM-2): the way
    back to People above it, the display name, under it "Legal name:" and the legal name where the read gave
    it and the two differ (MEM-13), marked "ID checked" where an ID check accepted it, and a line with the standing, "Suspended" while they are, and the plan with
    the day it is paid through; while they are suspended, when and why under it, and who suspended them,
    a link to their page, where the read names them (MEM-10), after the reason closed with a full stop. Its actions are the acts on
    the whole person, each an "are you sure" box: Suspend or Reinstate where the read answered whether they
    are suspended, and Reset second factor where it answered that one is set up, whose box says that the
    person's personal access tokens keep working and, for a caller who may revoke them ($signInsRevocable,
    false where not given), that they are revoked on the Sign-ins and tokens card. Merge opens Merge
    records, the search for the record to merge into this one, in a modal, whose Review leads on to the
    page that compares the two, a page of its own. Each is drawn disabled for a caller who may not
    make its call: reinstatePerson, suspendPerson and resetSecondFactor; Merge where they may make neither
    mergePeople nor mergePeopleWithSignIn. Under it, the tabs ($tabs, an App\Support\Admin\PersonTabs), drawn where there is
    more than one; a tab switches in place (<x-tabs>), and each tab's page marks what is under the strip
    with <x-tab-panel> and loads the same scripts, so the head stays as it stands. The way back is the stepping part (<x-stepping>), the page's one way back: opened from
    the list of people, $steps (an App\Support\Admin\Lists\Steps) draws Back with the way to step
    through it; otherwise Back alone leads to People with nothing set. It reads nothing but $person, the
    record the page already read, and $steps where the page gave them.

    The header is a part of the page, personHead, drawn on every tab, with the refusal of Suspend and of
    Reinstate under it. On the Overview tab each act acts in place (public/assets/parts.js) and names the
    parts of that page that show the same fact (App\Http\Controllers\Admin\People\ShowPerson); on
    another tab those parts are not there, so the act is sent as a form and the Overview tab is drawn,
    as its answer sends it there. Each keeps its box and the dialog that confirms it is you. Suspend and
    Reinstate carry the person's version tag as the page read it (App\Support\Admin\RecordTags).
--}}
@php
    $steps ??= \App\Support\Admin\Lists\Steps::backAlone(route('admin.people.index'));
    $paidThrough = $person->paidThrough === null ? null : (\DateTimeImmutable::createFromFormat('!Y-m-d', $person->paidThrough)?->format('j M Y') ?? $person->paidThrough);
@endphp
<x-stepping :steps="$steps" class="mb-2" />
<div id="personHead" data-mh-part>
<x-page-header :title="$person->displayName">
    @if ($person->legalName !== null && $person->legalName !== $person->displayName)
        <span class="d-block" data-testid="legalNameLine">Legal name: {{ $person->legalName }}@if ($person->legalNameLocked === true) <span class="badge bg-success-lt" data-testid="legalNameChecked">ID checked</span>@endif</span>
    @endif
    @if ($person->standing !== null)
        @include('admin.people.standing', ['standing' => $person->standing])
    @endif
    @if ($person->suspended === true)
        <span class="badge bg-danger-lt" data-testid="suspendedBadge">Suspended</span>
    @endif
    @if ($person->plan !== null)
        <span data-testid="planLine">{{ $person->plan->name }}@if ($paidThrough !== null), paid through {{ $paidThrough }}@endif</span>
    @endif
    @if ($person->suspension !== null)
        <span class="d-block mt-1" data-testid="suspensionLine">Suspended <x-moment :at="$person->suspension->suspendedAt" />. Reason: {{ $person->suspension->reason }}@if ($person->suspension->suspendedBy !== null){{ preg_match('/[.!?]$/u', $person->suspension->reason) === 1 ? '' : '.' }} Suspended by <a href="{{ route('admin.people.show', ['personId' => $person->suspension->suspendedBy->id]) }}" data-testid="suspendedBy">{{ $person->suspension->suspendedBy->name }}</a>.@endif</span>
    @endif
    <x-slot:actions>
        @if ($person->suspended === true)
            <x-permitted-action operation="reinstatePerson" label="Reinstate" testid="reinstate">
                <x-confirm-action id="reinstate" testid="reinstate" label="Reinstate" tone="primary" confirm="Reinstate"
                                  :title="'Reinstate '.$person->displayName.'?'"
                                  :action="route('admin.people.reinstate', ['personId' => $person->id])"
                                  :target="\App\Http\Controllers\Admin\People\ShowPerson::STANDING"
                                  :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\People\ReinstatePerson::FORM, $person->etag)">
                    <p class="mb-0">Their standing returns to what their payments give.</p>
                </x-confirm-action>
            </x-permitted-action>
        @elseif ($person->suspended === false)
            <x-permitted-action operation="suspendPerson" label="Suspend" testid="suspend">
                <x-confirm-action id="suspend" testid="suspend" label="Suspend" confirm="Suspend"
                                  :title="'Suspend '.$person->displayName.'?'"
                                  :action="route('admin.people.suspend', ['personId' => $person->id])"
                                  :target="\App\Http\Controllers\Admin\People\ShowPerson::STANDING"
                                  :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\People\SuspendPerson::FORM, $person->etag)"
                                  :open="$faults->form === 'suspend'">
                    <p>They lose access now and are signed out everywhere.</p>
                    @include('admin.shared.field', ['form' => 'suspend', 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason', 'type' => 'textarea', 'required' => true, 'value' => ''])
                </x-confirm-action>
            </x-permitted-action>
        @endif
        <x-permitted-action operation="mergePeople|mergePeopleWithSignIn" also="listPeople" label="Merge" testid="merge">
            <a class="btn btn-outline-secondary" href="{{ route('admin.people.merges.find', ['personId' => $person->id]) }}" data-mh-modal data-mh-page data-testid="merge">Merge</a>
        </x-permitted-action>
        @if ($person->secondFactorSetUp === true)
            <x-permitted-action operation="resetSecondFactor" label="Reset second factor" testid="resetSecondFactor">
                <x-confirm-action id="resetSecondFactor" testid="resetSecondFactor" label="Reset second factor" confirm="Reset"
                                  :title="'Reset '.$person->displayName.'\'s second factor?'"
                                  :action="route('admin.sessions.reset', ['personId' => $person->id])"
                                  :target="\App\Http\Controllers\Admin\People\ShowPerson::SECOND_FACTOR">
                    <p>They are signed out everywhere and set up a new one at their next sign-in.</p>
                    <p class="mb-0" data-testid="tokensKeepWorking">Their personal access tokens keep working.@if ($signInsRevocable ?? false) Revoke them on the Sign-ins and tokens card if this account may be in the wrong hands.@endif</p>
                </x-confirm-action>
            </x-permitted-action>
        @endif
    </x-slot:actions>
</x-page-header>
@include('admin.shared.formRefusal', ['form' => 'suspend'])
@include('admin.shared.formRefusal', ['form' => 'reinstate'])
</div>
@if ($tabs->drawn())
    <x-tabs :label="'Pages of '.$person->displayName" class="mb-3" :tabs="$tabs->tabs" :parameters="$tabs->parameters" :flags="$tabs->flags" :disabled="$tabs->disabled" />
@endif
