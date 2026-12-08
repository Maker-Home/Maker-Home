{{--
    Ask for a reimbursement (App\Http\Controllers\Portal\Teaching\ShowAskReimbursement, INS-9, POR-12), a page of
    its own made for a phone (<x-modal-page>, sent as files): Amount, in the organization's currency ($currency),
    What for, one line, and the receipt: Receipt, a picture of it, required, and two more fields for a receipt of
    several pages, each a picture field the kit makes smaller where it is larger than the API takes
    (App\Enums\PictureField::ReimbursementReceipt). A phone's own picker offers its camera or a picture already
    taken, a screenshot among them. Send request sends it. A refusal is drawn at the top in the server's words,
    with what was typed kept, a fault of a receipt beside the field it was chosen in (the controller puts the API's
    place among the receipts sent back to its field), and the pictures asked for again. $idempotencyKey is the key the form sends,
    so a second press asks once. Where the organization's currency cannot be read ($currencyRefused), that is said
    at the top and Send request is drawn disabled.
--}}
@use('App\ApiClient\Relationship')
@use('App\Enums\PictureField')
@use('App\Http\Controllers\Admin\Money\MoneyForms')
@use('App\Http\Controllers\Portal\Teaching\AskReimbursement')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $amountField = $faults->fieldFor($form, 'amount.amount') !== null ? 'amount.amount' : ($faults->fieldFor($form, 'amount.currency') !== null ? 'amount.currency' : 'amount');
@endphp
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page operation="createReimbursementRequest" :relationships="[Relationship::Instructor]" :title="$title" id="askReimbursement" testid="askReimbursementForm" save="Send request" files
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form) ?? $currencyRefused" :when="$currencyRefused === null">
        <x-slot:line>{{ $event->title }}</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ MoneyForms::CURRENCY }}" value="{{ $currency }}">
        <x-field :form="$form" :faults="$faults" field="amount" label="Amount" width="short" required inputmode="decimal" autocomplete="off" :api-field="$amountField" :hint="'What you paid, in '.$currency.'.'" testid="amount" />
        <x-field :form="$form" :faults="$faults" field="description" label="What for" required maxlength="200" autocomplete="off" hint="One short line, such as plywood and glue for the students." testid="description" />
        @foreach (AskReimbursement::RECEIPTS as $place => $field)
            <x-field :form="$form" :field="$field" :label="$place === 0 ? 'Receipt' : ($place === 1 ? 'Second page of the receipt' : 'Third page of the receipt')" type="file" :picture="PictureField::ReimbursementReceipt"
                     accept="image/png,image/jpeg,image/webp" :required="$place === 0" :faults="$faults"
                     :hint="$place === 0 ? 'A photo or a screenshot of it: a PNG, JPEG or WebP picture.' : 'Where the receipt runs on.'" :testid="$field" />
        @endforeach
    </x-modal-page>
</x-layouts.portal>
