{{--
    The page after a donation's payment (App\Http\Controllers\Public\Donations\ShowDonation), at the reading
    width, drawn by where the purchase stands. Completed: thanks, and that the receipt is on its way.
    Expired or canceled: nothing was charged, and "Start again" to Donate. Unfulfilled: the server's words, then
    where the money is as the server says it (RefundWords).
    Open: while the payment is still going through, it says so; otherwise the gift line by line with the
    total and the one button that pays it, or, while payments cannot be taken, what is so and no button.
    Every press is a plain form and works with script off.
--}}
@use('App\ApiClient\PurchaseState')
@use('App\Http\Controllers\Public\Donations\ShowDonation')
@use('App\Services\Checkout\PurchaseCheckouts')
@use('App\Services\Purchases\RefundWords')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyAmount')
@use('App\Support\Payments\AmountShown')
@php
    $state = $purchase?->state;
    $refusal = $faults->refusalFor(ShowDonation::FORM);
    $total = $purchase?->price->total;
    $title = match ($state) {
        PurchaseState::Completed => 'Thank you',
        PurchaseState::Expired, PurchaseState::Canceled => 'Nothing was charged',
        PurchaseState::Unfulfilled => 'Your donation could not be recorded',
        default => 'Donation',
    };
@endphp
<x-layouts.public :title="$title" width="reading">
    <x-page-header :title="$title">{{ $purchase?->subject->name }}</x-page-header>
    @if ($readRefusal !== null)
        <x-refusal :refusal="$readRefusal" />
    @elseif ($state === PurchaseState::Completed)
        <div class="alert alert-success" role="status" data-testid="donationDone">Thank you. Your receipt is on its way to your email.</div>
    @elseif ($state === PurchaseState::Expired || $state === PurchaseState::Canceled)
        <x-card title="Nothing was charged" id="donationEndedTitle" testid="donationEnded">
            <p>Nothing was charged.</p>
            <a class="btn btn-primary" href="{{ route('donate', [], false) }}" data-testid="donationStartAgain">Start again</a>
        </x-card>
    @elseif ($state === PurchaseState::Unfulfilled)
        <x-card title="Your payment is safe" id="donationUnfulfilledTitle" testid="donationUnfulfilled">
            @php($refundWords = RefundWords::of($purchase))
            <p @class(['mb-0' => $refundWords === null])>{{ $purchase->unfulfilledReason }}</p>
            @if ($refundWords !== null)
                <p class="mb-0" data-testid="donationRefund">{{ $refundWords }}</p>
            @endif
        </x-card>
    @elseif ($purchase->paymentUnderWay)
        <p role="status" data-testid="donationUnderWay">{{ ShowDonation::UNDER_WAY }}</p>
    @else
        @if ($refusal !== null)
            <x-refusal :refusal="$refusal" />
        @endif
        <x-card title="Your donation" id="donationPriceTitle" testid="donationPrice">
            <ul class="list-unstyled mb-2" data-testid="donationLines">
                @foreach ($purchase->price->lines as $line)
                    <li class="d-flex justify-content-between"><span>{{ $line->words }}</span><span>{{ MoneyAmount::shown($line->total->amount, $line->total->currency) }}</span></li>
                @endforeach
            </ul>
            <p class="fw-bold d-flex justify-content-between mb-3"><span>Total</span><span data-testid="donationTotal">{{ MoneyAmount::shown($total->amount, $total->currency) }}</span></p>
            @if ($guardRefusal !== null)
                <x-refusal :refusal="$guardRefusal" />
            @elseif ($guardWords !== null)
                <p class="mb-0" data-testid="donationGuard">{{ $guardWords }}</p>
            @else
                <form method="post" action="{{ route('donate.checkouts', ['purchaseId' => $purchase->id], false) }}" autocomplete="off" data-testid="donationPayForm" data-mh-page>
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                    <input type="hidden" name="{{ PurchaseCheckouts::SHOWN }}" value="{{ AmountShown::field($total) }}">
                    <p class="form-hint">You type your card on the next page.</p>
                    <button type="submit" class="btn btn-primary w-100" data-testid="donationPay">Give {{ MoneyAmount::shown($total->amount, $total->currency) }}</button>
                </form>
            @endif
        </x-card>
    @endif
</x-layouts.public>
