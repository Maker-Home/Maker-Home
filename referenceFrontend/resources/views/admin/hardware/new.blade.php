{{--
    The form that adds a piece of hardware (App\Http\Controllers\Admin\Hardware\ShowAddHardware): its name
    and its kind ($kinds, each named in words). It is a form's own page (<x-modal-page>): the Hardware page
    opens it in a modal, and it is a page of its own with script off. Its set-up code is never shown here,
    nor in the modal: adding asks a fresh proof each time, which closes the modal, and the code is shown
    on the whole page that answers the dialog. $idempotencyKey is the key the form sends, so a second
    press adds nothing more.
--}}
@use('App\Support\Admin\HardwareWords')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
    $chosen = (string) old('kind', $kinds[0]->value);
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
        <fieldset class="mb-3" @if ($refused?->concerns('kind')) aria-describedby="hardwareKindError" @endif>
            <legend class="form-label required">Type</legend>
            @foreach ($kinds as $kind)
                <label class="form-check">
                    <input class="form-check-input" type="radio" name="kind" value="{{ $kind->value }}" @checked($chosen === $kind->value)>
                    <span class="form-check-label">{{ HardwareWords::kind($kind) }}</span>
                </label>
            @endforeach
            <x-admin.field-error field="kind" id="hardwareKindError" />
        </fieldset>
    </x-modal-page>
</x-layouts.admin>
