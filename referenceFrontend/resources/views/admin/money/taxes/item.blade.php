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
    <x-modal-page operation="setItemTaxClass" :title="$title" id="itemClass" testid="itemClassForm" save="Save" :back="route('admin.taxes.index')"
                  :action="route('admin.taxes.items.update', ['itemId' => $item->id])" :refusal="$faults->refusalFor($form)"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $item->etag)">
        <x-slot:line>Its lines are taxed from now on as the class is. A line already invoiced keeps the class it was priced in. You may be asked to confirm it is you.</x-slot:line>
        <x-field id="itemClass-taxClassKey" field="taxClassKey" label="Class" type="select" :error="$faults->fieldFor($form, 'taxClassKey')">
            <option value="" @selected($chosen === '')>As recurring items</option>
            @foreach ($classes as $class)
                <option value="{{ $class->key }}" @selected($chosen === $class->key)>{{ $class->name }}{{ $class->taxed ? '' : ' (not taxed)' }}</option>
            @endforeach
        </x-field>
        <x-field :form="$form" :faults="$faults" field="advisedBy" label="Advised by" width="long" value="" hint="Who confirmed it, such as your accountant. Needed for a taxed class." autocomplete="off" />
    </x-modal-page>
</x-layouts.admin>
