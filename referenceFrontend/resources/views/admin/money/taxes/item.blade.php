{{--
    The form that sets a service's lines apart in a tax class (App\Http\Controllers\Admin\Money\Taxes\ShowSetItemClass,
    PAY-67, PAY-72): $item as read and $classes the table's classes. The class, or the one extra
    services are in, and on whose advice. It is a form's own page (<x-modal-page>), and carries the item's
    version tag as read (App\Support\Admin\RecordTags).
--}}
@use('App\Http\Controllers\Admin\Money\Taxes\ShowSetItemClass')
@php
    $form = ShowSetItemClass::FORM;
    $chosen = $faults->form === $form ? (string) old('taxClassKey', '') : ($item->taxClassKey ?? '');
    $title = 'Tax class of '.$item->name;
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" id="itemClass" testid="itemClassForm" save="Save" :back="route('admin.taxes.index')"
                  :action="route('admin.taxes.items.update', ['itemId' => $item->id])" :refusal="$faults->refusalFor($form)"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $item->etag)">
        <x-slot:line>Its lines are taxed from now on as the class is. A line already invoiced keeps the class it was priced in. You may be asked to confirm it is you.</x-slot:line>
        <div class="mb-3">
            <label class="form-label" for="itemClass-taxClassKey">Class</label>
            <select class="form-select" id="itemClass-taxClassKey" name="taxClassKey">
                <option value="" @selected($chosen === '')>As recurring items</option>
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
