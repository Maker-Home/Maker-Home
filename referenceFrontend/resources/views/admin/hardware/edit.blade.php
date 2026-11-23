{{--
    A piece of hardware's one Edit (App\Http\Controllers\Admin\Hardware\ShowChangeHardware), a form's own page
    (<x-modal-page>) that the Hardware page opens in a modal, whose save redraws the list in place, and a page
    of its own with script off. It carries $etag, the version tag of the piece it was drawn with
    (App\Support\Admin\RecordTags), and, in hidden fields, the name, the location ($location, as
    App\Support\Admin\LocationChoice writes it), the types it reads ($reads) and the screen of $piece as it
    stands, so that the save sends only the groups that differ from them (App\Http\Controllers\Admin\Hardware\ChangeHardware).

    Its groups: Name; Location, one choice of None and the $places, each area drawn under the one it is inside
    with its tools beneath it, with where it is now chosen, and a place the list does not hold drawn first so
    it stays chosen; Reads (admin.hardware.credentialTypeTicks); Screen, the name of a screen the hardware
    knows and up to $lines named lines, or, for a type that states its layouts ($layouts, in the catalogue's
    order; null for any other type), one select of None and each layout, and no lines. The words of the
    screen are read by whoever stands near. Changing Location or Reads asks the person to confirm it is
    them, and only where it changed.

    Reads is drawn disabled where the piece reads a type this client does not know, saying so, since the types
    go whole and that one could not go with them; a save then keeps it. Every group is drawn disabled with the
    kit's sentence where $mayManage is false, and Location also where no $places were read, for want of the
    permission to manage hardware or to see tools and areas, the place then said in words, so nothing of it is
    sent. $othersSaved says a later call of the save was refused after an earlier one saved: the line it
    holds, that the other changes were saved or that some were and the rest is to be sent again, stands above
    the fields and the refusal at its field, with what was typed.
--}}
@use('App\Http\Controllers\Admin\Hardware\ChangeHardware')
@use('App\Support\Admin\HardwareWords')
@use('App\Support\Kit\NoPermission')
@php
    $refused = $faults->refusalFor(ChangeHardware::FORM);
    $typed = $refused !== null && is_array(old()) && old() !== [];
    $sentReads = old(ChangeHardware::READS);
    $ticked = $typed ? (is_array($sentReads) ? array_values(array_filter($sentReads, is_string(...))) : []) : $reads;
    $chosen = $typed ? (string) old('location', '') : $location;
    $listed = $places === null ? [] : array_map(static fn (array $row): string => \App\Support\Admin\LocationChoice::value($row['place']->type, $row['place']->id), $places);
    $names = array_keys($piece->screen->values);
    $texts = array_values($piece->screen->values);
    $whyOff = $mayManage ? null : NoPermission::WORDS;
    $readsOff = $whyOff ?? (ChangeHardware::unknownReads($reads) === [] ? null : HardwareWords::UNKNOWN_READS);
