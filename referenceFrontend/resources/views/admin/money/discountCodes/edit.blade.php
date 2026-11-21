{{--
    The form that edits a discount code (App\Http\Controllers\Admin\Money\DiscountCodes\ShowEditDiscountCode,
    PAY-17): $code as read. What it takes off is shown and never changes; what it is, its limits and its
    days are edited. It is a form's own page (<x-modal-page>), and carries the code's version tag as read
    (App\Support\Admin\RecordTags).
--}}
@use('App\Http\Controllers\Admin\Money\DiscountCodes\ShowEditDiscountCode')
@use('App\Support\Admin\BillingWords')
@php($form = ShowEditDiscountCode::FORM)
<x-layouts.admin :title="'Edit '.$code->code" width="reading">
    <x-modal-page :title="'Edit '.$code->code" id="editCode" testid="editCodeForm" save="Save" :back="route('admin.discountCodes.show', ['discountCodeId' => $code->id])"
                  :action="route('admin.discountCodes.update', ['discountCodeId' => $code->id])" :refusal="$faults->refusalFor($form)"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $code->etag)">
        <x-slot:line>It takes {{ BillingWords::takesOff($code) }} off, which never changes. A limit lowered below the {{ $code->uses }} uses claimed leaves them standing and refuses the next.</x-slot:line>
        @include('admin.shared.field', ['form' => $form, 'field' => 'words', 'name' => 'words', 'label' => 'Description', 'required' => true, 'autocomplete' => 'off', 'value' => $code->words])
        @include('admin.money.discountCodes.limits', ['usesAllowed' => (string) ($code->usesAllowed ?? ''), 'usesPerPerson' => (string) ($code->usesPerPerson ?? ''), 'startsOn' => $code->startsOn, 'endsOn' => $code->endsOn ?? ''])
    </x-modal-page>
</x-layouts.admin>
