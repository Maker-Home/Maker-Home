{{--
    What canceling means, before it is done (App\Http\Controllers\Portal\Membership\ShowCancelMembership):
    the day the membership would end, in words, and that nothing more is charged, or, for a first term that waits
    for a program, that the membership ends now and what was paid for it goes back to the way it was paid (MEM-24); the extra services the
    person still holds, which stop renewing once it ends; then "Cancel membership", which sends it, and "Keep
    membership", which leads back to Billing, where the membership's card is, with nothing done. Works with script switched off.
--}}
@use('App\Http\Controllers\Portal\Membership\ShowCancelMembership')
@use('App\Support\Admin\MembershipWords')
<x-layouts.portal :title="ShowCancelMembership::TITLE">
    <x-page-header :title="ShowCancelMembership::TITLE" :back="route('portal.payments')" back-label="Billing" />

    <x-card title="Cancel your membership?" id="cancelTitle" testid="cancelMembership">
        @if (\App\Support\Portal\MembershipChoices::firstTermWaits($membership))
            <p data-testid="cancelLastDay">Your membership ends now, and what you paid for it is refunded to the payment method you used. What can't go back that way is added to your credit. You will not be charged again.</p>
        @else
            <p data-testid="cancelLastDay">Your membership will end on {{ $lastDay === null ? 'today' : MembershipWords::day($lastDay) }}. You will not be charged again.</p>
            <p class="text-secondary">Until then you can keep your membership after all, from Billing.</p>
        @endif
        @if ($holdingsRefused !== null)
            <x-refusal :refusal="$holdingsRefused" />
        @elseif ($holdings !== [])
            <p class="mb-1">You also have these, which stop renewing when your membership ends:</p>
            <ul data-testid="cancelHoldings">
                @foreach ($holdings as $holding)
                    <li>{{ $holding->item->name }}@if ($holding->unit !== null), {{ $holding->unit->number }} at {{ $holding->unit->location }}@endif</li>
                @endforeach
            </ul>
        @endif
        <div class="d-flex flex-wrap gap-2 mt-3">
            <form method="post" action="{{ route('portal.membership.cancel', ['membershipId' => $membership->id]) }}" data-testid="cancelMembershipForm" data-mh-page>
                @csrf
                <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Portal\Payments\ShowPayments::MEMBERSHIP_FORM, $membership->etag)" />
                @method('PUT')
                <x-button variant="danger">Cancel membership</x-button>
            </form>
            <x-button variant="link" :href="route('portal.payments')" testid="keepMembershipLink">Keep membership</x-button>
        </div>
    </x-card>
</x-layouts.portal>
