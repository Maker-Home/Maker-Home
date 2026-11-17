{{--
    The form that adds a rate to a tax class (App\Http\Controllers\Admin\Money\Taxes\ShowAddTaxRate, PAY-66,
    R343): $class as read, and $today the first day offered. The tax's name, its rate as a percentage and
    its first day, today or later. It says a rate is never edited. It is a form's own page (<x-modal-page>).
--}}
@use('App\Http\Controllers\Admin\Money\Taxes\ShowAddTaxRate')
@php($form = ShowAddTaxRate::FORM)
<x-layouts.admin :title="'Add a rate to '.$class->name" width="reading">
    <x-modal-page :title="'Add a rate to '.$class->name" id="addRate" testid="addRateForm" save="Add the rate" :back="route('admin.taxes.index')"
                  :action="route('admin.taxes.rates.store', ['taxClassKey' => $class->key])" :refusal="$faults->refusalFor($form)">
        <x-slot:line>A rate is never edited. A new rate of the same tax takes over from its first day, and one for the same day corrects it. Two taxes of one class are both charged. You may be asked to confirm it is you.</x-slot:line>
        @include('admin.shared.field', ['form' => $form, 'field' => 'name', 'name' => 'name', 'label' => 'Tax', 'required' => true, 'autocomplete' => 'off', 'value' => '', 'hint' => 'As an invoice shows it, such as State sales tax.'])
        @include('admin.shared.field', ['form' => $form, 'field' => 'rate', 'apiField' => 'rateMillionths', 'name' => 'rate', 'label' => 'Rate, in percent', 'required' => true, 'autocomplete' => 'off', 'value' => '', 'hint' => 'Such as 7.5. A rate of 0 ends the tax from its first day.'])
        @include('admin.shared.field', ['form' => $form, 'field' => 'startsOn', 'name' => 'startsOn', 'label' => 'Starts', 'type' => 'date', 'required' => true, 'value' => $today, 'hint' => 'Today or later.'])
    </x-modal-page>
</x-layouts.admin>
