{{--
    One order to give money back (App\Http\Controllers\Admin\Money\Payments\ShowRefundOrder, PAY-10,
    PAY-16, SEC-59, W-15 step 2, ADM-1), a record's page with no field of its own, under its head
    (<x-record-head>, the part #refundHead), which stays in view: the way back and stepping ($steps), the
    amount and the person it goes back to, and in the head's line where it stands, in its tone. It has no
    Save. More holds its acts, each drawn disabled for a person who may not make the call it makes: while it
    waits for its confirmation, Confirm the refund, an "are you sure" box whose title and button carry the
    amount and the person, with $confirmKey and the order's tag, which holds its refusal and opens again
    where it comes back refused; until then nothing moves. A refund stuck at
    the payment company, or one a later report contradicts ($needsSettling), offers Settle manually, its
    form in a modal. $order is as read, $payment the payment it gives back of, and $lineWords each line's
    words and invoice, by the line's id.

    Under the head, in the part #refundActs: what a later report of the payment company says; while it waits
    for its confirmation, that nothing has gone back yet, and a refusal of Confirm the refund as a notice
    where the order no longer waits, so its box is not drawn; once
    confirmed, where the refund stands, why it failed where it did, or that it is stuck, with Check again, which
    reads the page as it was opened ($kept) again and redraws every part in place. Then the part #refundFacts holds the page's one section,
    Refund, so the head draws no links: the summary beside the lines refunded.

    Every press acts in place (public/assets/parts.js) and redraws every part, the part it is made in first:
    Confirm the refund by ShowRefundOrder::ACTS, Settle manually by ShowRefundOrder::HEAD. A press the API
    asks a reauthentication of loads the page with the dialog that confirms it is you, as before. Opened
    from the treasurer's queue, Back alone goes back to the queue, and Confirm the refund goes back there too.
--}}
@use('App\ApiClient\PaymentReportsRefundState')
@use('App\Http\Controllers\Admin\Money\Payments\ShowRefundOrder')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@php
    $amount = MoneyWords::money($order->amount);
    $waiting = $order->state === PaymentReportsRefundState::AwaitingConfirmation;
    $title = 'Refund of '.$amount.' to '.$order->payer->name;
    $tone = MoneyWords::refundTone($order->state);
@endphp
<x-layouts.admin :title="'Refund of '.$amount">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$title" :steps="$steps" part="refundHead" :tone="$tone">
        <x-slot:line>
            <x-status :tone="$tone" data-testid="refundState">{{ MoneyWords::refundState($order->state) }}</x-status>
        </x-slot:line>
        @if ($waiting || $needsSettling)
            <x-slot:actions>
                @if ($waiting)
                    <x-permitted-action item operation="confirmRefundOrder" label="Confirm the refund" testid="confirmRefund">
                        <x-confirm-action item id="confirmRefund" testid="confirmRefund" label="Confirm the refund" tone="primary"
                                          :title="'Refund '.$amount.' to '.$order->payer->name.'?'" :confirm="'Refund '.$amount"
                                          :action="route('admin.refundOrders.confirm', ['refundOrderId' => $order->id, ...$kept])" :opens="$faults->form === ShowRefundOrder::CONFIRM_FORM"
                                          :target="\App\Http\Controllers\Admin\Money\Payments\ShowRefundOrder::ACTS"
                                          :etag="\App\Support\Admin\RecordTags::forForm(request(), ShowRefundOrder::CONFIRM_FORM, $order->etag)">
                            <x-slot:fields><input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $confirmKey }}">@foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                            @include('admin.shared.formRefusal', ['form' => ShowRefundOrder::CONFIRM_FORM])
                            <p class="text-secondary">The payment company sends the money back to the card the payment came from. It cannot be undone here.</p>
                        </x-confirm-action>
                    </x-permitted-action>
                @endif
                @if ($needsSettling)
                    <x-dropdown.item :href="route('admin.refundOrders.settle', ['refundOrderId' => $order->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\Money\Payments\ShowRefundOrder::HEAD" testid="settleRefund" operation="settleRefundByHand">Settle manually</x-dropdown.item>
                @endif
            </x-slot:actions>
        @endif
    </x-record-head>

    <div class="mh-record">
        <div id="refundActs" data-mh-part>
            @if ($order->reportedOutcome !== null)
                <x-alert tone="danger" data-testid="reportedOutcome">
                    {{ MoneyWords::reported($order->reportedOutcome, true) }} Look at the payment company's own records, then settle it manually.
                </x-alert>
            @endif
            @unless ($waiting)
                @include('admin.shared.formRefusal', ['form' => ShowRefundOrder::CONFIRM_FORM, 'asNotice' => true])
            @endunless
            @if ($waiting)
                <x-alert tone="info" data-testid="confirmation">
                    <h2 class="h3">Nothing has gone back yet</h2>
                    <p class="mb-0">Confirm it in More to refund {{ $amount }} to {{ $order->payer->name }}, through the payment company that charged the payment. You may be asked to confirm it is you.</p>
                </x-alert>
            @elseif ($order->state === PaymentReportsRefundState::Lapsed)
                <x-alert tone="warning" data-testid="lapsed">
                    This refund was never confirmed and is now too old to confirm. Nothing was refunded. Order it again from <a href="{{ route('admin.payments.show', ['paymentId' => $order->paymentId]) }}">the payment</a>.
                </x-alert>
            @elseif ($order->state === PaymentReportsRefundState::Failed && $order->failureReason !== null)
                <x-alert tone="danger" role="status" data-testid="failure">Nothing was refunded. {{ MoneyWords::failure($order->failureReason) }}</x-alert>
            @elseif (MoneyWords::refundSent($order->state) || $order->state === PaymentReportsRefundState::Ordered)
                <x-alert tone="info" data-testid="underWay">
                    The payment company is giving the money back. <a href="{{ route('admin.refundOrders.show', ['refundOrderId' => $order->id, ...$kept]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Money\Payments\ShowRefundOrder::HEAD }}">Check again</a>
                    @if ($order->stuck)
                        <div class="mt-1" data-testid="stuck">It has waited longer than it should. Look at the payment company's own records, then settle it manually.</div>
                    @endif
                </x-alert>
            @endif
        </div>

        <div id="refundFacts" data-mh-part>
            <x-record-section id="refundSection" title="Refund" testid="sectionRefund">
                <x-card title="Lines refunded" id="linesTitle" flush testid="refundLines" :level="3">
                    @if ($order->lines === [])
                        <x-empty testid="ofCredit">All of it is the credit the payment left. It paid no line.</x-empty>
                    @else
                        <x-table label="Lines refunded" :headings="['Line', 'Amount']">
                            @foreach ($order->lines as $line)
                                <tr data-testid="refundLine">
                                    <td>{{ $lineWords[$line->lineId] ?? 'A line the payment paid' }}</td>
                                    <td>{{ MoneyWords::money($line->amount) }}</td>
                                </tr>
                            @endforeach
                        </x-table>
                    @endif
                </x-card>
                <x-slot:side>
                    <x-card title="Summary" id="summaryTitle" testid="summary" :level="3">
                        <dl class="mb-0">
                            <dt>Amount</dt><dd data-testid="amount">{{ $amount }}</dd>
                            <dt>Goes back to</dt><dd><x-person-link :id="$order->payer->id" :name="$order->payer->name" data-testid="payer" /></dd>
                            @if (! MoneyWords::isNothing($order->creditAmount))
                                <dt>Of the payment's credit</dt><dd data-testid="creditAmount">{{ MoneyWords::money($order->creditAmount) }}</dd>
                            @endif
                            <dt>Paid-through day</dt><dd data-testid="movesBack">{{ $order->movesPaidThroughBack ? 'Moves back once the money has gone back' : 'Stays where it is' }}</dd>
                            <dt>Ordered</dt><dd><x-moment :at="$order->orderedAt" /></dd>
                            <dt>Confirmed</dt><dd>@if ($order->confirmedAt !== null)<x-moment :at="$order->confirmedAt" />@else Not yet @endif</dd>
                            @if ($order->givenBackOn !== null)
                                <dt>Went back on</dt><dd data-testid="givenBackOn">{{ MembershipWords::day($order->givenBackOn) }}</dd>
                            @endif
                            <dt>Payment</dt><dd><a href="{{ route('admin.payments.show', ['paymentId' => $order->paymentId]) }}" data-testid="paymentLink">Payment {{ $payment->reference }}</a></dd>
                            <dt>Reason</dt><dd class="mb-0" data-testid="reason">{{ $order->reason }}</dd>
                        </dl>
                    </x-card>
                </x-slot:side>
            </x-record-section>
        </div>
    </div>
</x-layouts.admin>
