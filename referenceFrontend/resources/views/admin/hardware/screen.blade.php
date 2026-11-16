{{--
    The form that changes what a piece of hardware shows while it waits
    (App\Http\Controllers\Admin\Hardware\ShowChangeScreen): the name of a screen the hardware knows, and up
    to $lines named lines, filled in with what it shows now. It is a form's own page (<x-modal-page>): the
    Hardware page opens it in a modal, and it is a page of its own with script off. A screen's name left
    empty with no lines clears it, and the hardware shows its own words. The words are read by whoever
    stands near.
--}}
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
    $names = array_keys($hardware->screen->values);
    $texts = array_values($hardware->screen->values);
@endphp
<x-layouts.admin title="Change what it shows" width="reading">
    <x-modal-page title="Change what it shows" id="changeScreen" testid="screenForm" save="Save what it shows" method="put"
                  :back="route('admin.hardware.index')"
                  :action="route('admin.hardware.changeScreen', ['hardwareId' => $hardware->id])"
                  :refusal="$refused">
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
    </x-modal-page>
</x-layouts.admin>
