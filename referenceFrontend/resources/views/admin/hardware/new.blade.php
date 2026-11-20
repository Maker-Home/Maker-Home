{{--
    The form that adds a piece of hardware (App\Http\Controllers\Admin\Hardware\ShowAddHardware): its name,
    its type ($types, each named in words), and where it is, one choice of the $places, each area drawn
    under the one it is inside with its tools beneath it, or none, with $location chosen to start with where
    a tool's or an area's page opened it. The area it belongs to follows from where it is. It is a form's own page (<x-modal-page>): the Hardware page
    opens it in a modal, and it is a page of its own with script off. Its set-up code is never shown on
    this form nor in the modal: the form is marked as one whose answer shows a secret once, so the browser
    sends it as an ordinary form and the code is shown on the whole page that answers, or on the one that
    answers the dialog where a recent reauthentication is asked. Reads ticks the types of credential it
    reads, AddHardware::STARTING_TICKS to start, and they are sent only where the person changed them. $idempotencyKey is the key the form sends,
    so a second press adds nothing more.
--}}
@use('App\Http\Controllers\Admin\Hardware\AddHardware')
@use('App\Http\Controllers\Admin\Hardware\SetCredentialTypes')
@use('App\Support\Admin\HardwareWords')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
    $chosen = (string) old('type', $types[0]->value);
    $at = (string) old('location', $location);
    $sent = old(SetCredentialTypes::FIELD);
    $reads = old('name') !== null
        ? (is_array($sent) ? array_values(array_filter($sent, is_string(...))) : [])
        : AddHardware::STARTING_TICKS;
@endphp
<x-layouts.admin title="Add hardware" width="reading">
    <x-modal-page title="Add hardware" id="addHardware" testid="hardwareForm" save="Add it"
                  :back="route('admin.hardware.index')"
                  :action="route('admin.hardware.add')"
                  :shown-once="true"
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
        @include('admin.hardware.credentialTypeTicks', ['ticked' => $reads, 'refused' => $refused, 'idPrefix' => 'hardware'])
        <div class="mb-3">
            <label class="form-label" for="hardwareLocation">Location</label>
            <select @class(['form-select', 'is-invalid' => $refused?->concerns('location.id')]) id="hardwareLocation" name="location" aria-describedby="hardwareLocationHint">
                @include('admin.hardware.whereOptions', ['places' => $places, 'chosen' => $at])
            </select>
            <div class="form-hint" id="hardwareLocationHint">The area it is in, or the tool it is on. It can be moved later.</div>
            <x-admin.field-error field="location.id" id="hardwareLocationError" />
        </div>
    </x-modal-page>
</x-layouts.admin>
