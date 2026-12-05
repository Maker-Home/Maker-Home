{{--
    The At a glance column of an invoice's page (D317, <x-record-aside>), read from the invoice the page reads
    and nothing else. Both cards stand in its `lead`, so on a phone they stand above the open section. The
    status card: where the invoice stands (<x-status>), Overdue in the danger tone where it is; the amount
    due in the kit's big line (.mh-record-aside__figure), the read's amountDue once the payer's credit comes
    off, or "Paid in full" where nothing is due ("Nothing due" on a void invoice); and under it the due day
    and the total. The Summary: Payer, a link to their page where the caller may open it; Billed to, the legal name
    the invoice keeps for who it was raised for, where the read gives it and it differs from the payer's;
    Total, Tax and Paid, each a link to the Invoice tab that holds the lines; Credit applied, where the read
    gives it; Type, where it came from, and Reason, where it has one, each a link to the Invoice tab;
    Payments, how many, a link to the Payments tab; and Raised, when, and by billing, by the person who raised
    it by hand, or by the key that asked. The Invoice tab holds no summary of its own. Each card is a part of
    the page (invoiceGlance, invoiceGlanceSummary), which every press of the page redraws (ShowInvoice::HEAD,
    ShowInvoice::CHARGE, ShowInvoice::FACTS).
--}}
@use('App\ApiClient\LedgerInvoiceState')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@php
    $due = $invoice->amountDue ?? $invoice->owed;
    $lines = '#invoiceSummary';
    $paymentCount = count($invoice->payments);
@endphp
<x-record-aside>
    <x-slot:lead>
        <x-card title="Status" id="invoiceGlanceTitle" part="invoiceGlance" testid="glanceLead" :level="2">
            <x-status :tone="MoneyWords::invoiceTone($invoice->state, $invoice->overdue)" data-testid="glanceStatus">{{ $invoice->overdue ? 'Overdue' : MoneyWords::invoiceState($invoice->state) }}</x-status>
            <p class="mh-record-aside__figure" data-testid="glanceFigure">{{ MoneyWords::isNothing($due) ? ($invoice->state === LedgerInvoiceState::Void ? 'Nothing due' : 'Paid in full') : MoneyWords::money($due).' due' }}</p>
            <p class="text-secondary mb-0" data-testid="glanceUnder">Due {{ MembershipWords::day($invoice->dueOn) }} · of {{ MoneyWords::money($invoice->total) }}</p>
        </x-card>
        <x-card title="Summary" id="invoiceGlanceSummaryTitle" part="invoiceGlanceSummary" testid="glanceSummary" :level="2">
            <dl class="mb-0">
                <dt>Payer</dt><dd data-testid="glancePayer"><x-person-link :id="$invoice->payer->id" :name="$invoice->payer->name" data-testid="payer" /></dd>
                @if ($invoice->raisedFor !== null && $invoice->raisedFor->legalName !== $invoice->payer->name)
                    <dt>Billed to</dt><dd data-testid="billedTo">{{ $invoice->raisedFor->legalName }}</dd>
                @endif
                <dt>Total</dt><dd data-testid="glanceTotal"><a href="{{ $lines }}">{{ MoneyWords::money($invoice->total) }}</a></dd>
                <dt>Tax</dt><dd data-testid="glanceTax"><a href="{{ $lines }}">{{ MoneyWords::isNothing($invoice->tax) ? 'None' : MoneyWords::money($invoice->tax) }}</a></dd>
                <dt>Paid</dt><dd data-testid="glancePaid"><a href="{{ $lines }}">{{ MoneyWords::money($invoice->paid) }}</a></dd>
                @if ($invoice->creditApplied !== null)
                    <dt>Credit applied</dt><dd data-testid="glanceCredit"><a href="{{ $lines }}">{{ MoneyWords::isNothing($invoice->creditApplied) ? 'None' : MoneyWords::money($invoice->creditApplied) }}</a></dd>
                @endif
                <dt>Type</dt><dd data-testid="glanceType"><a href="{{ $lines }}">{{ MoneyWords::invoiceType($invoice->type) }}</a></dd>
                @if ($invoice->reason !== null)
                    <dt>Reason</dt><dd data-testid="glanceReason"><a href="{{ $lines }}">{{ $invoice->reason }}</a></dd>
                @endif
                <dt>Payments</dt><dd data-testid="glancePayments"><a href="#invoicePayments">{{ $paymentCount === 0 ? 'None' : $paymentCount.' '.($paymentCount === 1 ? 'payment' : 'payments') }}</a></dd>
                <dt>Raised</dt>
                <dd class="mb-0" data-testid="glanceRaised"><x-moment :at="$invoice->raisedAt" /> · @if ($invoice->raisedByIntegrationKey !== null)by {{ $invoice->raisedByIntegrationKey->name }}@elseif ($invoice->raisedByPersonId !== null)<a href="{{ route('admin.people.show', ['personId' => $invoice->raisedByPersonId]) }}">by hand</a>@else by billing @endif</dd>
            </dl>
        </x-card>
    </x-slot:lead>
</x-record-aside>
