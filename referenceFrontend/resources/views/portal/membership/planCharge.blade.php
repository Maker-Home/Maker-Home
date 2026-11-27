{{--
    What came of the payment for a change of plan (App\Http\Controllers\Portal\Membership\ShowPlanChangeCharge):
    paid, and the plan is $plan now; not paid, with why in plain words, and the plan has not changed; or still
    waiting, with a link that checks again. While it waits, the card is a part of the page that
    public/assets/parts.js reads again by itself after $checkAgainSeconds, a set number of times for the
    charge, and draws what came of it in place; with script off the link is pressed by hand. Each leads
    back to Billing.
--}}
@use('App\ApiClient\PaymentsChargeState')
@use('App\Http\Controllers\Portal\Membership\ShowPlanChangeCharge')
@use('App\Services\Checkout\CheckoutWords')
@use('App\Support\Admin\MembershipWords')
@php
    $waiting = CheckoutWords::chargeWaiting($charge->state);
@endphp
<x-layouts.portal :title="ShowPlanChangeCharge::TITLE" width="reading">
    <x-page-header :title="ShowPlanChangeCharge::TITLE" :back="route('portal.payments')" back-label="Billing" />
    <x-card title="{{ MembershipWords::money($charge->amount) }} for {{ $charge->description }}" id="chargeTitle" testid="planCharge" part="charge" :data-mh-read-again="$waiting ? (string) $checkAgainSeconds : null" :data-mh-read-again-for="$waiting ? $charge->id : null">
        @if ($waiting)
            <div data-testid="chargeWaiting" role="status">
                <p>Your payment is being processed. This page updates by itself in a moment. Do not confirm the change again.</p>
                <x-button variant="soft" :href="route('portal.membership.planCharge', ['chargeId' => $charge->id])" testid="chargeCheckAgain" class="w-100">Check again</x-button>
            </div>
        @elseif ($charge->state === PaymentsChargeState::Succeeded)
            <div class="alert alert-success" role="status" data-testid="chargeSucceeded">{{ $plan === null ? 'Paid. Your plan has changed.' : 'Your plan is now '.$plan.'.' }} Your receipt is on your Billing page.</div>
            <x-button variant="primary" :href="route('portal.payments')" class="w-100">Billing</x-button>
        @else
            <div class="alert alert-danger" role="alert" data-testid="chargeFailed">{{ $charge->state === PaymentsChargeState::Failed ? 'Your card was declined.' : 'The payment did not go through.' }} Your plan has not changed.</div>
            <x-button variant="primary" :href="route('portal.payments')" class="w-100">Back to Billing</x-button>
        @endif
    </x-card>
</x-layouts.portal>
