{{--
    The standing at the top of the member's home (App\Http\Controllers\Portal\Home\ShowHome, POR-19), the part
    ShowHome::STANDING, which Keep membership redraws: the refusal of the person's record in the API's words;
    otherwise a hidden mark that carries the name and the standing's sentence ($standing) for the portal's own
    script, which keeps them on the phone for the offline page (POR-3), only when both were read; and a warning
    only where the standing asks something of the person or stops the membership counting: $neverMember, with
    Become a member; $lapsedOrEnded, with Join again, as themselves (App\Http\Controllers\Public\Join\ShowPlans);
    $toKeep, a membership canceled, with the day it ends ($endsOn) and Keep membership, its refusal under it;
    a suspension ($told); and, in a note, a membership pending until its first term starts ($firstTermWaits,
    MEM-24), with the sentence that says when. A late payment is the payment problem's banner on every page
    (portal.paymentProblem.banner), and a good standing draws nothing.
--}}
@php
    $standingWarned = $standing !== null && ($neverMember || $lapsedOrEnded || $toKeep !== null || $told?->standing === \App\ApiClient\Standing::Suspended);
@endphp
<div id="homeStanding" data-mh-part>
    @if ($recordRefused !== null)
        <x-refusal :refusal="$recordRefused" />
    @else
        @if ($standing !== null)
            <span hidden data-mh-keep data-name="{{ $person?->displayName }}" data-standing="{{ $standing }}"></span>
        @endif
        @if ($standing !== null && ! $standingWarned && ($firstTermWaits ?? false))
            <x-alert tone="info" data-testid="standing"><p class="mb-0" data-testid="standingWords">{{ $standing }}</p></x-alert>
        @endif
        @if ($standingWarned)
            <x-alert tone="warning" data-testid="standing">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <p class="mb-0" data-testid="standingWords">@if ($toKeep !== null && $endsOn !== null)Your membership is canceled. It ends on {{ $endsOn }}.@else{{ $standing }}@endif</p>
                    @if ($neverMember)
                        <x-button variant="primary" small :href="route('join')" testid="standingJoin">Become a member</x-button>
                    @elseif ($lapsedOrEnded)
                        <x-button variant="primary" small :href="route('join')" testid="standingJoin">Join again</x-button>
                    @elseif ($toKeep !== null)
                        <form method="post" action="{{ route('portal.membership.keep', ['membershipId' => $toKeep->id]) }}" data-testid="standingKeep" data-mh-target="{{ \App\Http\Controllers\Portal\Home\ShowHome::STANDING }}">
                            @csrf
                            <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Portal\Payments\ShowPayments::MEMBERSHIP_FORM, $toKeep->etag)" />
                            @method('DELETE')
                            <input type="hidden" name="{{ \App\Http\Controllers\Portal\Membership\ReactivateMembership::FROM_FIELD }}" value="{{ \App\Http\Controllers\Portal\Membership\ReactivateMembership::FROM_HOME }}">
                            <x-button variant="primary" small>Keep membership</x-button>
                        </form>
                    @endif
                </div>
                @if ($faults->refusalFor(\App\Http\Controllers\Portal\Payments\ShowPayments::MEMBERSHIP_FORM) !== null)
                    <div class="mt-2"><x-refusal :refusal="$faults->refusalFor(\App\Http\Controllers\Portal\Payments\ShowPayments::MEMBERSHIP_FORM)" /></div>
                @endif
            </x-alert>
        @endif
    @endif
</div>
