{{--
    One payment (App\Http\Controllers\Admin\Money\Payments\ShowPayment, PAY-5, PAY-10, PAY-11, PAY-24,
    W-15, W-123, ADM-1), a record's page with no field of its own, under its head (<x-record-head>, the part
    #paymentHead), which stays in view: the way back and stepping ($steps), the payment by its reference, and
    in the head's line its amount, its payer and the day it was received, with "Waiting for a decision" in
    the warning tone where it waits for the treasurer's decision, "Disputed" in the danger tone where the
    read gives a dispute and "Voided" for a voided payment, which pays nothing; under it, in small type, its method and its Reference, the charge's id at the
    payment company, where it has one. It has no Save. More holds its acts, each
    drawn disabled for a person who may not make the call it makes: while something is left to give back
    ($left), Refund (a payment made through the payment company, with no dispute that stops it,
    $refundable) and Record a refund made outside, each opening its form in a modal; and for a payment
    that waits for the decision, Refund, of its credit, and Keep it as credit, an "are you sure" box that
    names the amount and the person, carries $releaseKey and the payment's tag, and holds its reason and its
    refusal, opened again where it comes back refused.

    Under the head, in the part #paymentActs: a refusal of Keep it as credit as a notice where the payment
    is past waiting, so its box is not drawn; $disputes, the disputes that stop a refund, say why no refund
    is offered and lead to each; a payment that waits for the decision says so, with what it paid for and
    why that was not given. Then the part #paymentFacts holds the page's two sections, which the head links
    to. Payment: the card Details, the payer, a link to their page; Billed to, the legal name the payment keeps
    where it differs from the payer's name (MEM-13); what is Left as credit; the Dispute, its state as a link
    to it, where the read gives one; the Charge that took it; who Recorded it manually; what it Paid for; Where
    it came from, Imported; why it was Voided; its Note, each where the read gives it; and, where the payment has a posting to
    the books the person may read, its posting line (<x-feature::accounting.posting-line>, the part
    #paymentPosting) with Retry where it offers one. Then What it paid, each line it paid on its invoice ($paidLines, every page of the payment's include, as
    $refunds is of its refunds). Refunds: for a payment the import brought
    ($asksProviderReference), the card Refund from here, which says whether its charge's id at the payment
    company is given and matched; Check a charge, or once an id matches and while nothing is refunded Check
    another charge, opens the form that asks it in a modal (admin.money.payments.providerReference), drawn
    disabled for a person who may not set it, and a refusal of the id is drawn there. Then Refunds waiting, each refund ordered and still to settle leading to
    its own page, and the refunds, under a line of how much was refunded and how much can still be (the
    read's refundable, or what is left of it), each with the dispute it answers, what of it nothing could take and, for a
    person who may read the postings, its posting line (<x-feature::accounting.posting-line>) in a column Books, whose act redraws the card (#paymentRefundList).
    Every press acts in place (public/assets/parts.js) and redraws every part, the part it is made in
    first: Keep it as credit and the save of Check a charge by ShowPayment::ACTS, the modals of More by
    ShowPayment::HEAD. A press the API asks a reauthentication of loads the page with the dialog that
    confirms it is you. The refund's save leads on to the refund's own page.
--}}
@use('App\Http\Controllers\Admin\Money\Payments\ShowPayment')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@php
    $title = 'Payment '.$payment->reference;
    // What was refunded and what can still be, as the read says it, under the Refunds card's title.
    $stillRefundable = $payment->refundable ?? $left;
    $refundedLine = 'Refunded: '.(MoneyWords::isNothing($payment->refunded) ? 'none' : MoneyWords::money($payment->refunded)).'. Can still be refunded: '.(MoneyWords::isNothing($stillRefundable) ? 'none' : MoneyWords::money($stillRefundable)).'.';
@endphp
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$title" :steps="$steps" part="paymentHead" :tone="$payment->awaitingDecision ? 'warning' : 'neutral'"
                   :sections="['paymentSummary' => 'Payment', 'paymentRefunds' => 'Refunds']">
        <x-slot:line>
            @if ($payment->awaitingDecision)
                <x-status tone="warning" data-testid="paymentStatus">Waiting for a decision</x-status>
            @endif
            @if ($payment->dispute !== null)
                <x-status tone="danger" data-testid="paymentDisputed">Disputed</x-status>
            @endif
            @if ($payment->voidedAt !== null)
                <x-status data-testid="paymentVoided">Voided</x-status>
            @endif
            <span class="text-secondary" data-testid="paymentLine">{{ MoneyWords::money($payment->amount) }} from {{ $payment->payer->name }}, received {{ MembershipWords::day($payment->receivedOn) }}.</span>
        </x-slot:line>
        <x-slot:facts>
            <span data-testid="paymentMethod">{{ MoneyWords::method($payment->method) }}</span>
            @if ($payment->providerReference !== null)
                <span data-testid="paymentReference">Reference {{ $payment->providerReference }}</span>
            @endif
        </x-slot:facts>
        @if ($left->amount > 0 || $payment->awaitingDecision)
            <x-slot:actions>
                @if ($refundable)
                    <x-dropdown.item :href="route('admin.payments.refund', ['paymentId' => $payment->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\Money\Payments\ShowPayment::HEAD" testid="refund" operation="orderRefund">Refund</x-dropdown.item>
                @endif
                @if (! $payment->awaitingDecision)
                    <x-dropdown.item :href="route('admin.payments.externalRefund', ['paymentId' => $payment->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\Money\Payments\ShowPayment::HEAD" testid="recordExternalRefund" operation="recordExternalRefund">Record a refund made outside</x-dropdown.item>
                @else
                    <x-permitted-action item operation="releasePaymentCredit" label="Keep it as credit" testid="releaseForm">
                        <x-confirm-action item id="releaseCredit" testid="releaseForm" label="Keep it as credit" tone="primary"
                                          :title="'Keep '.MoneyWords::money($payment->leftAsCredit).' as credit for '.$payment->payer->name.'?'" confirm="Keep it as credit"
                                          :action="route('admin.payments.release', ['paymentId' => $payment->id, ...$kept])" :opens="$faults->form === ShowPayment::RELEASE_FORM"
                                          :target="\App\Http\Controllers\Admin\Money\Payments\ShowPayment::ACTS"
                                          :etag="\App\Support\Admin\RecordTags::forForm(request(), ShowPayment::RELEASE_FORM, $payment->etag)">
                            <x-slot:fields><input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $releaseKey }}">@foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                            @include('admin.shared.formRefusal', ['form' => ShowPayment::RELEASE_FORM])
                            <p class="text-secondary">The next invoice {{ $payment->payer->name }} owes spends it, and nothing is refunded to the card. You may be asked to confirm it is you.</p>
                            <x-field :form="ShowPayment::RELEASE_FORM" :faults="$faults" field="reason" label="Reason" type="textarea" value="" required />
                        </x-confirm-action>
                    </x-permitted-action>
                @endif
            </x-slot:actions>
        @endif
    </x-record-head>

    <div class="mh-record">
        <div id="paymentActs" data-mh-part>
            @unless ($payment->awaitingDecision)
                @include('admin.shared.formRefusal', ['form' => ShowPayment::RELEASE_FORM, 'asNotice' => true])
            @endunless
            @if ($disputes !== [])
                <x-alert tone="warning" data-testid="disputed">
                    <p>This payment was disputed with the payer's bank, so it is not refunded here. The bank decides where the money goes.</p>
                    <div class="btn-list">
                        @foreach ($disputes as $disputeId)
                            <x-button small :href="route('admin.disputes.show', ['disputeId' => $disputeId])" testid="disputeLink">The dispute</x-button>
                        @endforeach
                    </div>
                </x-alert>
            @endif
            @if ($payment->awaitingDecision)
                <x-alert tone="warning" data-testid="awaitingDecision">
                    <h2 class="h3">Waiting for your decision</h2>
                    <p @class(['mb-0' => $payment->purchase === null])>{{ MoneyWords::money($payment->leftAsCredit) }} of this payment could not be applied to anything. It can be neither spent nor paid out until you decide: refund it to where it came from, or keep it as credit {{ $payment->payer->name }} can spend. Both are in More.</p>
                    @if ($payment->purchase !== null)
                        <p class="mb-0" data-testid="purchaseNotGiven">
                            It paid for {{ lcfirst(MoneyWords::purchaseType($payment->purchase->type)) }}: {{ $payment->purchase->subject->name }}.
                            {{ $payment->purchase->unfulfilledReason !== null ? 'It was not given: '.$payment->purchase->unfulfilledReason : 'Status: '.lcfirst(MoneyWords::purchaseState($payment->purchase->state)).'.' }}
                        </p>
                    @endif
                </x-alert>
            @endif
        </div>

        <div id="paymentFacts" data-mh-part>
            <x-record-section id="paymentSummary" title="Payment" testid="sectionPayment">
                <x-card title="Details" id="paymentDetailsTitle" testid="paymentDetails" :level="3">
                    <dl @class(['mb-0' => $posting === null])>
                        <dt>Payer</dt><dd><x-person-link :person="$payment->payer" plain data-testid="payer" /></dd>
                        @if ($payment->payerLegalName !== null && $payment->payerLegalName !== $payment->payer->name)
                            <dt>Billed to</dt><dd data-testid="billedTo">{{ $payment->payerLegalName }}</dd>
                        @endif
                        <dt>Left as credit</dt><dd data-testid="leftAsCredit">{{ MoneyWords::isNothing($payment->leftAsCredit) ? 'None' : MoneyWords::money($payment->leftAsCredit) }}</dd>
                        @if ($payment->dispute !== null)
                            <dt>Dispute</dt><dd><a href="{{ route('admin.disputes.show', ['disputeId' => $payment->dispute->id]) }}" data-testid="disputeOfCharge">{{ MoneyWords::disputeState($payment->dispute->state) }}</a></dd>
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
                        @if ($payment->voidedAt !== null)
                            <dt>Voided</dt><dd data-testid="paymentVoidReason">{{ $payment->voidReason }}</dd>
                        @endif
                        @if ($payment->note !== null)
                            <dt>Note</dt><dd data-testid="note">{{ $payment->note }}</dd>
                        @endif
                    </dl>
                    <div id="paymentPosting" data-mh-part><x-feature::accounting.posting-line :posting="$posting" target="paymentPosting" :books="$booksName" /></div>
                </x-card>
                <x-card title="What it paid" id="paidTitle" flush testid="paidLines" :level="3">
                    @if ($paidLines === [])
                        <x-empty testid="paidNothing">It paid no line of any invoice. What it brought is kept as credit.</x-empty>
                    @else
                        <x-table label="What it paid" :headings="['Invoice', 'Line', 'Paid', 'Tax']">
                            @foreach ($paidLines as $paid)
                                <tr data-testid="paidLine">
                                    <td><a href="{{ route('admin.invoices.show', ['invoiceId' => $paid->invoiceId]) }}">{{ $paid->invoiceReference }}</a></td>
                                    <td>{{ $paid->words }}</td>
                                    <td data-testid="paidAmount">{{ MoneyWords::money($paid->amount) }}</td>
                                    <td>
                                        @forelse ($paid->taxes as $tax)
                                            <div>{{ $tax->name }} {{ MoneyWords::money($tax->amount) }}</div>
                                        @empty
                                            None
                                        @endforelse
                                    </td>
                                </tr>
                            @endforeach
                        </x-table>
                    @endif
                </x-card>
            </x-record-section>

            <x-record-section id="paymentRefunds" title="Refunds" testid="sectionRefunds">
                @if ($asksProviderReference)
                    <x-card title="Refund from here" id="providerReferenceTitle" testid="providerReference" :level="3">
                        @if ($payment->providerReference !== null)
                            <p data-testid="providerReferenceMatched">Charge ID {{ $payment->providerReference }}. It matches this payment.</p>
                        @else
                            <p data-testid="providerReferenceAsked">This payment was charged before this system. To refund it from here, copy the charge's ID from the payment company's dashboard.</p>
                        @endif
                        @if ($payment->providerReference === null || $refunds === [])
                            <x-button :variant="$payment->providerReference === null ? 'primary' : 'secondary'" :href="route('admin.payments.providerReferenceForm', ['paymentId' => $payment->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\Money\Payments\ShowPayment::ACTS" testid="providerReferenceCheck" operation="setPaymentProviderReference">{{ $payment->providerReference === null ? 'Check a charge' : 'Check another charge' }}</x-button>
                        @endif
                    </x-card>
                @endif
                @if ($openRefundOrders !== [])
                    <x-card title="Refunds waiting" id="refundsWaitingTitle" flush testid="refundsWaiting" :level="3">
                        <x-table label="Refunds waiting" :headings="['Ordered', 'Amount', 'Status']">
                            @foreach ($openRefundOrders as $order)
                                <tr data-testid="refundWaitingRow">
                                    <td><a href="{{ route('admin.refundOrders.show', ['refundOrderId' => $order->id]) }}" data-testid="refundOrderLink"><x-moment :at="$order->orderedAt" /></a></td>
                                    <td data-testid="refundWaitingAmount">{{ MoneyWords::money($order->amount) }}</td>
                                    <td><x-status tone="warning">{{ MoneyWords::refundState($order->state) }}</x-status></td>
                                </tr>
                            @endforeach
                        </x-table>
                    </x-card>
                @endif
                <x-card title="Refunds" id="refundsTitle" part="paymentRefundList" flush testid="refunds" :level="3" :subtitle="$refundedLine">
                    @if ($refunds === [])
                        <x-empty testid="noRefunds">None of it has been refunded.</x-empty>
                    @else
                        <x-table label="Refunds" :headings="['Recorded', 'Amount', 'Reason', 'Refunded on', 'Dispute', ...($refundPostings !== [] ? ['Books'] : [])]">
                            @foreach ($refunds as $refund)
                                <tr data-testid="refundRow">
                                    <td><x-moment :at="$refund->createdAt" /></td>
                                    <td data-testid="refundAmount">
                                        {{ MoneyWords::money($refund->amount) }}
                                        @if (! MoneyWords::isNothing($refund->unappliedAmount))
                                            <div class="text-secondary small" data-testid="unapplied">{{ MoneyWords::money($refund->unappliedAmount) }} of it paid for nothing here</div>
                                        @endif
                                    </td>
                                    <td>{{ $refund->reason }}</td>
                                    <td>{{ MembershipWords::day($refund->givenBackOn, 'Through the payment company') }}</td>
                                    <td>
                                        @if ($refund->disputeId !== null)
                                            <a href="{{ route('admin.disputes.show', ['disputeId' => $refund->disputeId]) }}">The dispute</a>
                                        @else
                                            None
                                        @endif
                                    </td>
                                    @if ($refundPostings !== [])
                                        <td>
                                            @if (($refundPostings[$refund->id] ?? null) !== null)
                                                <x-feature::accounting.posting-line :posting="$refundPostings[$refund->id]" target="paymentRefundList" :books="$booksName" />
                                            @else
                                                None
                                            @endif
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </x-table>
                    @endif
                </x-card>
            </x-record-section>
        </div>
    </div>
</x-layouts.admin>
