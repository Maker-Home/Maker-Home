{{--
    The form that adds a tax class (App\Http\Controllers\Admin\Money\Taxes\ShowAddTaxClass, PAY-66). It asks
    the name; a new class is not taxed, and the line says how it is switched on. It is a form's own page
    (<x-modal-page>). A class not yet made has no version, so the form carries an empty tag
    (App\Support\Admin\RecordTags), and a class made under the same key meanwhile is refused.
--}}
@use('App\Http\Controllers\Admin\Money\Taxes\ShowAddTaxClass')
@php($form = ShowAddTaxClass::FORM)
<x-layouts.admin title="Add a tax class" width="reading">
    <x-modal-page operation="changeTaxClass" title="Add a tax class" id="addClass" testid="addClassForm" save="Add the class" :back="route('admin.taxes.index')"
                  :action="route('admin.taxes.classes.store')" :refusal="$faults->refusalFor($form)"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, null)">
        <x-slot:line>A new class is not taxed. Add a rate to it, then edit it to switch it on, on your accountant's advice. You may be asked to confirm it is you.</x-slot:line>
        <x-field :form="$form" :faults="$faults" field="name" label="Name" width="long" value="" required hint="Such as Goods taken home." autocomplete="off" />
    </x-modal-page>
</x-layouts.admin>
