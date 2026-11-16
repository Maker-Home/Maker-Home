{{--
    What came of the charge for a service just taken (App\Http\Controllers\Portal\Services\ShowServiceCharge):
    paid, and the service is theirs; not paid, with why in plain words, and the service was not taken; or still
    waiting, with a link that checks again, which public/assets/checkAgain.js follows by itself. Each leads back
    to the Services page.
--}}
@use('App\ApiClient\PaymentsChargeState')
@use('App\Http\Controllers\Portal\Services\ShowServiceCharge')
@use('App\Services\Checkout\CheckoutWords')
@use('App\Support\Admin\MembershipWords')
@php
    $waiting = CheckoutWords::chargeWaiting($charge->state);
@endphp
<x-layouts.portal :title="ShowServiceCharge::TITLE" width="reading">
    @if ($waiting)
        <x-slot:scripts>
            <script src="/assets/checkAgain.js?v={{ (int) filemtime(public_path('assets/checkAgain.js')) }}" defer></script>
        </x-slot:scripts>
    @endif
    <x-page-header :title="ShowServiceCharge::TITLE" :back="route('portal.services')" back-label="Services" />
    <x-card title="{{ MembershipWords::money($charge->amount) }} for {{ $charge->description }}" id="chargeTitle" testid="serviceCharge">
        @if ($waiting)
            <div data-testid="chargeWaiting" data-mh-check-again="{{ $checkAgainSeconds }}" data-mh-check-again-for="{{ $charge->id }}" role="status">
                <p>The payment company has not said yet whether this went through. This page checks again by itself in a moment. Do not take it again.</p>
                <a class="btn mh-btn--soft w-100" href="{{ route('portal.services.charge', ['chargeId' => $charge->id]) }}" data-testid="chargeCheckAgain">Check again</a>
            </div>
        @elseif ($charge->state === PaymentsChargeState::Succeeded)
            <div class="alert alert-success" role="status" data-testid="chargeSucceeded">Paid. Thank you. It is yours now, and your receipt is on your Payments page.</div>
            <a class="btn btn-primary w-100" href="{{ route('portal.services') }}">See your services</a>
        @else
            <div class="alert alert-danger" role="alert" data-testid="chargeFailed">{{ $charge->state === PaymentsChargeState::Failed ? CheckoutWords::failed($charge->failureReason) : CheckoutWords::NOT_TAKEN }} You do not have it yet.</div>
            <a class="btn btn-primary w-100" href="{{ route('portal.services') }}">Back to Services</a>
        @endif
    </x-card>
</x-layouts.portal>
