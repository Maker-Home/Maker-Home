{{--
    The head of the admin's pages for one person, the same on every tab (docs/design.md ADM-2): the way
    back to People above it, the display name, under it "Legal name:" and the legal name where the read gave
    it and the two differ (MEM-13), and a line with the standing, "Suspended" while they are, and the plan with
    the day it is paid through; while they are suspended, when and why under it. Its actions are the acts on
    the whole person, each an "are you sure" box: Suspend or Reinstate where $maySuspend, and Reset second
    factor where $mayReset. Merge, where $mayMerge, leads to Merge records, the search for the record to merge
    into this one. Under it, the tabs ($tabs, an App\Support\Admin\PersonTabs), drawn where there is
    more than one. The way back is the stepping part (<x-stepping>), the page's one way back: opened from
    the list of people, $steps (an App\Support\Admin\Lists\Steps) draws Back with the way to step
    through it; otherwise Back alone leads to People with nothing set. It reads nothing but $person, the
    record the page already read, and $steps where the page gave them.
--}}
@php
    $mayMerge ??= false;
    $steps ??= \App\Support\Admin\Lists\Steps::backAlone(route('admin.people.index'));
    $paidThrough = $person->paidThrough === null ? null : (\DateTimeImmutable::createFromFormat('!Y-m-d', $person->paidThrough)?->format('j M Y') ?? $person->paidThrough);
@endphp
<x-stepping :steps="$steps" class="mb-2" />
<x-page-header :title="$person->displayName">
    @if ($person->legalName !== null && $person->legalName !== $person->displayName)
        <span class="d-block" data-testid="legalNameLine">Legal name: {{ $person->legalName }}</span>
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
        <span class="d-block mt-1" data-testid="suspensionLine">Suspended <x-moment :at="$person->suspension->suspendedAt" />. Reason: {{ $person->suspension->reason }}</span>
    @endif
    @if ($maySuspend || $mayReset || $mayMerge)
        <x-slot:actions>
            @if ($maySuspend && $person->suspended)
                <x-confirm-action id="reinstate" testid="reinstate" label="Reinstate" tone="primary" confirm="Reinstate"
                                  :title="'Reinstate '.$person->displayName.'?'"
                                  :action="route('admin.people.reinstate', ['personId' => $person->id])">
                    <p class="mb-0">Their standing returns to what their payments give.</p>
                </x-confirm-action>
            @elseif ($maySuspend)
                <x-confirm-action id="suspend" testid="suspend" label="Suspend" confirm="Suspend"
                                  :title="'Suspend '.$person->displayName.'?'"
                                  :action="route('admin.people.suspend', ['personId' => $person->id])"
                                  :open="$faults->form === 'suspend'">
                    <p>They lose access now and are signed out everywhere.</p>
                    @include('admin.shared.field', ['form' => 'suspend', 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason', 'type' => 'textarea', 'required' => true, 'value' => ''])
                </x-confirm-action>
            @endif
            @if ($mayMerge)
                <a class="btn btn-outline-secondary" href="{{ route('admin.people.merges.find', ['personId' => $person->id]) }}" data-testid="merge">Merge</a>
            @endif
            @if ($mayReset)
                <x-confirm-action id="resetSecondFactor" testid="resetSecondFactor" label="Reset second factor" confirm="Reset"
                                  :title="'Reset '.$person->displayName.'\'s second factor?'"
                                  :action="route('admin.sessions.reset', ['personId' => $person->id])">
                    <p class="mb-0">They are signed out everywhere and set up a new one at their next sign-in.</p>
                </x-confirm-action>
            @endif
        </x-slot:actions>
    @endif
</x-page-header>
@if ($tabs->drawn())
    <x-tabs :label="'Pages of '.$person->displayName" class="mb-3" :tabs="$tabs->tabs" :parameters="$tabs->parameters" :flags="$tabs->flags" />
@endif
