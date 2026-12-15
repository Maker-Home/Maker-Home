{{--
    The page after a donation's payment (App\Http\Controllers\Public\Donations\ShowDonation), at the reading
    width, drawn by where the purchase stands. Completed: thanks, and that the receipt is on its way.
    Expired or canceled: nothing was charged, and "Start again" to Donate. Unfulfilled: the server's words, then
    where the money is as the server says it (RefundWords).
    Open: while the payment is still going through, it says so; otherwise the gift line by line with the
    total and the one button that pays it, with the check (<x-feature::signIn.challenge>) in its form while payments ask one
    and the ways to pay offered for the purchase where there is more than one ($payChoice, <x-feature::billing.pay-with>), or, while payments cannot be taken, what is so and no button. Where
    the giver's credit covers it all (amountDue is nothing), the button gives it with the credit and no card,
    never "Give $0", and the thanks then say it was paid with their credit; its receipt is sent all the same.
    Every press is a plain form and works with script off, but for the check, which says it needs script.
    Each carries the purchase's version tag as the page read it (App\Support\Admin\RecordTags).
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
    // What the card is charged: the total less the giver's credit that comes off, as the server says (PAY-32).
    $due = $purchase?->amountDue;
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
        <x-alert tone="success" data-testid="donationDone">{{ $purchase->amountDue->amount === 0 && $purchase->creditApplied->amount > 0 ? 'Thank you. It was paid with your credit, and your receipt is on its way.' : 'Thank you. Your receipt is on its way.' }}</x-alert>
    @elseif ($state === PurchaseState::Expired || $state === PurchaseState::Canceled)
        <x-card title="Nothing was charged" id="donationEndedTitle" testid="donationEnded">
            <p>Nothing was charged.</p>
            <x-button variant="primary" :href="route('donate', [], false)" testid="donationStartAgain">Start again</x-button>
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
            <x-feature::billing.credit-off :credit="$purchase->creditApplied" :due="$due" testid="donation" class="mb-3" />
            @if ($due->amount === 0)
                <form method="post" action="{{ route('donate.checkouts', ['purchaseId' => $purchase->id], false) }}" data-testid="donationFinishForm" data-mh-page>
                    @csrf
                    <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), ShowDonation::FORM, $purchase->etag)" />
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                    <p>Your credit covers this gift, so nothing is charged to a card.</p>
                    <x-button variant="primary" testid="donationFinish" class="w-100">Give with your credit</x-button>
                </form>
            @elseif ($guardRefusal !== null)
                <x-refusal :refusal="$guardRefusal" />
            @elseif ($guardWords !== null)
                <p class="mb-0" data-testid="donationGuard">{{ $guardWords }}</p>
            @else
                <form method="post" action="{{ route('donate.checkouts', ['purchaseId' => $purchase->id], false) }}" autocomplete="off" data-testid="donationPayForm" data-mh-page>
                    @csrf
                    <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), ShowDonation::FORM, $purchase->etag)" />
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                    <input type="hidden" name="{{ PurchaseCheckouts::SHOWN }}" value="{{ AmountShown::field($due) }}">
                    @if ($challenge !== null)
                        <x-feature::signIn.challenge :challenge="$challenge" />
                    @endif
                    <x-feature::billing.pay-with :choice="$payChoice" />
                    <p class="form-hint">You type your card on the next page.</p>
                    <x-button variant="primary" testid="donationPay" class="w-100" :disabled="$challenge !== null" :data-mh-challenge-send="$challenge?->challengeId">Give {{ MoneyAmount::shown($due->amount, $due->currency) }}</x-button>
                </form>
            @endif
        </x-card>
    @endif
</x-layouts.public>
