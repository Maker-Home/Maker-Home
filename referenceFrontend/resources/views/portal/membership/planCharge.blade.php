{{--
    What came of the payment for a change of plan (App\Http\Controllers\Portal\Membership\ShowPlanChangeCharge):
    paid, and the plan is $plan now; not paid, with why in plain words, and the plan has not changed; or still
    waiting, with a link that checks again, which public/assets/checkAgain.js follows by itself. Each leads back
    to Manage membership.
--}}
@use('App\ApiClient\PaymentsChargeState')
@use('App\Http\Controllers\Portal\Membership\ShowPlanChangeCharge')
@use('App\Services\Checkout\CheckoutWords')
@use('App\Support\Admin\MembershipWords')
@php
    $waiting = CheckoutWords::chargeWaiting($charge->state);
@endphp
<x-layouts.portal :title="ShowPlanChangeCharge::TITLE" width="reading">
    @if ($waiting)
        <x-slot:scripts>
            <script src="/assets/checkAgain.js?v={{ (int) filemtime(public_path('assets/checkAgain.js')) }}" defer></script>
        </x-slot:scripts>
    @endif
    <x-page-header :title="ShowPlanChangeCharge::TITLE" :back="route('portal.membership')" back-label="Manage membership" />
    <x-card title="{{ MembershipWords::money($charge->amount) }} for {{ $charge->description }}" id="chargeTitle" testid="planCharge">
        @if ($waiting)
            <div data-testid="chargeWaiting" data-mh-check-again="{{ $checkAgainSeconds }}" data-mh-check-again-for="{{ $charge->id }}" role="status">
                <p>Your payment is being processed. This page updates by itself in a moment. Do not confirm the change again.</p>
                <a class="btn mh-btn--soft w-100" href="{{ route('portal.membership.planCharge', ['chargeId' => $charge->id]) }}" data-testid="chargeCheckAgain">Check again</a>
            </div>
        @elseif ($charge->state === PaymentsChargeState::Succeeded)
            <div class="alert alert-success" role="status" data-testid="chargeSucceeded">{{ $plan === null ? 'Paid. Your plan has changed.' : 'Your plan is now '.$plan.'.' }} Your receipt is on your Payments page.</div>
            <a class="btn btn-primary w-100" href="{{ route('portal.membership') }}">Manage membership</a>
        @else
            <div class="alert alert-danger" role="alert" data-testid="chargeFailed">{{ $charge->state === PaymentsChargeState::Failed ? 'Your card was declined.' : 'The payment did not go through.' }} Your plan has not changed.</div>
            <a class="btn btn-primary w-100" href="{{ route('portal.membership') }}">Back to Manage membership</a>
        @endif
    </x-card>
</x-layouts.portal>
