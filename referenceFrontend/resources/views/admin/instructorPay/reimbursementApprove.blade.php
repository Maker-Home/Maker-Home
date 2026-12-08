{{--
    Approve a reimbursement request (App\Http\Controllers\Admin\InstructorPay\ShowReimbursementAnswer, INS-10): the
    request (admin.instructorPay.reimbursementFacts), then the amount, prefilled with what was asked ($typedAmount),
    and the reason, needed where the amount is changed, which the instructor is told. It is a form's own page
    (<x-modal-page>), carrying $idempotencyKey, the request's version tag as it was drawn, the currency and the
    amount asked. A fault of the amount is drawn beside Amount.
--}}
@use('App\Http\Controllers\Admin\InstructorPay\ApproveReimbursement')
@use('App\Http\Controllers\Admin\Money\MoneyForms')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $amountField = $faults->fieldFor($form, 'amount.amount') !== null ? 'amount.amount' : 'amount';
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page operation="approveReimbursementRequest" :title="$title" id="approveReimbursement" testid="approveReimbursementForm" save="Approve" :back="$back"
                  :action="route('admin.instructorPay.reimbursements.approve', ['reimbursementRequestId' => $asked->id])" :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $asked->etag)">
        <x-slot:line>Approving makes a line of {{ $asked->instructor->name }}'s pay for the amount, owed as their pay is.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ MoneyForms::CURRENCY }}" value="{{ $asked->amount->currency }}">
        <input type="hidden" name="{{ ApproveReimbursement::ASKED }}" value="{{ $asked->amount->amount }}">
        @include('admin.instructorPay.reimbursementFacts')
        <x-field :form="$form" :faults="$faults" field="amount" label="Amount" width="short" :value="$typedAmount" required autocomplete="off" :api-field="$amountField" :hint="'What is paid back, in '.$asked->amount->currency.': at most what was asked.'" testid="amount" />
        <x-field :form="$form" :faults="$faults" field="reason" label="Reason" type="textarea" value="" hint="Needed where you change the amount. The instructor is told." testid="reason" />
    </x-modal-page>
</x-layouts.admin>