@endphp
<x-layouts.admin title="Edit hardware" width="full">
    <x-modal-page :title="'Edit '.$piece->name" id="changeHardware" testid="hardwareEditForm" save="Save" method="patch" width="full"
                  :back="route('admin.hardware.index')"
                  :action="route('admin.hardware.change', ['hardwareId' => $piece->id])"
                  :refusal="$refused" :etag="$etag">
        <x-slot:line>Its key does not change. Changing its location or what it reads may ask you to confirm it is you.</x-slot:line>
        @if ($othersSaved)
            <div class="alert alert-info" role="status" data-testid="othersSaved">{{ $othersSaved }}</div>
        @endif
        <input type="hidden" name="{{ ChangeHardware::DRAWN_NAME }}" value="{{ $piece->name }}">
        <input type="hidden" name="{{ ChangeHardware::DRAWN_LOCATION }}" value="{{ $location }}">
        <input type="hidden" name="{{ ChangeHardware::DRAWN_READS }}" value="{{ implode(' ', $reads) }}">
        <input type="hidden" name="{{ ChangeHardware::DRAWN_SCREEN }}" value="{{ ChangeHardware::screenDrawn($piece->screen->layout, $piece->screen->values) }}">
        <div>
            <fieldset class="mb-3" @disabled($whyOff !== null) data-testid="hardwareNameGroup">
                <label class="form-label required" for="hardwareEditName">Name</label>
                <input type="text" @class(['form-control', 'is-invalid' => $refused?->concerns('name')]) id="hardwareEditName" name="name" value="{{ $typed ? old('name', $piece->name) : $piece->name }}" required maxlength="100" aria-describedby="hardwareEditNameError">
                <x-admin.field-error field="name" id="hardwareEditNameError" />
                @if ($whyOff !== null)
                    <div class="form-hint">{{ $whyOff }}</div>
                @endif
            </fieldset>
            <fieldset class="mb-3" @disabled($places === null) data-testid="hardwareLocationGroup">
                @if ($places !== null)
                    <label class="form-label" for="hardwareEditLocation">Location</label>
                    <select @class(['form-select', 'is-invalid' => $refused?->concerns('id') || $refused?->concerns('type')]) id="hardwareEditLocation" name="location" aria-describedby="hardwareEditLocationHint hardwareEditLocationError">
                        @if ($location !== '' && ! in_array($location, $listed, true))
                            <option value="{{ $location }}" @selected($chosen === $location)>{{ HardwareWords::location($piece) }}</option>
                        @endif
                        @include('admin.hardware.whereOptions', ['places' => $places, 'chosen' => $chosen])
                    </select>
                    <div class="form-hint" id="hardwareEditLocationHint">What it opens follows where it is.</div>
                    <x-admin.field-error field="id" id="hardwareEditLocationError" />
                @else
                    <span class="form-label d-block">Location</span>
                    <p class="mb-1" data-testid="hardwareEditLocationWords">{{ HardwareWords::location($piece) }}</p>
                    <div class="form-hint">{{ NoPermission::WORDS }}</div>
                @endif
            </fieldset>
            <fieldset @disabled($readsOff !== null) data-testid="hardwareReadsGroup">
                @include('admin.hardware.credentialTypeTicks', ['ticked' => $ticked, 'refused' => $refused, 'idPrefix' => 'hardwareEdit'])
                @if ($readsOff !== null)
                    <div class="form-hint mb-3">{{ $readsOff }}</div>
                @endif
            </fieldset>
        </div>
        <fieldset @disabled($whyOff !== null) data-testid="hardwareScreenGroup">
            @if ($layouts !== null)
                @php($layoutChosen = $typed ? (string) old('layout', '') : $piece->screen->layout)
                <div class="mb-3">
                    <label class="form-label" for="screenLayout">Screen</label>
                    <select @class(['form-select', 'is-invalid' => $refused?->concerns('layout') || $refused?->concerns('values')]) id="screenLayout" name="layout" aria-describedby="screenLayoutHint screenLayoutError screenLinesError">
                        <option value="" @selected($layoutChosen === '')>{{ HardwareWords::layout('') }}</option>
                        @foreach ($layouts as $layout)
                            <option value="{{ $layout->value }}" @selected($layoutChosen === $layout->value)>{{ HardwareWords::layout($layout) }}</option>
                        @endforeach
                    </select>
                    <div class="form-hint" id="screenLayoutHint">What it shows. Whoever stands near can read it.</div>
                    <x-admin.field-error field="layout" id="screenLayoutError" />
                    <x-admin.field-error field="values" id="screenLinesError" />
                </div>
            @else
                <div class="mb-3">
                    <label class="form-label" for="screenLayout">Screen</label>
                    <input type="text" @class(['form-control', 'is-invalid' => $refused?->concerns('layout')]) id="screenLayout" name="layout" value="{{ $typed ? old('layout', '') : $piece->screen->layout }}" maxlength="32" aria-describedby="screenLayoutHint screenLayoutError">
                    <div class="form-hint" id="screenLayoutHint">The name of a screen the hardware knows, such as welcome. Leave it empty, with no lines, for the hardware's default screen.</div>
                    <x-admin.field-error field="layout" id="screenLayoutError" />
                </div>
                <fieldset class="mb-3" @if ($refused?->concerns('values')) aria-describedby="screenLinesError" @endif>
                    <legend class="form-label">Lines</legend>
                    @for ($line = 0; $line < $lines; $line++)
                        <div class="row g-2 mb-2">
                            <div class="col-5">
                                <label class="form-label visually-hidden" for="lineName{{ $line }}">Name of line {{ $line + 1 }}</label>
                                <input type="text" class="form-control" id="lineName{{ $line }}" name="lineName{{ $line }}" value="{{ $typed ? old('lineName'.$line, '') : ($names[$line] ?? '') }}" maxlength="32" placeholder="heading">
                            </div>
                            <div class="col-7">
                                <label class="form-label visually-hidden" for="lineText{{ $line }}">Words of line {{ $line + 1 }}</label>
                                <input type="text" class="form-control" id="lineText{{ $line }}" name="lineText{{ $line }}" value="{{ $typed ? old('lineText'.$line, '') : ($texts[$line] ?? '') }}" maxlength="100">
                            </div>
                        </div>
                    @endfor
                    <div class="form-hint">The words it shows while it waits. Each line has a name the screen knows, such as heading or note, and up to 100 characters of plain words. Whoever stands near can read them, so nothing about a person and nothing that is a key, a code or a password belongs here.</div>
                    <x-admin.field-error field="values" id="screenLinesError" />
                </fieldset>
            @endif
            @if ($whyOff !== null)
                <div class="form-hint mb-3">{{ $whyOff }}</div>
            @endif
        </fieldset>
    </x-modal-page>
</x-layouts.admin>
