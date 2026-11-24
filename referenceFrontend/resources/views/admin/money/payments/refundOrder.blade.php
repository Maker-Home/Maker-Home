{{--
    One order to give money back (App\Http\Controllers\Admin\Money\Payments\ShowRefundOrder, PAY-10,
    PAY-16, SEC-59, W-15 step 2): $order as read, $payment the payment it gives back of, and $lineWords
    each line's words and invoice, by the line's id. While it waits for its confirmation the page names
    the amount and the person and offers Confirm the refund, an "are you sure" box whose title
    and button carry the amount and the person, with $confirmKey; until then nothing moves. Once
    confirmed it says where the refund stands, and why it failed where it did. A refund stuck at the
    payment company says so, and it, or one a later report contradicts, offers Settle by hand ($needsSettling), its form in a modal.
    Each is drawn disabled for a person who may not make the call it makes. Opened from the treasurer's
    queue ($fromQueue), it goes back to the queue, and Confirm the refund goes back there too.

    Every press acts in place (public/assets/parts.js). The page's parts, each drawn always: the head
    (#refundHead), where the refund stands (#refundActs) and the summary with its lines (#refundFacts). A
    press names them all, the part it is made in first: Confirm the refund by ShowRefundOrder::ACTS, Settle
    manually by ShowRefundOrder::HEAD. Confirm the refund keeps its "are you sure", and a press the API asks
    a reauthentication of loads the page with the dialog that confirms it is you, as before.
--}}
@use('App\ApiClient\PaymentReportsRefundState')
@use('App\ApiClient\QueueKey')
@use('App\Http\Controllers\Admin\Money\Payments\ShowRefundOrder')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@use('App\Support\Admin\QueueWords')
@php
    $amount = MoneyWords::money($order->amount);
    $waiting = $order->state === PaymentReportsRefundState::AwaitingConfirmation;
@endphp
<x-layouts.admin :title="'Refund of '.$amount">
    <div id="refundHead" data-mh-part>
        <x-page-header :title="'Refund of '.$amount.' to '.$order->payer->name" :back="$fromQueue ? route('admin.queues.show', ['queueKey' => QueueKey::PaymentsWithNoMember->value]) : route('admin.payments.show', ['paymentId' => $order->paymentId])" :back-label="$fromQueue ? QueueWords::title(QueueKey::PaymentsWithNoMember, 2) : 'Payment '.$payment->reference">
            <span @class(['badge', 'bg-warning-lt' => $waiting, 'bg-success-lt' => $order->state === PaymentReportsRefundState::Succeeded, 'bg-danger-lt' => $order->state === PaymentReportsRefundState::Failed, 'bg-secondary-lt' => ! $waiting && $order->state !== PaymentReportsRefundState::Succeeded && $order->state !== PaymentReportsRefundState::Failed]) data-testid="refundState">{{ MoneyWords::refundState($order->state) }}</span>
            @if ($needsSettling)
                <x-slot:actions>
                    <x-permitted-action operation="settleRefundByHand" label="Settle manually" testid="settleRefund">
                        <a class="btn btn-outline-primary" href="{{ route('admin.refundOrders.settle', ['refundOrderId' => $order->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Money\Payments\ShowRefundOrder::HEAD }}" data-testid="settleRefund">Settle manually</a>
                    </x-permitted-action>
                </x-slot:actions>
            @endif
        </x-page-header>
    </div>
    @include('admin.shared.done')
    <div id="refundActs" data-mh-part>
        @if ($order->reportedOutcome !== null)
            <div class="alert alert-danger" role="alert" data-testid="reportedOutcome">
                {{ MoneyWords::reported($order->reportedOutcome, true) }} Look at the payment company's own records, then settle it manually.
            </div>
        @endif
        @if ($waiting)
            <div class="alert alert-info" role="status" data-testid="confirmation">
                <h2 class="h3">Nothing has gone back yet</h2>
                <p>Confirm it to refund {{ $amount }} to {{ $order->payer->name }}, through the payment company that charged the payment. You may be asked to confirm it is you.</p>
                @include('admin.shared.formRefusal', ['form' => ShowRefundOrder::CONFIRM_FORM])
                <x-permitted-action operation="confirmRefundOrder" label="Confirm the refund" testid="confirmRefund">
                    <x-confirm-action id="confirmRefund" testid="confirmRefund" label="Confirm the refund" tone="primary"
                                      :title="'Refund '.$amount.' to '.$order->payer->name.'?'" :confirm="'Refund '.$amount"
                                      :action="route('admin.refundOrders.confirm', ['refundOrderId' => $order->id])" :open="$faults->refusalFor(ShowRefundOrder::CONFIRM_FORM) !== null"
                                      :target="\App\Http\Controllers\Admin\Money\Payments\ShowRefundOrder::ACTS"
                                      :etag="\App\Support\Admin\RecordTags::forForm(request(), ShowRefundOrder::CONFIRM_FORM, $order->etag)">
                        <x-slot:fields><input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $confirmKey }}"></x-slot:fields>
                        <p class="text-secondary">The payment company sends the money back to the card the payment came from. It cannot be undone here.</p>
                    </x-confirm-action>
                </x-permitted-action>
            </div>
        @elseif ($order->state === PaymentReportsRefundState::Lapsed)
            <div class="alert alert-warning" role="status" data-testid="lapsed">
                This refund was never confirmed and is now too old to confirm. Nothing was refunded. Order it again from <a href="{{ route('admin.payments.show', ['paymentId' => $order->paymentId]) }}">the payment</a>.
            </div>
        @elseif ($order->state === PaymentReportsRefundState::Failed && $order->failureReason !== null)
            <div class="alert alert-danger" role="status" data-testid="failure">Nothing was refunded. {{ MoneyWords::failure($order->failureReason) }}</div>
        @elseif (MoneyWords::refundSent($order->state) || $order->state === PaymentReportsRefundState::Ordered)
            <div class="alert alert-info" role="status" data-testid="underWay">
                The payment company is giving the money back. <a href="{{ route('admin.refundOrders.show', ['refundOrderId' => $order->id]) }}">Check again</a>
                @if ($order->stuck)
                    <div class="mt-1" data-testid="stuck">It has waited longer than it should. Look at the payment company's own records, then settle it manually.</div>
                @endif
            </div>
        @endif
    </div>
    <div id="refundFacts" data-mh-part>
        <x-split>
            <x-slot:side>
                <x-card title="Summary" id="summaryTitle" testid="summary">
                    <dl class="mb-0">
                        <dt>Amount</dt><dd data-testid="amount">{{ $amount }}</dd>
                        <dt>Goes back to</dt><dd><a href="{{ route('admin.people.show', ['personId' => $order->payer->id]) }}" data-testid="payer">{{ $order->payer->name }}</a></dd>
                        @if (! MoneyWords::isNothing($order->creditAmount))
                            <dt>Of the payment's credit</dt><dd data-testid="creditAmount">{{ MoneyWords::money($order->creditAmount) }}</dd>
                        @endif
                        <dt>Paid-through day</dt><dd data-testid="movesBack">{{ $order->movesPaidThroughBack ? 'Moves back once the money has gone back' : 'Stays where it is' }}</dd>
                        <dt>Ordered</dt><dd><x-moment :at="$order->orderedAt" /></dd>
                        <dt>Confirmed</dt><dd>@if ($order->confirmedAt !== null)<x-moment :at="$order->confirmedAt" />@else Not yet @endif</dd>
                        @if ($order->givenBackOn !== null)
                            <dt>Went back on</dt><dd data-testid="givenBackOn">{{ MembershipWords::day($order->givenBackOn) }}</dd>
                        @endif
                        <dt>Reason</dt><dd class="mb-0" data-testid="reason">{{ $order->reason }}</dd>
                    </dl>
                </x-card>
            </x-slot:side>
            <x-card title="Lines refunded" id="linesTitle" flush testid="refundLines">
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
        </x-split>
    </div>
</x-layouts.admin>
