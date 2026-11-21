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
    <x-modal-page :title="'Edit '.$class->name" id="editClass" testid="editClassForm" save="Save" :back="route('admin.taxes.index')"
                  :action="route('admin.taxes.classes.update', ['taxClassKey' => $class->key])" :refusal="$faults->refusalFor($form)"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $class->etag)">
        <x-slot:line>A class is switched on only once it has a rate. A price already worked out, and a line already invoiced, keep their tax. You may be asked to confirm it is you.</x-slot:line>
        @include('admin.shared.field', ['form' => $form, 'field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off', 'value' => $class->name])
        <div class="mb-3">
            <label class="form-check">
                <input class="form-check-input" type="checkbox" name="taxed" value="1" @checked($taxed)>
                <span class="form-check-label">Taxed</span>
            </label>
            @if ($faults->fieldFor($form, 'taxed') !== null)
                <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'taxed') }}</div>
            @endif
        </div>
        @include('admin.shared.field', ['form' => $form, 'field' => 'advisedBy', 'name' => 'advisedBy', 'label' => 'Advised by', 'autocomplete' => 'off', 'value' => $class->advisedBy ?? '', 'hint' => 'Who confirmed it, such as your accountant. Needed to switch the class on.'])
    </x-modal-page>
</x-layouts.admin>
