{{--
    What came of the charge for an item just bought or a gift just given, while it is not paid: not paid, with
    why in plain words ($failure); or still waiting, with a link that checks again, which the card, a part of
    the page, presses by itself after $checkAgainSeconds a set number of times; paid, the page is loaded whole
    and the browser sent back. Each leads back to the page the press was made on ($from).
--}}
@use('App\Http\Controllers\Portal\Store\ShowStoreCharge')
@use('App\Services\Checkout\CheckoutWords')
@use('App\Support\Admin\MembershipWords')
@php
    $waiting = CheckoutWords::chargeWaiting($charge->state);
@endphp
<x-layouts.portal :title="ShowStoreCharge::TITLE" width="reading">
    <x-page-header :title="ShowStoreCharge::TITLE" :back="route($from->route())" :back-label="$from->name()" />
    <x-card title="{{ MembershipWords::money($charge->amount) }} for {{ $charge->description }}" id="chargeTitle" testid="storeCharge" part="charge" :data-mh-read-again="$waiting ? (string) $checkAgainSeconds : null" :data-mh-read-again-for="$waiting ? $charge->id : null">
        @if ($waiting)
            <div data-testid="chargeWaiting" role="status">
                <p>Your payment is being processed. This page updates by itself in a moment. Do not pay again.</p>
                <x-button variant="soft" :href="route('portal.store.charge', ['chargeId' => $charge->id] + $from->query())" testid="chargeCheckAgain" class="w-100">Check again</x-button>
            </div>
        @else
            <x-alert tone="danger" data-testid="chargeFailed">{{ $failure }} You do not have it yet.</x-alert>
            <x-button variant="primary" :href="route($from->route())" class="w-100">{{ $from->backLabel() }}</x-button>
        @endif
    </x-card>
</x-layouts.portal>
