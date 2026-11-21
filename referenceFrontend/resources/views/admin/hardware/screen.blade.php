{{--
    The form that changes what a piece of hardware shows while it waits
    (App\Http\Controllers\Admin\Hardware\ShowChangeScreen): the name of a screen the hardware knows, and up
    to $lines named lines, filled in with what it shows now. It carries the piece's version tag as it was read (App\Support\Admin\RecordTags). It is a form's own page (<x-modal-page>): the
    Hardware page opens it in a modal, and it is a page of its own with script off. A screen's name left
    empty with no lines clears it, and the hardware shows its default screen. The words are read by whoever
    stands near. For a type that states its layouts ($layouts, in the catalogue's order; null for any other
    type) it is one select, Screen, of None and each layout, with the present one chosen, and no lines.
--}}
@use('App\Support\Admin\HardwareWords')
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
    $names = array_keys($hardware->screen->values);
    $texts = array_values($hardware->screen->values);
@endphp
<x-layouts.admin title="Edit screen" width="reading">
    <x-modal-page title="Edit screen" id="changeScreen" testid="screenForm" save="Save screen" method="put"
                  :back="route('admin.hardware.index')"
                  :action="route('admin.hardware.changeScreen', ['hardwareId' => $hardware->id])"
                  :refusal="$refused" :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Hardware\ChangeScreen::FORM, $hardware->etag)">
        @if ($layouts !== null)
            @php($chosen = old('layout', $hardware->screen->layout))
            <x-slot:line>Choose what {{ $hardware->name }} shows. Whoever stands near can read it.</x-slot:line>
            <div class="mb-3">
                <label class="form-label" for="screenLayout">Screen</label>
                <select @class(['form-select', 'is-invalid' => $refused?->concerns('layout') || $refused?->concerns('values')]) id="screenLayout" name="layout" aria-describedby="screenLayoutError screenLinesError">
                    <option value="" @selected($chosen === '')>{{ HardwareWords::layout('') }}</option>
                    @foreach ($layouts as $layout)
                        <option value="{{ $layout->value }}" @selected($chosen === $layout->value)>{{ HardwareWords::layout($layout) }}</option>
                    @endforeach
                </select>
                <x-admin.field-error field="layout" id="screenLayoutError" />
                <x-admin.field-error field="values" id="screenLinesError" />
            </div>
        @else
            <x-slot:line>{{ $hardware->name }} shows these words while it waits. Whoever stands near can read them, so nothing about a person and nothing that is a key, a code or a password belongs here.</x-slot:line>
            <div class="mb-3">
                <label class="form-label" for="screenLayout">Screen</label>
                <input type="text" @class(['form-control', 'is-invalid' => $refused?->concerns('layout')]) id="screenLayout" name="layout" value="{{ old('layout', $hardware->screen->layout) }}" maxlength="32" aria-describedby="screenLayoutHint screenLayoutError">
                <div class="form-hint" id="screenLayoutHint">The name of a screen the hardware knows, such as welcome. Leave it empty, with no lines, for the hardware's default screen.</div>
                <x-admin.field-error field="layout" id="screenLayoutError" />
            </div>
            <fieldset class="mb-3" @if ($refused?->concerns('values')) aria-describedby="screenLinesError" @endif>
                <legend class="form-label">Lines</legend>
                @for ($line = 0; $line < $lines; $line++)
                    <div class="row g-2 mb-2">
                        <div class="col-5">
                            <label class="form-label visually-hidden" for="lineName{{ $line }}">Name of line {{ $line + 1 }}</label>
                            <input type="text" class="form-control" id="lineName{{ $line }}" name="lineName{{ $line }}" value="{{ old('lineName'.$line, $names[$line] ?? '') }}" maxlength="32" placeholder="heading">
                        </div>
                        <div class="col-7">
                            <label class="form-label visually-hidden" for="lineText{{ $line }}">Words of line {{ $line + 1 }}</label>
                            <input type="text" class="form-control" id="lineText{{ $line }}" name="lineText{{ $line }}" value="{{ old('lineText'.$line, $texts[$line] ?? '') }}" maxlength="100">
                        </div>
                    </div>
                @endfor
                <div class="form-hint">Each line has a name the screen knows, such as heading or note, and up to 100 characters of plain words.</div>
                <x-admin.field-error field="values" id="screenLinesError" />
            </fieldset>
        @endif
    </x-modal-page>
</x-layouts.admin>
