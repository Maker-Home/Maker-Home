{{--
    The form that adds a tool or an area, or edits one (App\Http\Controllers\Admin\Places\ShowPlaceForm,
    ACC-29): $type says which, $place is the one edited or null for a new one, $shops the shops the person
    may see that are not retired, and for a tool $areas the areas. Shop and Area start at None. An area
    has a box for an outside door. $idempotencyKey is a new one's key. It is a form's own page
    (<x-modal-page>): the list opens it in a modal, and it is a page of its own with script off.
--}}
@use('App\ApiClient\HardwareLocationType')
@use('App\Http\Controllers\Admin\Places\SavePlace')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\PlaceWords')
@php
    $routes = PlaceWords::routes($type);
    $tools = $type === HardwareLocationType::Tool;
    $refused = $faults->refusalFor(SavePlace::FORM);
    $again = $faults->form === SavePlace::FORM;
    $shopChosen = (string) ($again ? old('shopId', '') : ($place?->shop?->id ?? ''));
    $areaChosen = (string) ($again ? old('areaId', '') : ($place?->area?->id ?? ''));
    $doorTicked = $again ? old('outsideDoor') === '1' : ($place?->outsideDoor ?? false);
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" id="place" testid="placeForm" :save="$place === null ? 'Add it' : 'Save'" :method="$place === null ? 'post' : 'patch'"
                  :back="route($routes.'index')" :action="$place === null ? route($routes.'add') : route($routes.'change', ['placeId' => $place->id])"
                  :refusal="$refused">
        <x-slot:line>Name it the way people here call it, so they know where to go.</x-slot:line>
        @if ($idempotencyKey !== null)
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @endif
        @include('admin.shared.field', ['form' => SavePlace::FORM, 'field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off', 'value' => $place?->name, 'hint' => $tools ? 'Such as Laser cutter or Table saw.' : 'Such as Front door or Wood room.'])
        <div class="mb-3">
            <label class="form-label" for="placeShop">Shop</label>
            <select @class(['form-select', 'is-invalid' => $refused?->concerns('shopId')]) id="placeShop" name="shopId" aria-describedby="placeShopHint">
                <option value="">None</option>
                @foreach ($shops as $shop)
                    <option value="{{ $shop->id }}" @selected($shopChosen === $shop->id)>{{ $shop->name }}</option>
                @endforeach
            </select>
            <div class="form-hint" id="placeShopHint">The shop steward of this shop looks after it. With none, only a system admin does.</div>
            <x-admin.field-error field="shopId" id="placeShopError" />
        </div>
        @if ($tools)
            <div class="mb-3">
                <label class="form-label" for="placeArea">Area</label>
                <select @class(['form-select', 'is-invalid' => $refused?->concerns('areaId')]) id="placeArea" name="areaId" aria-describedby="placeAreaHint">
                    <option value="">None</option>
                    @foreach ($areas as $area)
                        <option value="{{ $area->id }}" @selected($areaChosen === $area->id)>{{ $area->name }}</option>
                    @endforeach
                </select>
                <div class="form-hint" id="placeAreaHint">The room or zone it stands in.</div>
                <x-admin.field-error field="areaId" id="placeAreaError" />
            </div>
        @else
            <label class="form-check mb-3">
                <input class="form-check-input" type="checkbox" name="outsideDoor" value="1" @checked($doorTicked) data-testid="outsideDoor">
                <span class="form-check-label">Outside door</span>
                <span class="form-hint d-block">A door to outside. A scan allowed here puts a person in the building.</span>
            </label>
        @endif
    </x-modal-page>
</x-layouts.admin>
