{{--
    Manage membership (App\Http\Controllers\Portal\Membership\ShowMembership): the membership told, with its
    standing in plain words, its plan and its last paid day or the day it ends. One that renews offers "Cancel
    membership", a link to the page that says what canceling means; one canceled says when it ends and offers
    "Keep membership"; one an admin gave says it does not renew; one that lapsed or ended offers "Join again";
    with none, "Become a member". The sentence that says what was done, or the API's refusal, is at the top.
--}}
@use('App\Http\Controllers\Portal\Membership\ReactivateMembership')
@use('App\Http\Controllers\Portal\Membership\ShowMembership')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Portal\MembershipChoices')
<x-layouts.portal :title="ShowMembership::TITLE">
    <x-page-header :title="ShowMembership::TITLE" />
    @include('admin.shared.done')
    @if ($faults->refusalFor(ShowMembership::FORM) !== null)
        <x-refusal :refusal="$faults->refusalFor(ShowMembership::FORM)" />
    @endif

    <x-card title="Your membership" id="membershipTitle" testid="membership">
        @if ($refused !== null)
            <x-refusal :refusal="$refused" />
        @else
            <p data-testid="membershipStanding">{{ $standing }}</p>
            @if ($membership === null)
                <a class="btn btn-primary" href="{{ route('join') }}" data-testid="membershipJoin">Become a member</a>
            @else
                <dl class="row mb-3">
                    <dt class="col-5">Plan</dt>
                    <dd class="col-7" data-testid="membershipPlan">{{ $membership->plan->name }}</dd>
                    @if ($membership->endsOn !== null)
                        <dt class="col-5">Ends on</dt>
                        <dd class="col-7" data-testid="membershipEndsOn">{{ MembershipWords::day($membership->endsOn) }}</dd>
                    @elseif ($membership->paidThrough !== null)
                        <dt class="col-5">Paid through</dt>
                        <dd class="col-7" data-testid="membershipPaidThrough">{{ MembershipWords::day($membership->paidThrough) }}</dd>
                    @endif
                </dl>
                @if (MembershipChoices::mayJoinAgain($membership))
                    <a class="btn btn-primary" href="{{ route('join') }}" data-testid="membershipJoin">Join again</a>
                @elseif (MembershipChoices::isCanceled($membership))
                    <p data-testid="membershipCanceled">Your membership is canceled. It ends on {{ MembershipWords::day($membership->endsOn) }}, and you will not be charged again.</p>
                    <form method="post" action="{{ route('portal.membership.keep', ['membershipId' => $membership->id]) }}" data-testid="keepMembershipForm">
                        @csrf
                        @method('DELETE')
                        <input type="hidden" name="{{ ReactivateMembership::FROM_FIELD }}" value="membership">
                        <button type="submit" class="btn btn-primary">Keep membership</button>
                    </form>
                @elseif ($membership->inChargeElsewhere)
                    <p class="text-secondary mb-0" data-testid="membershipElsewhere">Your membership is still managed in the old member system, so it cannot be changed here yet.</p>
                @elseif ($membership->assignment !== null)
                    <p class="text-secondary mb-0" data-testid="membershipGiven">An admin gave you this membership, so it does not renew and there is nothing to cancel. Ask an admin if it should end.</p>
                @elseif (MembershipChoices::mayCancel($membership))
                    <a class="btn btn-outline-danger" href="{{ route('portal.membership.cancelPage') }}" data-testid="cancelMembershipLink">Cancel membership</a>
                @endif
            @endif
        @endif
    </x-card>
</x-layouts.portal>
