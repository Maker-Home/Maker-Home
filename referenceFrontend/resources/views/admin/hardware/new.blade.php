{{--
    The form that adds a piece of hardware (App\Http\Controllers\Admin\Hardware\ShowAddHardware): its name,
    its type ($types, each named in words), where it is located, of the $tools and the $areas or none, with
    $location chosen to start with where a tool's or an area's page opened it, and the shop it is added for,
    of the $shops or none. It is a form's own page (<x-modal-page>): the Hardware page
    opens it in a modal, and it is a page of its own with script off. Its set-up code is never shown here,
    nor in the modal: adding asks a reauthentication each time, which closes the modal, and the code is shown
    on the whole page that answers the dialog. $idempotencyKey is the key the form sends, so a second
    press adds nothing more.
--}}
@use('App\Support\Admin\HardwareWords')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\LocationChoice')
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
    $chosen = (string) old('type', $types[0]->value);
    $at = (string) old('location', $location);
    $shopChosen = (string) old('shopId', '');
@endphp
<x-layouts.admin title="Add hardware" width="reading">
    <x-modal-page title="Add hardware" id="addHardware" testid="hardwareForm" save="Add it"
                  :back="route('admin.hardware.index')"
                  :action="route('admin.hardware.add')"
                  :refusal="$refused">
        <x-slot:line>You may be asked to confirm it is you. Its set-up code is shown once, on the next page.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <div class="mb-3">
            <label class="form-label required" for="hardwareName">Name</label>
            <input type="text" @class(['form-control', 'is-invalid' => $refused?->concerns('name')]) id="hardwareName" name="name" value="{{ old('name', '') }}" required maxlength="100" aria-describedby="hardwareNameHint hardwareNameError">
            <div class="form-hint" id="hardwareNameHint">What people call it, such as Laser 1 or Front door.</div>
            <x-admin.field-error field="name" id="hardwareNameError" />
        </div>
        <fieldset class="mb-3" @if ($refused?->concerns('type')) aria-describedby="hardwareTypeError" @endif>
            <legend class="form-label required">Type</legend>
            @foreach ($types as $type)
                <label class="form-check">
                    <input class="form-check-input" type="radio" name="type" value="{{ $type->value }}" @checked($chosen === $type->value)>
                    <span class="form-check-label">{{ HardwareWords::type($type) }}</span>
                </label>
            @endforeach
            <x-admin.field-error field="type" id="hardwareTypeError" />
        </fieldset>
        <div class="mb-3">
            <label class="form-label" for="hardwareLocation">Location</label>
            <select @class(['form-select', 'is-invalid' => $refused?->concerns('location.id')]) id="hardwareLocation" name="location" aria-describedby="hardwareLocationHint">
                <option value="">None</option>
                @if ($tools !== [])
                    <optgroup label="Tools">
                        @foreach ($tools as $tool)
                            <option value="{{ LocationChoice::value($tool->type, $tool->id) }}" @selected($at === LocationChoice::value($tool->type, $tool->id))>{{ $tool->name }}</option>
                        @endforeach
                    </optgroup>
                @endif
                @if ($areas !== [])
                    <optgroup label="Areas">
                        @foreach ($areas as $area)
                            <option value="{{ LocationChoice::value($area->type, $area->id) }}" @selected($at === LocationChoice::value($area->type, $area->id))>{{ $area->name }}</option>
                        @endforeach
                    </optgroup>
                @endif
            </select>
            <div class="form-hint" id="hardwareLocationHint">The tool or area it is at. It can be moved later.</div>
            <x-admin.field-error field="location.id" id="hardwareLocationError" />
        </div>
        <div class="mb-3">
            <label class="form-label" for="hardwareShop">Shop</label>
            <select @class(['form-select', 'is-invalid' => $refused?->concerns('shopId')]) id="hardwareShop" name="shopId" aria-describedby="hardwareShopHint">
                <option value="">None</option>
                @foreach ($shops as $shop)
                    <option value="{{ $shop->id }}" @selected($shopChosen === $shop->id)>{{ $shop->name }}</option>
                @endforeach
            </select>
            <div class="form-hint" id="hardwareShopHint">For hardware located nowhere: the shop whose steward looks after it. Located hardware belongs to its location's shop.</div>
            <x-admin.field-error field="shopId" id="hardwareShopError" />
        </div>
    </x-modal-page>
</x-layouts.admin>
