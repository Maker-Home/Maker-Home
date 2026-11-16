{{--
    What came of a charge to the member's saved card (App\Http\Controllers\Portal\Payments\ShowCharge):
    paid, not paid with why in plain words, or still waiting with a link that checks again, which
    public/assets/checkAgain.js follows by itself. Each leads back to the Payments page.
--}}
@use('App\Services\Checkout\CheckoutWords')
@use('App\Support\Admin\MoneyAmount')
@use('App\ApiClient\PaymentsChargeState')
@php
    $waiting = CheckoutWords::chargeWaiting($charge->state);
@endphp
<x-layouts.portal :title="\App\Http\Controllers\Portal\Payments\ShowCharge::TITLE" width="reading">
    @if ($waiting)
        <x-slot:scripts>
            <script src="/assets/checkAgain.js?v={{ (int) filemtime(public_path('assets/checkAgain.js')) }}" defer></script>
        </x-slot:scripts>
    @endif
    <x-page-header :title="\App\Http\Controllers\Portal\Payments\ShowCharge::TITLE" :back="route('portal.payments')" back-label="Payments" />
    <x-card title="{{ MoneyAmount::shown($charge->amount->amount, $charge->amount->currency) }} for {{ $charge->description }}" id="chargeTitle" testid="charge">
        @if ($waiting)
            <div data-testid="chargeWaiting" data-mh-check-again="{{ $checkAgainSeconds }}" data-mh-check-again-for="{{ $charge->id }}" role="status">
                <p>The payment company has not said yet whether this went through. This page checks again by itself in a moment. Do not pay again.</p>
                <a class="btn mh-btn--soft w-100" href="{{ route('portal.payments.charge', ['chargeId' => $charge->id]) }}" data-testid="chargeCheckAgain">Check again</a>
            </div>
        @elseif ($charge->state === PaymentsChargeState::Succeeded)
            <div class="alert alert-success" role="status" data-testid="chargeSucceeded">Paid. Thank you. Your receipt is on your Payments page.</div>
            <a class="btn btn-primary w-100" href="{{ route('portal.payments') }}">Back to Payments</a>
        @else
            <div class="alert alert-danger" role="alert" data-testid="chargeFailed">{{ $charge->state === PaymentsChargeState::Failed ? CheckoutWords::failed($charge->failureReason) : CheckoutWords::NOT_TAKEN }}</div>
            <a class="btn btn-primary w-100" href="{{ route('portal.payments') }}">Back to Payments, to pay another way</a>
        @endif
    </x-card>
</x-layouts.portal>
