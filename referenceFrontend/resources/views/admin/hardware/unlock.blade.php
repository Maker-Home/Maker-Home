{{--
    The Unlock form (App\Http\Controllers\Admin\Hardware\ShowUnlock, HW-16). It is a form's own page
    (<x-modal-page>): the admin home's shortcut and a piece's More open it in a modal, and it is a page of its
    own with script off. Door or tool is one choice for each piece in $choices, by the name of the door or
    tool it is located at, with the piece's name beside it where a place holds more than one, and a piece
    located nowhere by its own name; one the server says cannot be unlocked now is drawn disabled with its
    few words. Opened for one piece ($fixed), that piece alone is offered and chosen. For is hours and
    minutes, an hour to start. With no door or tool to unlock, the page says so and Unlock is drawn
    disabled with the same sentence. The form carries each piece's version tag, and the one chosen is sent. The
    server asks the person to confirm it is them.
--}}
@php
    $refused = $faults->refusalFor(\App\Http\Controllers\Admin\Hardware\Unlock::FORM);
    $open = array_keys(array_filter($choices, static fn (array $choice): bool => $choice['off'] === null));
    $chosen = (string) old('hardwareId', $fixed ?? ($open[0] ?? ''));
    $off = array_keys(array_filter($choices, static fn (array $choice): bool => $choice['off'] !== null));
    $hints = array_filter(array_map(static fn (array $choice): ?string => $choice['off'], $choices));
    $nothing = 'There is no door or tool to unlock.';
@endphp
<x-layouts.admin title="Unlock" width="reading">
    <x-modal-page operation="unlockHardware" title="Unlock" id="unlockHardware" testid="unlockForm" save="Unlock" method="post"
                  :back="$fixed === null ? route('admin.home') : route('admin.hardware.show', ['hardwareId' => $fixed, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])"
                  :action="route('admin.hardware.unlock', \App\Support\Admin\Lists\OpenedFrom::kept(request()))" :refusal="$refused" :save-disabled="$choices === [] ? $nothing : null">
        <x-slot:line>Up to 8 hours. Anyone can use it until then, and nobody is recorded. You may be asked to confirm it is you.</x-slot:line>
        @if ($fixed !== null)
            <input type="hidden" name="fixed" value="{{ $fixed }}">
            @foreach (\App\Support\Admin\Lists\OpenedFrom::kept(request()) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        @endif
        @foreach ($choices as $pieceId => $choice)
            <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Hardware\Unlock::FORM, $choice['etag'], (string) $pieceId)" :of="(string) $pieceId" />
        @endforeach
        @if ($choices === [])
            <p class="mb-3" data-testid="unlockNothing">{{ $nothing }}</p>
        @else
            <x-choices class="mb-3" name="hardwareId" id="unlockChoice" label="Door or tool" required stacked :hide-label="false" :value="$chosen" testid="unlockChoice"
                       :choices="array_map(static fn (array $choice): string => $choice['label'], $choices)" :disabled-choices="$off" :hints="$hints"
                       :error="$refused?->fields['hardwareId'] ?? null" />
        @endif
        <fieldset class="mb-3">
            <legend class="form-label required">For</legend>
            <x-field-row>
                <x-field field="hours" id="unlockHours" label="Hours" type="number" width="short" min="0" max="8" step="1" :value="old('hours', '1')" :error="$refused?->fields['seconds'] ?? null" />
                <x-field field="minutes" id="unlockMinutes" label="Minutes" type="number" width="short" min="0" max="59" step="1" :value="old('minutes', '0')" />
            </x-field-row>
        </fieldset>
    </x-modal-page>
</x-layouts.admin>
