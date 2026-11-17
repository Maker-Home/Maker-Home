{{--
    The form that adds a tool or an area, or edits one (App\Http\Controllers\Admin\Places\ShowPlaceForm,
    ACC-29, D284, D285): $type says which, $place is the one edited or null for a new one, and $areas the
    areas the person may see that are not retired, drawn as their tree. A tool's Area starts at None. An
    area's Inside starts at Nothing, for a building or a site, and its address is its own, left empty to
    take the address above. $idempotencyKey is a new one's key. It is a form's own page (<x-modal-page>):
    the list opens it in a modal, and it is a page of its own with script off.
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
    $areaChosen = (string) ($again ? old('areaId', '') : ($place?->area?->id ?? ''));
    $address = $place?->ownAddress();
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" id="place" testid="placeForm" :save="$place === null ? 'Add it' : 'Save'" :method="$place === null ? 'post' : 'patch'"
                  :back="route($routes.'index')" :action="$place === null ? route($routes.'add') : route($routes.'change', ['placeId' => $place->id])"
                  :refusal="$refused">
        <x-slot:line>Name it the way people here call it, so they know where to go.</x-slot:line>
        @if ($idempotencyKey !== null)
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @endif
        @include('admin.shared.field', ['form' => SavePlace::FORM, 'field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off', 'value' => $place?->name, 'hint' => $tools ? 'Such as Laser cutter or Table saw.' : 'Such as Main building, Wood shop or Wood room.'])
        @if ($tools)
            <div class="mb-3">
                <label class="form-label" for="placeArea">Area</label>
                <select @class(['form-select', 'is-invalid' => $refused?->concerns('areaId')]) id="placeArea" name="areaId" aria-describedby="placeAreaHint">
                    <option value="">None</option>
                    @include('admin.places.areaOptions', ['rows' => $areas, 'chosen' => $areaChosen])
                </select>
                <div class="form-hint" id="placeAreaHint">That area's steward looks after it. With none, only a system admin does.</div>
                <x-admin.field-error field="areaId" id="placeAreaError" />
            </div>
        @else
            <input type="hidden" name="drawnAreaId" value="{{ $place?->area?->id ?? '' }}">
            <div class="mb-3">
                <label class="form-label" for="placeInside">Inside</label>
                <select @class(['form-select', 'is-invalid' => $refused?->concerns('parentId')]) id="placeInside" name="areaId" aria-describedby="placeInsideHint">
                    <option value="">Nothing: a building or a site</option>
                    @include('admin.places.areaOptions', ['rows' => $areas, 'chosen' => $areaChosen])
                </select>
                <div class="form-hint" id="placeInsideHint">That area's steward looks after this one too.</div>
                <x-admin.field-error field="parentId" id="placeInsideError" />
            </div>
            <fieldset class="mb-3" data-testid="placeAddressFields">
                <legend class="form-label">Address</legend>
                <p class="form-hint">Leave empty to use the address of the area it is inside.</p>
                @for ($line = 0; $line < SavePlace::ADDRESS_LINES; $line++)
                    @include('admin.shared.field', ['form' => SavePlace::FORM, 'field' => 'address.lines.'.$line, 'name' => 'address[lines]['.$line.']', 'label' => 'Address line '.($line + 1), 'autocomplete' => 'off', 'value' => $address->lines[$line] ?? ''])
                @endfor
                @include('admin.shared.field', ['form' => SavePlace::FORM, 'field' => 'address.city', 'name' => 'address[city]', 'label' => 'City', 'autocomplete' => 'off', 'value' => $address?->city ?? ''])
                @include('admin.shared.field', ['form' => SavePlace::FORM, 'field' => 'address.region', 'name' => 'address[region]', 'label' => 'State or region', 'autocomplete' => 'off', 'value' => $address?->region ?? ''])
                @include('admin.shared.field', ['form' => SavePlace::FORM, 'field' => 'address.postalCode', 'name' => 'address[postalCode]', 'label' => 'Postal code', 'autocomplete' => 'off', 'value' => $address?->postalCode ?? ''])
                @include('admin.shared.field', ['form' => SavePlace::FORM, 'field' => 'address.country', 'name' => 'address[country]', 'label' => 'Country', 'autocomplete' => 'off', 'hint' => 'Two letters, such as US.', 'value' => $address?->country ?? ''])
            </fieldset>
        @endif
    </x-modal-page>
</x-layouts.admin>
