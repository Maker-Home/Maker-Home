{{--
    The form that adds a rate to a tax class (App\Http\Controllers\Admin\Money\Taxes\ShowAddTaxRate, PAY-66):
    $class as read, $today the first day offered, and $idempotencyKey the key the form sends, so a second press adds one rate. The tax's name, its rate as a percentage and
    its first day, today or later. It says a rate is never edited. It is a form's own page (<x-modal-page>).
--}}
@use('App\Http\Controllers\Admin\Money\Taxes\ShowAddTaxRate')
@use('App\Support\Admin\IdempotencyKeys')
@php($form = ShowAddTaxRate::FORM)
<x-layouts.admin :title="'Add a rate to '.$class->name" width="reading">
    <x-modal-page operation="addTaxRate" :title="'Add a rate to '.$class->name" id="addRate" testid="addRateForm" save="Add the rate" :back="route('admin.taxes.index')"
                  :action="route('admin.taxes.rates.store', ['taxClassKey' => $class->key])" :refusal="$faults->refusalFor($form)">
        <x-slot:line>A rate is never edited. A new rate of the same tax takes over from its first day, and one for the same day corrects it. Two taxes of one class are both charged. You may be asked to confirm it is you.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <x-field :form="$form" :faults="$faults" field="name" label="Tax" width="medium" value="" required hint="As an invoice shows it, such as State sales tax." autocomplete="off" />
        <x-field :form="$form" :faults="$faults" field="rate" label="Rate, in percent" width="short" value="" required hint="Such as 7.5. A rate of 0 ends the tax from its first day." api-field="rateMillionths" autocomplete="off" />
        <x-field :form="$form" :faults="$faults" field="startsOn" label="Starts" type="date" width="short" :value="$today" required hint="Today or later." />
    </x-modal-page>
</x-layouts.admin>
