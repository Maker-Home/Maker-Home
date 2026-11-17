{{--
    The form that creates a discount code (App\Http\Controllers\Admin\Money\DiscountCodes\ShowCreateDiscountCode,
    PAY-17): $currency the organization's, which an amount is typed in, and $today the first day offered.
    The code, what it is, the type of line it applies to, an amount or a percentage off (the fields of the
    one not chosen hide with script on), and its limits. It is a form's own page (<x-modal-page>).
--}}
@use('App\ApiClient\CreateDiscountCodeRequestLineType')
@use('App\Http\Controllers\Admin\Money\DiscountCodes\ShowCreateDiscountCode')
@use('App\Http\Controllers\Admin\Money\MoneyForms')
@use('App\Support\Admin\MoneyWords')
@php
    $form = ShowCreateDiscountCode::FORM;
    $off = $faults->form === $form ? (string) old('off', 'amount') : 'amount';
    $chosenType = $faults->form === $form ? (string) old('lineType', '') : '';
@endphp
<x-layouts.admin title="Create a discount code" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page title="Create a discount code" id="createCode" testid="createCodeForm" save="Create the code" :back="route('admin.discountCodes.index')"
                  :action="route('admin.discountCodes.store')" :refusal="$faults->refusalFor($form)">
        <x-slot:line>What a code takes off never changes once it is created. A lower price for one sponsored member is a code for that person.</x-slot:line>
        <input type="hidden" name="{{ MoneyForms::CURRENCY }}" value="{{ $currency }}">
        @include('admin.shared.field', ['form' => $form, 'field' => 'code', 'name' => 'code', 'label' => 'Code', 'required' => true, 'autocomplete' => 'off', 'value' => '', 'hint' => 'Six to forty letters, digits and dashes. It is kept in capitals.'])
        @include('admin.shared.field', ['form' => $form, 'field' => 'words', 'name' => 'words', 'label' => 'Description', 'required' => true, 'autocomplete' => 'off', 'value' => '', 'hint' => 'As the invoice line it takes something off shows it.'])
        <div class="mb-3">
            <label class="form-label" for="createCode-lineType">Applies to</label>
            <select class="form-select" id="createCode-lineType" name="lineType">
                <option value="" @selected($chosenType === '')>Any type but a donation</option>
                @foreach (CreateDiscountCodeRequestLineType::cases() as $type)
                    <option value="{{ $type->value }}" @selected($chosenType === $type->value)>{{ MoneyWords::lineType($type->value) }}</option>
                @endforeach
            </select>
            @if ($faults->fieldFor($form, 'lineType') !== null)
                <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'lineType') }}</div>
            @endif
        </div>
        <fieldset class="mb-3">
            <legend class="form-label required">Discount</legend>
            <label class="form-check">
                <input class="form-check-input" type="radio" name="off" value="amount" @checked($off !== 'share')>
                <span class="form-check-label">An amount, once across the lines it applies to</span>
            </label>
            <label class="form-check">
                <input class="form-check-input" type="radio" name="off" value="share" @checked($off === 'share')>
                <span class="form-check-label">A percentage off each line it applies to</span>
            </label>
        </fieldset>
        <div data-mh-shown-when="off:amount">
            @include('admin.shared.field', ['form' => $form, 'field' => 'amountOff', 'name' => 'amountOff', 'label' => 'Amount, in '.$currency, 'autocomplete' => 'off', 'value' => ''])
        </div>
        <div data-mh-shown-when="off:share">
            @include('admin.shared.field', ['form' => $form, 'field' => 'shareOff', 'apiField' => 'shareOffMillionths', 'name' => 'shareOff', 'label' => 'Percentage', 'autocomplete' => 'off', 'value' => '', 'hint' => 'Such as 25 for a quarter off.'])
        </div>
        @include('admin.money.discountCodes.limits', ['usesAllowed' => '', 'usesPerPerson' => '', 'startsOn' => $today, 'endsOn' => ''])
    </x-modal-page>
</x-layouts.admin>
