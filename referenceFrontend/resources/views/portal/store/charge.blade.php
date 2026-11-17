{{--
    What came of the charge for an item just bought or a gift just given, while it is not paid
    (App\Http\Controllers\Portal\Store\ShowStoreCharge): not paid, with why in plain words ($failure), and the item was
    not bought; or still waiting, with a link that checks again, which public/assets/checkAgain.js follows by
    itself. Paid, the browser is already back at the Store. Each leads back to the Store.
--}}
@use('App\Http\Controllers\Portal\Store\ShowStoreCharge')
@use('App\Services\Checkout\CheckoutWords')
@use('App\Support\Admin\MembershipWords')
@php
    $waiting = CheckoutWords::chargeWaiting($charge->state);
@endphp
<x-layouts.portal :title="ShowStoreCharge::TITLE" width="reading">
    @if ($waiting)
        <x-slot:scripts>
            <script src="/assets/checkAgain.js?v={{ (int) filemtime(public_path('assets/checkAgain.js')) }}" defer></script>
        </x-slot:scripts>
    @endif
    <x-page-header :title="ShowStoreCharge::TITLE" :back="route('portal.store')" back-label="Store" />
    <x-card title="{{ MembershipWords::money($charge->amount) }} for {{ $charge->description }}" id="chargeTitle" testid="storeCharge">
        @if ($waiting)
            <div data-testid="chargeWaiting" data-mh-check-again="{{ $checkAgainSeconds }}" data-mh-check-again-for="{{ $charge->id }}" role="status">
                <p>Your payment is being processed. This page updates by itself in a moment. Do not pay again.</p>
                <a class="btn mh-btn--soft w-100" href="{{ route('portal.store.charge', ['chargeId' => $charge->id]) }}" data-testid="chargeCheckAgain">Check again</a>
            </div>
        @else
            <div class="alert alert-danger" role="alert" data-testid="chargeFailed">{{ $failure }} You do not have it yet.</div>
            <a class="btn btn-primary w-100" href="{{ route('portal.store') }}">Back to the Store</a>
        @endif
    </x-card>
</x-layouts.portal>
