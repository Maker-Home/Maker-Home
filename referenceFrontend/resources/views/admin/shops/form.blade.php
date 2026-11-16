{{--
    The form that adds a shop or renames one (App\Http\Controllers\Admin\Shops\ShowShopForm, ACC-29): its
    name and nothing else. $shop is the shop renamed, or null for a new one, whose form carries
    $idempotencyKey. It is a form's own page (<x-modal-page>): the list opens it in a modal, and it is a
    page of its own with script off.
--}}
@use('App\Http\Controllers\Admin\Shops\SaveShop')
@use('App\Support\Admin\IdempotencyKeys')
@php($title = $shop === null ? 'Add a shop' : 'Rename the shop')
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" id="shop" testid="shopForm" :save="$shop === null ? 'Add it' : 'Save the name'" :method="$shop === null ? 'post' : 'patch'"
                  :back="route('admin.shops.index')" :action="$shop === null ? route('admin.shops.add') : route('admin.shops.change', ['shopId' => $shop->id])"
                  :refusal="$faults->refusalFor(SaveShop::FORM)">
        <x-slot:line>{{ $shop === null ? 'Name it the way members know it.' : 'Now called '.$shop->name.'.' }}</x-slot:line>
        @if ($idempotencyKey !== null)
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @endif
        @include('admin.shared.field', ['form' => SaveShop::FORM, 'field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off', 'value' => $shop?->name, 'hint' => 'Such as Wood shop or Electronics lab.'])
    </x-modal-page>
</x-layouts.admin>
