{{--
    The forms that pay one of the member's invoices (docs/design.md POR-6, PAY-16, PAY-32), the same on the
    Billing page's To pay card (portal.payments.show) and on the invoice's own page (portal.payments.invoice):
    Pay with your saved card, where a card is saved, which names what the card is charged once their credit
    comes off and the credit under it, as the invoice's own read says (`read`), and carries that amount back,
    or Pay with your credit where the credit pays it all; and Pay with a new card, with "Also save the card for
    renewals" ticked where the invoice pays for a membership's term, where no card is saved, and the ways to
    pay offered for it (`payChoice`). Each carries its own key (`keys`). `fromInvoice` marks the forms of the
    invoice's page, which carry it back (PaymentForms::FROM_INVOICE), so a refusal, and the way back from a
    checkout, lead to that page and not to Billing. Each starts a checkout or a charge, so each is a page of
    its own (data-mh-page).
--}}
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyAmount')
@use('App\Http\Controllers\Portal\Payments\PaymentForms')
@use('App\Http\Controllers\Portal\Payments\ShowPayments')
@use('App\Http\Controllers\Portal\Payments\PayWithNewCard')
@use('App\Http\Controllers\Portal\Payments\PayWithSavedMethod')
@use('App\Support\Payments\AmountShown')
@use('App\Support\Portal\MembershipChoices')
@php
    $owedShown = static fn (\App\ApiClient\Money $amount): string => MoneyAmount::shown($amount->amount, $amount->currency);
@endphp
<div class="d-flex flex-wrap gap-2">
    @if ($method !== null)
        <form method="post" action="{{ route('portal.payments.payWithSavedMethod', ['invoiceId' => $invoice->id]) }}" data-testid="payWithSavedMethodForm" data-mh-page>
            @csrf
            <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), ShowPayments::savedMethodPayForm($invoice->id), ($read ?? $invoice)->etag)" />
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $keys['savedMethod'] ?? '' }}">
            @if ($fromInvoice)
                <input type="hidden" name="{{ PaymentForms::FROM_INVOICE }}" value="1">
            @endif
            @if ($read !== null)
                <input type="hidden" name="{{ PayWithSavedMethod::SHOWN }}" value="{{ AmountShown::field($read->amountDue) }}">
                <x-feature::billing.credit-off :credit="$read->creditApplied" :due="$read->amountDue" testid="invoiceToPay" />
            @endif
            @if ($read !== null && $read->amountDue->amount === 0)
                <x-button variant="primary" :of="'invoice '.$invoice->reference">Pay with your credit</x-button>
            @else
                <x-button variant="primary" :of="'invoice '.$invoice->reference">Pay {{ $owedShown($read->amountDue ?? $invoice->owed) }} with your saved card</x-button>
            @endif
        </form>
    @endif
    <form method="post" action="{{ route('portal.payments.payWithNewCard', ['invoiceId' => $invoice->id]) }}" data-testid="payWithNewCardForm" data-mh-page>
        @csrf
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $keys['newCard'] ?? '' }}">
        @if ($fromInvoice)
            <input type="hidden" name="{{ PaymentForms::FROM_INVOICE }}" value="1">
        @endif
        @if ($method === null && $methodsRefused === null)
            <div class="mb-2">
                <x-field :form="ShowPayments::newCardPayForm($invoice->id)" :faults="$faults" :field="PayWithNewCard::SAVE_FIELD" :id="'saveMethod'.$invoice->id" label="Also save the card for renewals" type="checkbox"
                         :checked="MembershipChoices::paysMembershipTerm($invoice)" />
            </div>
        @endif
        @php($saveTicked = $faults->form === ShowPayments::newCardPayForm($invoice->id) ? old(PayWithNewCard::SAVE_FIELD) === '1' : MembershipChoices::paysMembershipTerm($invoice))
        <x-feature::billing.pay-with :choice="$payChoice" :current="$method === null && $methodsRefused === null ? ($saveTicked ? '1' : '') : null" />
        <x-button :variant="$method === null ? 'primary' : 'secondary'" :of="'invoice '.$invoice->reference">Pay with a new card</x-button>
    </form>
</div>
