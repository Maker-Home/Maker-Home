{{--
    One payment (App\Http\Controllers\Admin\Money\Payments\ShowPayment, PAY-5, PAY-10, PAY-11, PAY-24,
    W-15, W-123). The header names it by its reference and leads back to the payments. While something is
    left to give back ($left), its actions are Refund (a payment made through the payment company, with no
    dispute that stops it, $refundable) and Record a refund made outside, each opening its form in a modal,
    and each drawn disabled for a person who may not make the call it makes. $disputes are the disputes that stop a refund: then the page says why no
    refund is offered and leads to each. A payment that waits for the treasurer's decision says so first
    and offers its two ways out: Refund, of its credit, and Keep it as credit, drawn disabled for a person who
    may not keep it as credit, an "are you sure" box that names the amount and the person and carries $releaseKey. The summary stands beside the
    receipt, each line it paid on its invoice, and its refunds, each with the dispute it answers and what
    of it nothing could take, and the purchase it paid for, where it paid one: what it bought, where that
    stands and, for one not given, why. The summary says Billed to with the legal name the payment keeps,
    where the answer gives it (MEM-13), and leads to the charge that took it and names the
    dispute of that charge, where the read gives one; Refunds waiting lists each refund ordered and not
    yet settled, each leading to its own page. $left is what is left to give back. A payment the import
    brought ($asksCompanyReference) asks for its charge's id at the payment company until one is given and
    matched, its field and Check this charge drawn disabled for a person who may not refund, then says so and offers to change it while nothing is refunded; a refusal of the id is the
    server's sentence, with the way to refund it at the company and record that here.

    Every press acts in place (public/assets/parts.js). The page's parts, each drawn always: the head with
    its actions (#paymentHead), what waits on the payment (#paymentActs: the disputes, the decision and the
    charge's id) and the summary with what it paid and its refunds (#paymentFacts). A press names them all,
    the part it is made in first: Keep it as credit, Check this charge and the modals opened from
    #paymentActs by ShowPayment::ACTS, the head's modals by ShowPayment::HEAD. Keep it as credit keeps its
    "are you sure"; a press the API asks a reauthentication of loads the page with the dialog that
    confirms it is you, as before. The refund's save leads on to the refund's own page.
--}}
@use('App\Http\Controllers\Admin\Money\Payments\ShowPayment')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
<x-layouts.admin :title="'Payment '.$payment->reference">
    <div id="paymentHead" data-mh-part>
        <x-page-header :title="'Payment '.$payment->reference" :back="route('admin.payments.index')" back-label="Payments">
            {{ MoneyWords::money($payment->amount) }} from {{ $payment->payer->name }}, received {{ MembershipWords::day($payment->receivedOn) }}.
            @if (! $payment->awaitingDecision && $left->amount > 0)
                <x-slot:actions>
                    <div class="btn-list">
                        @if ($refundable)
                            <x-permitted-action operation="orderRefund" label="Refund" testid="refund">
                                <a class="btn btn-primary" href="{{ route('admin.payments.refund', ['paymentId' => $payment->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Money\Payments\ShowPayment::HEAD }}" data-testid="refund">Refund</a>
                            </x-permitted-action>
                        @endif
                        <x-permitted-action operation="recordOutsideRefund" label="Record a refund made outside" testid="recordOutsideRefund">
                            <a class="btn btn-outline-primary" href="{{ route('admin.payments.outsideRefund', ['paymentId' => $payment->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Money\Payments\ShowPayment::HEAD }}" data-testid="recordOutsideRefund">Record a refund made outside</a>
                        </x-permitted-action>
                    </div>
                </x-slot:actions>
            @endif
        </x-page-header>
    </div>
    @include('admin.shared.done')
    <div id="paymentActs" data-mh-part>
        @if ($disputes !== [])
            <div class="alert alert-warning" role="status" data-testid="disputed">
                <p>This payment was disputed with the payer's bank, so it is not refunded here. The bank decides where the money goes.</p>
                <div class="btn-list">
                    @foreach ($disputes as $disputeId)
                        <a class="btn btn-outline-secondary btn-sm" href="{{ route('admin.disputes.show', ['disputeId' => $disputeId]) }}" data-testid="disputeLink">The dispute</a>
                    @endforeach
                </div>
            </div>
        @endif
        @if ($payment->awaitingDecision)
            <div class="alert alert-warning" role="status" data-testid="awaitingDecision">
                <h2 class="h3">Waiting for your decision</h2>
                <p>{{ MoneyWords::money($payment->leftAsCredit) }} of this payment could not be applied to anything. It can be neither spent nor paid out until you decide: refund it to where it came from, or keep it as credit {{ $payment->payer->name }} can spend.</p>
                @if ($payment->purchase !== null)
                    <p data-testid="purchaseNotGiven">
                        It paid for {{ lcfirst(MoneyWords::purchaseType($payment->purchase->type)) }}: {{ $payment->purchase->subject->name }}.
                        {{ $payment->purchase->unfulfilledReason !== null ? 'It was not given: '.$payment->purchase->unfulfilledReason : 'Status: '.lcfirst(MoneyWords::purchaseState($payment->purchase->state)).'.' }}
                    </p>
                @endif
                @include('admin.shared.formRefusal', ['form' => ShowPayment::RELEASE_FORM])
                <div class="d-flex flex-wrap gap-2">
                    @if ($refundable)
                        <x-permitted-action operation="orderRefund" label="Refund it" testid="refundCredit">
                            <a class="btn btn-primary" href="{{ route('admin.payments.refund', ['paymentId' => $payment->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Money\Payments\ShowPayment::ACTS }}" data-testid="refundCredit">Refund it</a>
                        </x-permitted-action>
                    @endif
                    <x-permitted-action operation="releasePaymentCredit" label="Keep it as credit" testid="releaseForm">
                        <x-confirm-action id="releaseCredit" testid="releaseForm" label="Keep it as credit" tone="primary"
                                          :title="'Keep '.MoneyWords::money($payment->leftAsCredit).' as credit for '.$payment->payer->name.'?'" confirm="Keep it as credit"
                                          :action="route('admin.payments.release', ['paymentId' => $payment->id])" :open="$faults->refusalFor(ShowPayment::RELEASE_FORM) !== null"
                                          :target="\App\Http\Controllers\Admin\Money\Payments\ShowPayment::ACTS"
                                          :etag="\App\Support\Admin\RecordTags::forForm(request(), ShowPayment::RELEASE_FORM, $payment->etag)">
                            <x-slot:fields><input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $releaseKey }}"></x-slot:fields>
                            <p class="text-secondary">The next invoice {{ $payment->payer->name }} owes spends it, and nothing is refunded to the card. You may be asked to confirm it is you.</p>
                            @include('admin.shared.field', ['form' => ShowPayment::RELEASE_FORM, 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason', 'type' => 'textarea', 'required' => true, 'value' => ''])
                        </x-confirm-action>
                    </x-permitted-action>
                </div>
            </div>
        @endif
        @if ($asksCompanyReference)
            <x-card title="Refund from here" id="companyReferenceTitle" testid="companyReference">
                @php($refusedId = $faults->refusalFor(ShowPayment::COMPANY_REFERENCE_FORM))
                @if ($payment->companyReference !== null)
                    <p data-testid="companyReferenceMatched">Charge ID {{ $payment->companyReference }}. It matches this payment.</p>
                @else
                    <p data-testid="companyReferenceAsked">This payment was charged before this system. To refund it from here, copy the charge's ID from the payment company's dashboard.</p>
                @endif
                @include('admin.shared.formRefusal', ['form' => ShowPayment::COMPANY_REFERENCE_FORM])
                @if ($refusedId !== null)
                    <p data-testid="companyReferenceOutside">You can also refund it on the payment company's dashboard and <a href="{{ route('admin.payments.outsideRefund', ['paymentId' => $payment->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Money\Payments\ShowPayment::ACTS }}">record it here</a>.</p>
                @endif
                @if ($payment->companyReference === null || $payment->refunds === [])
                    <details @if ($payment->companyReference === null || $refusedId !== null) open @endif>
                        @if ($payment->companyReference !== null)
                            <summary data-testid="companyReferenceChange">Edit</summary>
                        @endif
                        <form method="post" action="{{ route('admin.payments.companyReference', ['paymentId' => $payment->id]) }}" data-testid="companyReferenceForm" data-mh-target="{{ \App\Http\Controllers\Admin\Money\Payments\ShowPayment::ACTS }}">
                            @csrf
                            <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), ShowPayment::COMPANY_REFERENCE_FORM, $payment->etag)" />
                            @include('admin.shared.field', ['form' => ShowPayment::COMPANY_REFERENCE_FORM, 'field' => 'companyReference', 'name' => 'companyReference', 'label' => 'Charge ID', 'required' => true, 'value' => '', 'noPermission' => ! $maySetCompanyReference])
                            <p class="text-secondary">You may be asked to confirm it is you.</p>
                            <x-permitted-action operation="setPaymentCompanyReference" label="Check this charge" testid="companyReferenceCheck">
                                <button type="submit" class="btn btn-primary" data-testid="companyReferenceCheck">Check this charge</button>
                            </x-permitted-action>
                        </form>
                    </details>
                @endif
            </x-card>
        @endif
    </div>
    <div id="paymentFacts" data-mh-part>
        <x-split>
            <x-slot:side>
                <x-card title="Summary" id="summaryTitle" testid="summary">
                    <dl class="mb-0">
                        <dt>Amount</dt><dd data-testid="amount">{{ MoneyWords::money($payment->amount) }}</dd>
                        <dt>Paid by</dt><dd><a href="{{ route('admin.people.show', ['personId' => $payment->payer->id]) }}" data-testid="payer">{{ $payment->payer->name }}</a></dd>
                        @if ($payment->payerLegalName !== null)
                            <dt>Billed to</dt><dd data-testid="billedTo">{{ $payment->payerLegalName }}</dd>
                        @endif
                        <dt>Received</dt><dd>{{ MembershipWords::day($payment->receivedOn) }}</dd>
                        <dt>Method</dt><dd data-testid="method">{{ MoneyWords::method($payment->method) }}</dd>
                        @if ($payment->chargeId !== null)
                            <dt>Charge</dt><dd><a href="{{ route('admin.charges.show', ['chargeId' => $payment->chargeId]) }}" data-testid="chargeLink">The charge</a></dd>
                        @endif
                        @if ($payment->dispute !== null)
                            <dt>Dispute</dt><dd><a href="{{ route('admin.disputes.show', ['disputeId' => $payment->dispute->id]) }}" data-testid="disputeOfCharge">The dispute</a> <span class="{{ MoneyWords::disputeBadge($payment->dispute->state) }}" data-testid="disputeState">{{ MoneyWords::disputeState($payment->dispute->state) }}</span></dd>
                        @endif
                        <dt>Refunded</dt><dd data-testid="refunded">{{ MoneyWords::money($payment->refunded) }}</dd>
                        <dt>Left to refund</dt><dd data-testid="left">{{ MoneyWords::money($left) }}</dd>
                        <dt>Kept as credit</dt><dd @class(['mb-0' => $payment->note === null && ! $payment->broughtByImport && $payment->recordedByPersonId === null]) data-testid="credit">{{ MoneyWords::money($payment->leftAsCredit) }}</dd>
                        @if ($payment->recordedByPersonId !== null)
                            <dt>Recorded manually</dt><dd><a href="{{ route('admin.people.show', ['personId' => $payment->recordedByPersonId]) }}">Who recorded it</a></dd>
                        @endif
                        @if ($payment->purchase !== null)
                            <dt>Paid for</dt><dd data-testid="purchase">{{ MoneyWords::purchaseType($payment->purchase->type) }}: {{ $payment->purchase->subject->name }}<div class="text-secondary small">{{ MoneyWords::purchaseState($payment->purchase->state) }}</div></dd>
                        @endif
                        @if ($payment->broughtByImport)
                            <dt>Where it came from</dt><dd>Imported</dd>
                        @endif
                        @if ($payment->note !== null)
                            <dt>Note</dt><dd class="mb-0" data-testid="note">{{ $payment->note }}</dd>
                        @endif
                    </dl>
                </x-card>
            </x-slot:side>
            <x-card title="What it paid" id="paidTitle" flush testid="paidLines">
                @if ($payment->paidLines === [])
                    <x-empty testid="paidNothing">It paid no line of any invoice. What it brought is kept as credit.</x-empty>
                @else
                    <x-table label="What it paid" :headings="['Invoice', 'Line', 'Paid', 'Tax']">
                        @foreach ($payment->paidLines as $paid)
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
            @if ($payment->openRefundOrders !== null && $payment->openRefundOrders !== [])
                <x-card title="Refunds waiting" id="refundsWaitingTitle" flush testid="refundsWaiting">
                    <x-table label="Refunds waiting" :headings="['Ordered', 'Amount', 'Status']">
                        @foreach ($payment->openRefundOrders as $order)
                            <tr data-testid="refundWaitingRow">
                                <td><a href="{{ route('admin.refundOrders.show', ['refundOrderId' => $order->id]) }}" data-testid="refundOrderLink"><x-moment :at="$order->orderedAt" /></a></td>
                                <td data-testid="refundWaitingAmount">{{ MoneyWords::money($order->amount) }}</td>
                                <td><span class="badge bg-warning-lt">{{ MoneyWords::refundState($order->state) }}</span></td>
                            </tr>
                        @endforeach
                    </x-table>
                </x-card>
            @endif
            <x-card title="Refunds" id="refundsTitle" flush testid="refunds">
                @if ($payment->refunds === [])
                    <x-empty testid="noRefunds">None of it has been refunded.</x-empty>
                @else
                    <x-table label="Refunds" :headings="['Recorded', 'Amount', 'Reason', 'Refunded on', 'Dispute']">
                        @foreach ($payment->refunds as $refund)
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
                            </tr>
                        @endforeach
                    </x-table>
                @endif
            </x-card>
        </x-split>
    </div>
</x-layouts.admin>
