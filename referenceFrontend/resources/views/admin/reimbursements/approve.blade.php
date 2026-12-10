{{--
    Approve a reimbursement request (App\Http\Controllers\Admin\Reimbursements\ShowReimbursementAnswer, PAY-75,
    PAY-76): the request (admin.reimbursements.facts), then the amount, prefilled with what was asked
    ($typedAmount), the way, Paid out or Credit, prefilled with the person's (<x-choices>), where an accounting
    plugin is on and known ($expensePluginId), the receipt's expense account, the kit's combobox searching the
    plugin's list expenseAccounts, drawn disabled with the kit's words for a person who may not read its lists, and the reason, needed where the amount is changed,
    which the person is told. It is a form's own page (<x-modal-page>), carrying
    $idempotencyKey, the request's version tag as it was drawn, the currency, the amount and the way asked, and
    where it was opened from. A fault of the amount is drawn beside Amount.
--}}
@use('App\Http\Controllers\Admin\Money\MoneyForms')
@use('App\Http\Controllers\Admin\Reimbursements\ApproveReimbursement')
@use('App\Http\Controllers\Admin\Reimbursements\ReimbursementsTabs')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $amountField = $faults->fieldFor($form, 'amount.amount') !== null ? 'amount.amount' : 'amount';
    $chosenMethod = $faults->form === $form ? (string) old(ApproveReimbursement::METHOD, $asked->method->value) : $asked->method->value;
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page operation="approveReimbursementRequest" :title="$title" id="approveReimbursement" testid="approveReimbursementForm" save="Approve" :back="$back"
                  :action="route('admin.reimbursements.approve', ['reimbursementRequestId' => $asked->id, ...$from])" :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $asked->etag)">
        <x-slot:line>Paid out, it is owed to {{ $asked->person->name }} and paid by a payment you record. As credit, it comes off their next purchase or dues.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ MoneyForms::CURRENCY }}" value="{{ $asked->amount->currency }}">
        <input type="hidden" name="{{ ApproveReimbursement::ASKED }}" value="{{ $asked->amount->amount }}">
        <input type="hidden" name="{{ ApproveReimbursement::ASKED_METHOD }}" value="{{ $asked->method->value }}">
        @if ($fromInstructorPay)
            <input type="hidden" name="{{ ReimbursementsTabs::FROM }}" value="{{ ReimbursementsTabs::FROM_INSTRUCTOR_PAY }}">
        @endif
        @include('admin.reimbursements.facts')
        <x-field :form="$form" :faults="$faults" field="amount" label="Amount" width="short" :value="$typedAmount" required autocomplete="off" :api-field="$amountField" :hint="'What is paid back, in '.$asked->amount->currency.'.'" testid="amount" />
        <x-choices class="mb-3" :name="ApproveReimbursement::METHOD" id="approveReimbursementMethod" label="Way" required stacked :hide-label="false"
                   :choices="['paidOut' => 'Paid out', 'credit' => 'Credit']" :value="$chosenMethod"
                   :hint="'Paid out: owed to them, paid by check, cash or transfer. Credit: on their account at once.'"
                   :form="$form" :field="ApproveReimbursement::METHOD" :faults="$faults" testid="method" />
        @if ($expensePluginId !== null)
            <x-combobox :source="route('admin.plugins.choices', ['pluginId' => $expensePluginId, 'list' => 'expenseAccounts'])" :value="ApproveReimbursement::EXPENSE_ACCOUNT" :name="ApproveReimbursement::EXPENSE_ACCOUNT_NAME"
                        label="Expense account" method="post" before="rows" :fewest="1" width="long" operation="listPluginSettingChoices" :form="$form" field="expenseAccount"
                        hint="The account the receipt is posted to in the books. Left empty, it goes to the plugin's account for reimbursements." id="approveReimbursementExpense" testid="expenseAccount" />
        @endif
        <x-field :form="$form" :faults="$faults" field="reason" label="Reason" type="textarea" value="" hint="Needed where you change the amount. The person is told." testid="reason" />
    </x-modal-page>
</x-layouts.admin>
