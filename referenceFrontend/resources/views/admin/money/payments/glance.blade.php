{{--
    The At a glance column of a payment's page (D317, <x-record-aside>), read from the payment the page reads
    and nothing else. Both cards stand in its `lead`, so on a phone they stand above the open section. The
    status card: Disputed in the danger tone where the read gives a dispute, Waiting for a decision in the
    warning tone where it waits for the treasurer's decision, and otherwise Received (<x-status>); the amount
    in the kit's big line (.mh-record-aside__figure); and under it the method, the day it was received and
    the payer, a link to their page, and, where the payment has a posting to the books the person may read, its
    posting line (<x-feature::accounting.posting-line>, the part #paymentPosting) with Retry where it offers one. The Summary, what became of the money: Applied to, how many invoices its
    lines paid, a link to the Payment tab; Refunded, Refundable (what the read says may still be refunded, or
    what is left of it), and Refunds waiting, where the read gives the refunds ordered and not yet settled,
    each a link to the Refunds tab; Left as credit, a link to the Payment tab; Dispute, its state as a link
    to the dispute, or "None" as a link to the Payment tab; and Reference, the charge's id at the payment
    company, where it has one. Then, each where the read gives it: Billed to, the legal name the payment
    keeps where it differs from the payer's name (MEM-13); Charge, a link to the charge that took it;
    Recorded manually, a link to who recorded it; Paid for; Where it came from, Imported; and Note. The
    Payment tab holds no summary of its own. Each card is a part of the page (paymentGlance,
    paymentGlanceSummary), which every press of the page redraws (ShowPayment::ACTS, ShowPayment::HEAD).
--}}
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@php
    $invoiceCount = count(array_unique(array_map(static fn (object $paid): string => $paid->invoiceId, $payment->paidLines)));
    $refunds = '#paymentRefunds';
    $refundable = $payment->refundable ?? $left;
    $money = static fn (\App\ApiClient\Money $amount): string => MoneyWords::isNothing($amount) ? 'None' : MoneyWords::money($amount);
@endphp
<x-record-aside>
    <x-slot:lead>
        <x-card title="Status" id="paymentGlanceTitle" part="paymentGlance" testid="glanceLead" :level="2">
            @if ($payment->dispute !== null)
                <x-status tone="danger" data-testid="glanceStatus">Disputed</x-status>
            @elseif ($payment->awaitingDecision)
                <x-status tone="warning" data-testid="glanceStatus">Waiting for a decision</x-status>
            @else
                <x-status tone="success" data-testid="glanceStatus">Received</x-status>
            @endif
            <p class="mh-record-aside__figure" data-testid="glanceFigure">{{ MoneyWords::money($payment->amount) }}</p>
            <p @class(['text-secondary', 'mb-0' => $posting === null]) data-testid="glanceUnder">{{ MoneyWords::method($payment->method) }} · {{ MembershipWords::day($payment->receivedOn) }} · <x-person-link :person="$payment->payer" plain data-testid="payer" /></p>
            <div id="paymentPosting" data-mh-part><x-feature::accounting.posting-line :posting="$posting" target="paymentPosting" :books="$booksName" /></div>
        </x-card>
        <x-card title="Summary" id="paymentGlanceSummaryTitle" part="paymentGlanceSummary" testid="glanceSummary" :level="2">
            <dl class="mb-0">
                <dt>Applied to</dt><dd data-testid="glanceApplied"><a href="#paymentSummary">{{ $invoiceCount === 0 ? 'Nothing' : $invoiceCount.' '.($invoiceCount === 1 ? 'invoice' : 'invoices') }}</a></dd>
                <dt>Refunded</dt><dd data-testid="glanceRefunded"><a href="{{ $refunds }}">{{ $money($payment->refunded) }}</a></dd>
                <dt>Refundable</dt><dd data-testid="glanceRefundable"><a href="{{ $refunds }}">{{ $money($refundable) }}</a></dd>
                <dt>Left as credit</dt><dd data-testid="glanceCredit"><a href="#paymentSummary">{{ $money($payment->leftAsCredit) }}</a></dd>
                @if ($payment->openRefundOrders !== null)
                    @php($waiting = count($payment->openRefundOrders))
                    <dt>Refunds waiting</dt><dd data-testid="glanceRefundsWaiting"><a href="{{ $refunds }}">{{ $waiting === 0 ? 'None' : $waiting.' '.($waiting === 1 ? 'refund' : 'refunds') }}</a></dd>
                @endif
                <dt>Dispute</dt>
                <dd data-testid="glanceDispute">
                    @if ($payment->dispute !== null)
                        <a href="{{ route('admin.disputes.show', ['disputeId' => $payment->dispute->id]) }}" data-testid="disputeOfCharge">{{ MoneyWords::disputeState($payment->dispute->state) }}</a>
                    @else
                        <a href="#paymentSummary">None</a>
                    @endif
                </dd>
                @if ($payment->providerReference !== null)
                    <dt>Reference</dt><dd data-testid="glanceReference">{{ $payment->providerReference }}</dd>
                @endif
                @if ($payment->payerLegalName !== null && $payment->payerLegalName !== $payment->payer->name)
                    <dt>Billed to</dt><dd data-testid="billedTo">{{ $payment->payerLegalName }}</dd>
                @endif
                @if ($payment->chargeId !== null)
                    <dt>Charge</dt><dd><a href="{{ route('admin.charges.show', ['chargeId' => $payment->chargeId]) }}" data-testid="chargeLink">The charge</a></dd>
                @endif
                @if ($payment->recordedByPersonId !== null)
                    <dt>Recorded manually</dt><dd data-testid="recordedBy"><a href="{{ route('admin.people.show', ['personId' => $payment->recordedByPersonId]) }}">Who recorded it</a></dd>
                @endif
                @if ($payment->purchase !== null)
                    <dt>Paid for</dt><dd data-testid="purchase">{{ MoneyWords::purchaseType($payment->purchase->type) }}: {{ $payment->purchase->subject->name }}<div class="text-secondary small">{{ MoneyWords::purchaseState($payment->purchase->state) }}</div></dd>
                @endif
                @if ($payment->broughtByImport)
                    <dt>Where it came from</dt><dd data-testid="imported">Imported</dd>
                @endif
                @if ($payment->note !== null)
                    <dt>Note</dt><dd data-testid="note">{{ $payment->note }}</dd>
                @endif
            </dl>
        </x-card>
    </x-slot:lead>
</x-record-aside>
