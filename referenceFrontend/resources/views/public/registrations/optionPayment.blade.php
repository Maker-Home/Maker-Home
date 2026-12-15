{{--
    The page that pays for a dearer option on the person's own phone
    (App\Http\Controllers\Public\Registrations\ShowOptionPayment, EVT-44, PAY-24): $purchase is the purchase as
    its read answers it, or null where this browser keeps no secret for it or the read was refused, which
    says to scan the code again. Open, it lists the lines and what is due, and Pay, which sends the total
    drawn ($shown) and the press's key ($key) and goes on to the checkout page. Where public checkout asks a
    check of this caller, the form draws it ($challenge) and Pay waits for it; where it is paused, or asks a
    check this page cannot draw, $guardWords says so and no Pay is drawn. $payChoice offers the ways to pay. Completed, it says the option
    is changed; ran out or let go, it says to ask again. A refusal of the press is drawn at the top.
--}}
@use('App\ApiClient\PurchaseState')
@use('App\Http\Controllers\Public\Registrations\ShowOptionPayment')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyAmount')
<x-layouts.public :title="ShowOptionPayment::TITLE" width="reading">
    <x-page-header :title="ShowOptionPayment::TITLE" />
    @if ($faults->refusalFor(ShowOptionPayment::FORM) !== null)
        <x-refusal :refusal="$faults->refusalFor(ShowOptionPayment::FORM)" />
    @endif
    <x-card :title="$purchase?->subject->name ?? ShowOptionPayment::TITLE" id="optionPaymentTitle" testid="optionPayment">
        @if ($purchase === null)
            <p class="mb-0" data-testid="optionPaymentScanAgain">This page needs the code you were shown. Scan it again.</p>
        @elseif ($state === PurchaseState::Completed)
            <p class="mb-0" data-testid="optionPaymentDone">Paid. The option is changed.</p>
        @elseif ($state !== PurchaseState::Open)
            <p class="mb-0" data-testid="optionPaymentOver">This payment is no longer open. Ask for the change again.</p>
        @else
            <ul class="list-unstyled" data-testid="optionPaymentLines">
                @foreach ($purchase->price->lines as $line)
                    <li class="d-flex justify-content-between"><span>{{ $line->words }}</span><span>{{ MoneyAmount::shown($line->total->amount, $line->total->currency) }}</span></li>
                @endforeach
            </ul>
            <p class="fw-bold d-flex justify-content-between"><span>Due</span><span data-testid="optionPaymentDue">{{ MoneyAmount::shown($purchase->amountDue->amount, $purchase->amountDue->currency) }}</span></p>
            @if ($guardWords !== null)
                <p class="mb-0" data-testid="optionPaymentGuard">{{ $guardWords }}</p>
            @else
            <form method="post" action="{{ route('optionPayment.checkouts', ['purchaseId' => $purchase->id], false) }}" autocomplete="off" data-testid="optionPaymentForm" data-mh-page>
                @csrf
                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
                <input type="hidden" name="{{ ShowOptionPayment::SHOWN }}" value="{{ $shown }}">
                @if ($challenge !== null)
                    <x-feature::signIn.challenge :challenge="$challenge" />
                @endif
                <x-feature::billing.pay-with :choice="$payChoice" />
                <x-button variant="primary" class="w-100" testid="optionPaymentPay" :disabled="$challenge !== null" :data-mh-challenge-send="$challenge?->challengeId">Pay {{ MoneyAmount::shown($purchase->amountDue->amount, $purchase->amountDue->currency) }}</x-button>
            </form>
            @endif
        @endif
    </x-card>
</x-layouts.public>
