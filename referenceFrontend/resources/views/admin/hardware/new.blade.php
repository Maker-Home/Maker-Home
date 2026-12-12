{{--
    The form that adds a piece of hardware (App\Http\Controllers\Admin\Hardware\ShowAddHardware): its name,
    its type ($types, each named in words), and where it is, one choice of the $places, each area drawn
    under the one it is inside with its tools beneath it, or none, with $location chosen to start with where
    a tool's or an area's page opened it. The area it belongs to follows from where it is. It is a form's own page (<x-modal-page>): the Hardware page
    opens it in a modal, whose save redraws the list in place with the new piece and its Set up, and it is
    a page of its own with script off. Reads ticks the types of credential it
    reads, AddHardware::STARTING_TICKS to start, and they are sent only where the person changed them. A
    tick and a place that the type chosen does not fit are disabled while it is chosen, as a legacy reader
    reads access cards alone and is located at an area alone. $idempotencyKey is the key the form sends,
    so a second press adds nothing more.
--}}
@use('App\Http\Controllers\Admin\Hardware\AddHardware')
@use('App\Http\Controllers\Admin\Hardware\ChangeHardware')
@use('App\Support\Admin\HardwareWords')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
    $chosen = (string) old('type', $types[0]->value);
    $at = (string) old('location', $location);
    $sent = old(ChangeHardware::READS);
    $reads = old('name') !== null
        ? (is_array($sent) ? array_values(array_filter($sent, is_string(...))) : [])
        : AddHardware::STARTING_TICKS;
@endphp
<x-layouts.admin title="Add hardware" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page operation="addHardware" title="Add hardware" id="addHardware" testid="hardwareForm" save="Add it"
                  :back="route('admin.hardware.index')"
                  :action="route('admin.hardware.add')"
                  :refusal="$refused">
        <x-slot:line>You may be asked to confirm it is you. Once it is added, Set up gives it its key.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <x-field field="name" id="hardwareName" label="Name" width="medium" :value="old('name', '')" required maxlength="100" :error="$refused?->fields['name'] ?? null" hint="What people call it, such as Laser 1 or Front door." />
        <x-choices class="mb-3" name="type" id="hardwareType" label="Type" required stacked :hide-label="false" :value="$chosen"
                   :choices="collect($types)->mapWithKeys(static fn (\App\ApiClient\HardwareType $type): array => [$type->value => HardwareWords::type($type)])->all()" :error="$refused?->fields['type'] ?? null" />
        @include('admin.hardware.credentialTypeTicks', ['ticked' => $reads, 'refused' => $refused, 'idPrefix' => 'hardware', 'typeChosen' => $chosen])
        <x-field field="location" id="hardwareLocation" label="Location" type="select" hint="The area it is in, or the tool it is on. It can be moved later." :error="$refused?->fields['location.id'] ?? null">
            @include('admin.hardware.whereOptions', ['places' => $places, 'chosen' => $at, 'fitType' => true, 'typeChosen' => $chosen])
        </x-field>
    </x-modal-page>
</x-layouts.admin>
