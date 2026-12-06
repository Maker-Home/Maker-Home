{{--
    The form that edits a tax class (App\Http\Controllers\Admin\Money\Taxes\ShowEditTaxClass, PAY-66,
    PAY-72): $class as read. Its name, whether its lines are taxed, and on whose advice, which a taxed class
    needs. It is a form's own page (<x-modal-page>), and carries the class's version tag as the tax table
    gives it (App\Support\Admin\RecordTags).
--}}
@use('App\Http\Controllers\Admin\Money\Taxes\ShowEditTaxClass')
@php
    $form = ShowEditTaxClass::FORM;
    $taxed = $faults->form === $form ? old('taxed') !== null : $class->taxed;
@endphp
<x-layouts.admin :title="'Edit '.$class->name" width="reading">
    <x-modal-page operation="changeTaxClass" :title="'Edit '.$class->name" id="editClass" testid="editClassForm" save="Save" :back="route('admin.taxes.index')"
                  :action="route('admin.taxes.classes.update', ['taxClassKey' => $class->key])" :refusal="$faults->refusalFor($form)"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $class->etag)">
        <x-slot:line>A class is switched on only once it has a rate. A price already worked out, and a line already invoiced, keep their tax. You may be asked to confirm it is you.</x-slot:line>
        <x-field :form="$form" :faults="$faults" field="name" label="Name" width="long" :value="$class->name" required autocomplete="off" />
        <x-field id="taxClass-taxed" field="taxed" label="Taxed" type="checkbox" :checked="$taxed" :error="$faults->fieldFor($form, 'taxed')" />
        <x-field :form="$form" :faults="$faults" field="advisedBy" label="Advised by" width="long" :value="$class->advisedBy ?? ''" hint="Who confirmed it, such as your accountant. Needed to switch the class on." autocomplete="off" />
    </x-modal-page>
</x-layouts.admin>
