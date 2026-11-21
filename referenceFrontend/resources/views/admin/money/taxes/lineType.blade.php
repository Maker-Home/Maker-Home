{{--
    The form that puts a type of invoice line in a tax class (App\Http\Controllers\Admin\Money\Taxes\ShowSetLineTypeClass,
    PAY-66, PAY-72): $type, $current the key of its class now, null for none, and $classes the table's
    classes. The class, or none, and on whose advice. It is a form's own page (<x-modal-page>), and carries
    $tableTag, the tax table's version tag as read (App\Support\Admin\RecordTags).
--}}
@use('App\Http\Controllers\Admin\Money\Taxes\ShowSetLineTypeClass')
@use('App\Support\Admin\MoneyWords')
@php
    $form = ShowSetLineTypeClass::FORM;
    $chosen = $faults->form === $form ? (string) old('taxClassKey', '') : ($current ?? '');
    $title = 'Tax class of '.strtolower(MoneyWords::lineType($type));
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" id="lineType" testid="lineTypeForm" save="Save" :back="route('admin.taxes.index')"
                  :action="route('admin.taxes.lineTypes.update', ['lineType' => $type->value])" :refusal="$faults->refusalFor($form)"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $tableTag)">
        <x-slot:line>Lines of this type are taxed from now on as the class is. A line already invoiced keeps the class it was priced in. You may be asked to confirm it is you.</x-slot:line>
        <div class="mb-3">
            <label class="form-label" for="lineType-taxClassKey">Class</label>
            <select class="form-select" id="lineType-taxClassKey" name="taxClassKey">
                <option value="" @selected($chosen === '')>None, not taxed</option>
                @foreach ($classes as $class)
                    <option value="{{ $class->key }}" @selected($chosen === $class->key)>{{ $class->name }}{{ $class->taxed ? '' : ' (not taxed)' }}</option>
                @endforeach
            </select>
            @if ($faults->fieldFor($form, 'taxClassKey') !== null)
                <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'taxClassKey') }}</div>
            @endif
        </div>
        @include('admin.shared.field', ['form' => $form, 'field' => 'advisedBy', 'name' => 'advisedBy', 'label' => 'Advised by', 'autocomplete' => 'off', 'value' => '', 'hint' => 'Who confirmed it, such as your accountant. Needed for a taxed class.'])
    </x-modal-page>
</x-layouts.admin>
