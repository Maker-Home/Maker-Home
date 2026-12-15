{{--
    The first step of a refund (App\Http\Controllers\Admin\Money\Payments\ShowRefundForm, PAY-10, W-15
    step 2, W-123 step 3): $payment is the payment, $upTo the most it may give back, typed in to start
    with, and $dues the ids of the lines it paid that are a membership's dues. It asks the amount and why,
    and, for a payment that paid lines, what goes back of each, left empty to take the amount from the
    lines in the order the payment paid them. Where it paid a membership's dues it asks whether the
    member's paid-through day moves back, with no chosen (D223). A payment waiting for a decision paid no
    line, so only the amount and why are asked. Nothing goes back on this step. It is a form's own page
    (<x-modal-page>), carrying $idempotencyKey and the currency the amounts are typed in. Opened from an
    item of the treasurer's list ($fromItem, App\Http\Controllers\Admin\Money\Payments\RefundOfItem), it
    holds the amount owed and carries the item's lines, and asks neither what goes back of each line nor
    about the paid-through day. Where the address named the item's lines and the item no longer owes any
    of them ($itemGone), it is the plain form with a notice.
--}}
@use('App\Http\Controllers\Admin\Money\MoneyForms')
@use('App\Http\Controllers\Admin\Money\Payments\OrderRefund')
@use('App\Http\Controllers\Admin\Money\Payments\RefundOfItem')
@use('App\Http\Controllers\Admin\Money\Payments\ShowRefundForm')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyAmount')
@use('App\Support\Admin\MoneyWords')
@php
    $form = ShowRefundForm::FORM;
    $title = 'Refund payment '.$payment->reference;
    $typed = $faults->form === $form;
    $movesBack = $typed ? (string) old(OrderRefund::MOVES_BACK, 'no') : 'no';
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page operation="orderRefund" :title="$title" id="refund" testid="refundForm" save="Order the refund" :back="route('admin.payments.show', ['paymentId' => $payment->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])"
                  :action="route('admin.payments.orderRefund', ['paymentId' => $payment->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])" :refusal="$faults->refusalFor($form)">
        <x-slot:line>Refunded to {{ $payment->payer->name }}, through the payment company that charged it. Nothing is refunded yet: the next page names the amount and the person, and you confirm it there.</x-slot:line>
        @foreach (\App\Support\Admin\Lists\OpenedFrom::kept(request()) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        @if ($itemGone)
            <x-alert tone="warning" data-testid="itemGone">{{ RefundOfItem::GONE }}</x-alert>
        @endif
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ MoneyForms::CURRENCY }}" value="{{ $upTo->currency }}">
        @if ($fromItem !== null)
            @foreach ($fromItem['lines'] as $itemLineId => $itemLineOwed)
                <input type="hidden" name="{{ RefundOfItem::FIELD }}[{{ $itemLineId }}]" value="{{ $itemLineOwed }}">
            @endforeach
        @endif
        <x-field :form="$form" :faults="$faults" field="amount" :label="'Amount to refund, in '.$upTo->currency" width="short" :value="MoneyAmount::typed(($fromItem['owed'] ?? $upTo)->amount, $upTo->currency)" required :hint="match (true) { $fromItem !== null => 'At most '.MoneyWords::money($fromItem['owed']).', what is owed back for the canceled session. Tax included.', $payment->awaitingDecision => 'At most '.MoneyWords::money($upTo).', the credit this payment left. Tax included.', default => 'At most '.MoneyWords::money($upTo).', what is left of the payment to refund. Tax included.', }" autocomplete="off" />
        <x-field :form="$form" :faults="$faults" field="reason" label="Reason" type="textarea" value="" required hint="Kept with the refund. Admins read it." />
        @if (! $payment->awaitingDecision && $fromItem === null && $payment->paidLines !== [])
            <fieldset class="mb-3" data-testid="refundLines">
                <legend class="form-label">Amount to refund from each line</legend>
                <div class="form-hint mb-2">Leave these empty to take the amount from the lines in the order the payment paid them. Filled in, they add up to the amount.</div>
                @foreach ($payment->paidLines as $paid)
                    <x-field :form="$form" :faults="$faults" :field="OrderRefund::LINES.'.'.$paid->lineId" :name="OrderRefund::LINES.'['.$paid->lineId.']'" :label="$paid->words.' ('.$paid->invoiceReference.'), paid '.MoneyWords::money($paid->amount)" width="short" value="" autocomplete="off" />
                @endforeach
            </fieldset>
        @endif
        @if ($dues !== [])
            <x-choices class="mb-3" data-testid="movesBack" :name="OrderRefund::MOVES_BACK" label="Does the member's paid-through day move back?" stacked :hide-label="false" :value="in_array($movesBack, ['yes'], true) ? $movesBack : 'no'" hint="Only for a refund of the whole of a term's dues. With yes, the membership does not renew until an admin resumes it. Ending the membership is a separate step, on its page."
                       :choices="['no' => 'No, the day stays where it is', 'yes' => 'Yes, the refunded term no longer counts']" />
        @endif
    </x-modal-page>
</x-layouts.admin>
