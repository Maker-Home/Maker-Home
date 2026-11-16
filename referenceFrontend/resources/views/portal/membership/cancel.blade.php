{{--
    What canceling means, before it is done (App\Http\Controllers\Portal\Membership\ShowCancelMembership):
    the day the membership would end, in words, and that nothing more is charged; the extra services the
    person still holds, which stop renewing once it ends; then "Cancel membership", which sends it, and "Keep
    membership", which leads back to Manage membership with nothing done. Works with script switched off.
--}}
@use('App\Http\Controllers\Portal\Membership\ShowCancelMembership')
@use('App\Support\Admin\MembershipWords')
<x-layouts.portal :title="ShowCancelMembership::TITLE">
    <x-page-header :title="ShowCancelMembership::TITLE" :back="route('portal.membership')" back-label="Manage membership" />

    <x-card title="Cancel your membership?" id="cancelTitle" testid="cancelMembership">
        <p data-testid="cancelLastDay">Your membership will end on {{ $lastDay === null ? 'today' : MembershipWords::day($lastDay) }}. You will not be charged again.</p>
        <p class="text-secondary">Until then you can keep your membership after all, from Manage membership.</p>
        @if ($holdingsRefused !== null)
            <x-refusal :refusal="$holdingsRefused" />
        @elseif ($holdings !== [])
            <p class="mb-1">You also have these, which stop renewing when your membership ends:</p>
            <ul data-testid="cancelHoldings">
                @foreach ($holdings as $holding)
                    <li>{{ $holding->serviceName }}@if ($holding->unit !== null), {{ $holding->unit->number }} at {{ $holding->unit->location }}@endif</li>
                @endforeach
            </ul>
        @endif
        <div class="d-flex flex-wrap gap-2 mt-3">
            <form method="post" action="{{ route('portal.membership.cancel', ['membershipId' => $membership->id]) }}" data-testid="cancelMembershipForm">
                @csrf
                @method('PUT')
                <button type="submit" class="btn btn-danger">Cancel membership</button>
            </form>
            <a class="btn btn-link" href="{{ route('portal.membership') }}" data-testid="keepMembershipLink">Keep membership</a>
        </div>
    </x-card>
</x-layouts.portal>
