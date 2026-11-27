{{--
    What came of a charge to the member's saved card (App\Http\Controllers\Portal\Payments\ShowCharge):
    paid, not paid with why in plain words, or still waiting with a link that checks again. While it
    waits, the card is a part of the page that public/assets/parts.js reads again by itself after
    $checkAgainSeconds, a set number of times for the charge, and draws what came of it in place; with
    script off the link is pressed by hand. Each leads back to the Billing page.
--}}
@use('App\Services\Checkout\CheckoutWords')
@use('App\Support\Admin\MoneyAmount')
@use('App\ApiClient\PaymentsChargeState')
@php
    $waiting = CheckoutWords::chargeWaiting($charge->state);
@endphp
<x-layouts.portal :title="\App\Http\Controllers\Portal\Payments\ShowCharge::TITLE" width="reading">
    <x-page-header :title="\App\Http\Controllers\Portal\Payments\ShowCharge::TITLE" :back="route('portal.payments')" back-label="Payments" />
    <x-card title="{{ MoneyAmount::shown($charge->amount->amount, $charge->amount->currency) }} for {{ $charge->description }}" id="chargeTitle" testid="charge" part="charge" :data-mh-read-again="$waiting ? (string) $checkAgainSeconds : null" :data-mh-read-again-for="$waiting ? $charge->id : null">
        @if ($waiting)
            <div data-testid="chargeWaiting" role="status">
                <p>Your payment is being processed. This page updates by itself in a moment. Do not pay again.</p>
                <x-button variant="soft" :href="route('portal.payments.charge', ['chargeId' => $charge->id])" testid="chargeCheckAgain" class="w-100">Check again</x-button>
            </div>
        @elseif ($charge->state === PaymentsChargeState::Succeeded)
            <div class="alert alert-success" role="status" data-testid="chargeSucceeded">Paid. Thank you. Your receipt is on your Billing page.</div>
            <x-button variant="primary" :href="route('portal.payments')" class="w-100">Back to Billing</x-button>
        @else
            <div class="alert alert-danger" role="alert" data-testid="chargeFailed">{{ $charge->state === PaymentsChargeState::Failed ? CheckoutWords::failed($charge->failureReason) : CheckoutWords::NOT_TAKEN }}</div>
            <x-button variant="primary" :href="route('portal.payments')" class="w-100">Back to Billing, to pay another way</x-button>
        @endif
    </x-card>
</x-layouts.portal>
