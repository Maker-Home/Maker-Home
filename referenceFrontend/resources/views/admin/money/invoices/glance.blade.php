{{--
    The At a glance column of an invoice's page (D317, <x-record-aside>), read from the invoice the page reads
    and nothing else, and not printed: the invoice document beside it says every figure. Its cards stand in
    its `lead`, so on a phone they stand above the document. The status card: where the invoice stands
    (<x-status>), Overdue in the danger tone where it is; the amount due in the kit's big line
    (.mh-record-aside__figure), the read's amountDue once the payer's credit comes off, or "Paid in full"
    where nothing is due ("Nothing due" on a void invoice); and under it the due day and the total. Details:
    Payer, a link to their page where the caller may open it; Billed to, the legal name the invoice keeps for
    who it was raised for, where the read gives it and it differs from the payer's; Type, where it came from;
    Reason, where it has one; and Raised, when, and by billing, by the person who raised it by hand, or by
    the key that asked. Corrections: each void and amount waived, the oldest first, of which line, why, and
    when. Each card is a part of the page (invoiceGlance, invoiceGlanceSummary, invoiceGlanceCorrections),
    which every press of the page redraws (ShowInvoice::HEAD, ShowInvoice::CHARGE, ShowInvoice::DETAILS).
--}}
@use('App\ApiClient\LedgerInvoiceState')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@php
    $due = $invoice->amountDue ?? $invoice->owed;
    $corrections = [];
    foreach ($invoice->lines as $line) {
        foreach ($line->adjustments as $adjustment) {
            $corrections[] = ['line' => $line, 'adjustment' => $adjustment];
        }
    }
    usort($corrections, static fn (array $one, array $other): int => $one['adjustment']->createdAt <=> $other['adjustment']->createdAt);
@endphp
<x-record-aside class="mh-invoice-screen">
    <x-slot:lead>
        <x-card title="Status" id="invoiceGlanceTitle" part="invoiceGlance" testid="glanceLead" :level="2">
            <x-status :tone="MoneyWords::invoiceTone($invoice->state, $invoice->overdue)" data-testid="glanceStatus">{{ $invoice->overdue ? 'Overdue' : MoneyWords::invoiceState($invoice->state) }}</x-status>
            <p class="mh-record-aside__figure" data-testid="glanceFigure">{{ MoneyWords::isNothing($due) ? ($invoice->state === LedgerInvoiceState::Void ? 'Nothing due' : 'Paid in full') : MoneyWords::money($due).' due' }}</p>
            <p class="text-secondary mb-0" data-testid="glanceUnder">Due {{ MembershipWords::day($invoice->dueOn) }} · of {{ MoneyWords::money($invoice->total) }}</p>
        </x-card>
        <x-card title="Details" id="invoiceGlanceSummaryTitle" part="invoiceGlanceSummary" testid="glanceSummary" :level="2">
            <dl class="mb-0">
                <dt>Payer</dt><dd data-testid="glancePayer"><x-person-link :person="$invoice->payer" data-testid="payer" /></dd>
                @if ($invoice->raisedFor !== null && $invoice->raisedFor->legalName !== $invoice->payer->name)
                    <dt>Billed to</dt><dd data-testid="billedTo">{{ $invoice->raisedFor->legalName }}</dd>
                @endif
                <dt>Type</dt><dd data-testid="glanceType">{{ MoneyWords::invoiceType($invoice->type) }}</dd>
                @if ($invoice->reason !== null)
                    <dt>Reason</dt><dd data-testid="glanceReason">{{ $invoice->reason }}</dd>
                @endif
                <dt>Raised</dt>
                <dd class="mb-0" data-testid="glanceRaised"><x-moment :at="$invoice->raisedAt" /> · @if ($invoice->raisedByIntegrationKey !== null)by {{ $invoice->raisedByIntegrationKey->name }}@elseif ($invoice->raisedByPersonId !== null)<a href="{{ route('admin.people.show', ['personId' => $invoice->raisedByPersonId]) }}">by hand</a>@else by billing @endif</dd>
            </dl>
        </x-card>
        <x-card title="Corrections" id="invoiceGlanceCorrectionsTitle" part="invoiceGlanceCorrections" testid="glanceCorrections" :level="2">
            @if ($corrections === [])
                <p class="text-secondary mb-0" data-testid="noCorrections">None.</p>
            @else
                <ul class="list-unstyled mb-0">
                    @foreach ($corrections as $correction)
                        <li @class(['mb-2' => ! $loop->last]) data-testid="adjustment">{{ MoneyWords::adjustmentType($correction['adjustment']->type) }} {{ MoneyWords::money($correction['adjustment']->amount) }} of {{ $correction['line']->words }}: {{ $correction['adjustment']->reason }}<span class="d-block text-secondary small"><x-moment :at="$correction['adjustment']->createdAt" /></span></li>
                    @endforeach
                </ul>
            @endif
        </x-card>
    </x-slot:lead>
</x-record-aside>
