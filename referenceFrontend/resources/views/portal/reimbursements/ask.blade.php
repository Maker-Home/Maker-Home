{{--
    Ask for a reimbursement (App\Http\Controllers\Portal\Reimbursements\ShowAskReimbursement, PAY-74, PAY-78,
    POR-12), the one form a person asks with, from Billing or from a class's card, a page of its own made for a
    phone (<x-modal-page>, sent as files). From a class's card ($session) its line names the class; from Billing it
    names none. Amount, in the organization's currency ($currency), What for, one line, How you're paid back,
    Paid out or Credit (<x-choices>, nothing chosen to start), and the receipt: Receipt, the kit's picture field
    that takes several pictures, one row to start, + Add a picture for each further page up to the most the API takes
    (AskReimbursement::MOST_RECEIPTS) and Remove beside each, each row with Take a picture and the file field,
    a picture made smaller where it is larger than the API takes (App\Enums\PictureField::ReimbursementReceipt).
    Send request sends it. A refusal is drawn at the top in the server's words, with what was typed and the rows
    kept, a fault of a receipt beside the row it was chosen in (the controller puts the API's place among the
    receipts sent back to its row), and the pictures asked for again. $idempotencyKey is the key the form sends, so a second press asks once. Where the organization's
    currency cannot be read ($currencyRefused), that is said at the top and Send request is drawn disabled.
--}}
@use('App\ApiClient\Relationship')
@use('App\Enums\PictureField')
@use('App\Http\Controllers\Admin\Money\MoneyForms')
@use('App\Http\Controllers\Portal\Reimbursements\AskReimbursement')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $amountField = $faults->fieldFor($form, 'amount.amount') !== null ? 'amount.amount' : ($faults->fieldFor($form, 'amount.currency') !== null ? 'amount.currency' : 'amount');
    $chosenMethod = $faults->form === $form ? (string) old(AskReimbursement::METHOD, '') : '';
@endphp
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page operation="createReimbursementRequest" :relationships="[Relationship::Own]" :title="$title" id="askReimbursement" testid="askReimbursementForm" save="Send request" files
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form) ?? $currencyRefused" :when="$currencyRefused === null">
        <x-slot:line>{{ $session === null ? 'Paid back for something you bought for the space, against the receipt.' : $session->title }}</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ MoneyForms::CURRENCY }}" value="{{ $currency }}">
        <x-field :form="$form" :faults="$faults" field="amount" label="Amount" width="short" required inputmode="decimal" autocomplete="off" :api-field="$amountField" :hint="'What you paid, in '.$currency.'.'" testid="amount" />
        <x-field :form="$form" :faults="$faults" field="description" label="What for" required maxlength="200" autocomplete="off" :hint="$session === null ? 'One short line, such as shop vacuum bags and filters.' : 'One short line, such as plywood and glue for the students.'" testid="description" />
        <x-choices class="mb-3" :name="AskReimbursement::METHOD" id="askReimbursementMethod" label="How you're paid back" required stacked :hide-label="false"
                   :choices="['paidOut' => 'Paid out', 'credit' => 'Credit']" :value="$chosenMethod"
                   :hint="'Paid out: the treasurer pays you by check, cash or transfer. Credit: it comes off your next purchase or dues.'"
                   :form="$form" :field="AskReimbursement::METHOD" :faults="$faults" testid="method" />
        <x-field :form="$form" :faults="$faults" :field="AskReimbursement::RECEIPTS" label="Receipt" type="file" :picture="PictureField::ReimbursementReceipt" :most="AskReimbursement::MOST_RECEIPTS"
                 accept="image/png,image/jpeg,image/webp" required hint="Take a picture of it, or choose a photo or a screenshot: a PNG, JPEG or WebP picture. Add a picture for each further page." testid="receipts" />
    </x-modal-page>
</x-layouts.portal>
