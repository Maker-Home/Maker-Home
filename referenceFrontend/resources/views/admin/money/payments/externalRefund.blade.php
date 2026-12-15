{{--
    The form that records money given back outside the system (App\Http\Controllers\Admin\Money\Payments\ShowExternalRefundForm,
    PAY-10, W-15 step 4, W-16): $payment is the payment, $upTo the most that can be recorded, and
    $disputes the disputes of it the refund may answer, as when the bank took the money back and no report
    came. It asks how much, the day it went back, why, and the dispute, with none chosen. The payment's
    credit is given back first, then what it paid of its lines. It is a form's own page (<x-modal-page>),
    carrying $idempotencyKey and the currency; the API asks a recent reauthentication. Opened from an
    item of the treasurer's list ($fromItem, App\Http\Controllers\Admin\Money\Payments\RefundOfItem), it
    holds the amount owed and carries the item's lines, so the amount comes off those lines alone. Where
    the address named the item's lines and the item no longer owes any of them ($itemGone), it is the plain
    form with a notice.
--}}
@use('App\Http\Controllers\Admin\Money\MoneyForms')
@use('App\Http\Controllers\Admin\Money\Payments\RefundOfItem')
@use('App\Http\Controllers\Admin\Money\Payments\ShowExternalRefundForm')
@use('App\Support\Admin\MoneyAmount')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyWords')
@php
    $form = ShowExternalRefundForm::FORM;
    $title = 'Record a refund made outside';
    $chosen = $faults->form === $form ? (string) old('disputeId', '') : '';
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page operation="recordExternalRefund" :title="$title" id="externalRefund" testid="externalRefundForm" save="Record the refund" :back="route('admin.payments.show', ['paymentId' => $payment->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])"
                  :action="route('admin.payments.recordExternalRefund', ['paymentId' => $payment->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])" :refusal="$faults->refusalFor($form)">
        <x-slot:line>Money of payment {{ $payment->reference }} that was refunded to {{ $payment->payer->name }} outside this system: cash handed back, a refund made in the payment company's own pages, or a chargeback. Nothing is sent to anyone.</x-slot:line>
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
        <x-field :form="$form" :faults="$faults" field="amount" :label="'Amount refunded, in '.$upTo->currency" width="short" :value="$fromItem === null ? '' : MoneyAmount::typed($fromItem['owed']->amount, $upTo->currency)" required :hint="$fromItem === null ? 'At most '.MoneyWords::money($upTo).'. What the payment left as credit is refunded first, then what it paid.' : 'At most '.MoneyWords::money($fromItem['owed']).', what is owed back for the canceled session.'" autocomplete="off" />
        <x-field :form="$form" :faults="$faults" field="givenBackOn" label="Refund date" type="date" width="short" value="" required />
        <x-field :form="$form" :faults="$faults" field="reason" label="Reason" type="textarea" value="" required />
        @if ($disputes !== [])
            <x-choices class="mb-3" data-testid="disputeChoice" name="disputeId" :id="$form.'-disputeId'" label="The dispute it answers" stacked :hide-label="false" :value="$chosen" hint="Choose it for a chargeback."
                       :choices="['' => 'None'] + array_combine($disputes, array_map(static fn (int $place): string => count($disputes) === 1 ? 'The dispute of this payment' : 'Dispute '.($place + 1).' of this payment', array_keys($disputes)))" />
        @endif
    </x-modal-page>
</x-layouts.admin>
