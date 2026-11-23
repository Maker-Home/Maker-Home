{{--
    The form that adds a tool or an area, or a tool's or an area's one Edit (App\Http\Controllers\Admin\Places\
    ShowPlaceForm, ACC-29, ACC-16, AGE-4, D284, D285): $type says which, $place is the one edited or null for a
    new one, and $areas the areas the person may see that are not retired, drawn as their tree. A tool's Area
    starts at None, and after it come its Session, On and off or On only, and its Time limit in minutes
    (ACC-9), a new tool's at On and off and 240 minutes, an edited tool's at what it holds. An area's Inside
    starts at Nothing, for a building or a site, and its address is its own, left empty to take the address
    above. $idempotencyKey is a new one's key, and $etag an edit's version tag of the place it was drawn with
    (App\Support\Admin\RecordTags), empty for a new one.

    An edit carries $drawnFacts, what its own fields were drawn with, and draws two groups more, each with
    what it was drawn with in a hidden field inside it, so that the save sends only what changed
    (App\Http\Controllers\Admin\Places\ChangePlace): Age rules, where the read gave the lines ($drawnAgeLines),
    one row for each band, named as a course's rows name it, with the three settings as choices, each
    labelled with who it lets in or shuts out, the place's own line chosen, and under a band an area above
    holds, that area's line in force; and, for an area, Hours, where the read gave them ($drawnHours), the
    rows of admin.shared.hoursRows, the same as a plan's, with the hours as they now stand said above them
    after a save over another change. An area's groups say that they hold for everything inside it.
    Changing either may ask the person to confirm it is them, and only where it changed. Each group is drawn
    disabled with the kit's sentence where $mayManage says the person may not manage the place, so nothing
    of it is sent. A refusal of one band or one period is drawn beside its row. $othersSaved says a later call
    of the save was refused after an earlier one saved: the line that the other changes were saved stands
    above the fields and the refusal at its field, with what was typed. It is a form's own page
    (<x-modal-page>): the list and the place's page open it in a modal, and it is a page of its own with
    script off; an edit is full width.
--}}
@use('App\ApiClient\HardwareLocationType')
@use('App\ApiClient\RefusalCode')
@use('App\Http\Controllers\Admin\Courses\CourseWords')
@use('App\Http\Controllers\Admin\Places\ChangePlace')
@use('App\Http\Controllers\Admin\Places\SavePlace')
@use('App\Support\Admin\HoursWords')
@use('App\Support\Admin\PlaceAgeWords')
@use('App\Support\Admin\SeveralCallSave')
@use('App\Support\Kit\NoPermission')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\PlaceWords')
@use('App\Support\Admin\ToolSessionWords')
@use('App\ApiClient\ToolSessionMode')
@php
    $routes = PlaceWords::routes($type);
    $tools = $type === HardwareLocationType::Tool;
    $refused = $faults->refusalFor(SavePlace::FORM);
    $again = $faults->form === SavePlace::FORM;
    $areaChosen = (string) ($again ? old('areaId', $place?->area?->id ?? '') : ($place?->area?->id ?? ''));
    $address = $place?->ownAddress();
    $drawnMode = $place?->sessionMode;
    $modeDrawn = $drawnMode instanceof \BackedEnum ? $drawnMode->value : ($drawnMode ?? ToolSessionMode::OnAndOff->value);
    $modeChosen = (string) ($again ? old(SavePlace::SESSION_MODE, $modeDrawn) : $modeDrawn);
    $drawnMinutes = $place?->sessionSeconds === null ? ToolSessionWords::NEW_MINUTES : intdiv($place->sessionSeconds, 60);
    $minutes = $again ? old(SavePlace::SESSION_MINUTES, (string) $drawnMinutes) : (string) $drawnMinutes;
    $width = $place === null ? 'reading' : 'full';
    $whyOff = $mayManage ? null : NoPermission::WORDS;
    $sentLines = $again ? old(ChangePlace::AGE_LINES) : null;
    $minutes = is_scalar($minutes) ? (string) $minutes : '';
@endphp
<x-layouts.admin :title="$title" :width="$width">
    <x-modal-page :title="$title" id="place" testid="placeForm" :save="$place === null ? 'Add it' : 'Save'" :method="$place === null ? 'post' : 'patch'" :width="$width"
                  :back="route($routes.'index')" :action="$place === null ? route($routes.'add') : route($routes.'change', ['placeId' => $place->id])"
                  :refusal="$refused" :etag="$etag">
        <x-slot:line>Name it the way people here call it, so they know where to go.@if ($place !== null) Changing its age rules{{ $tools ? '' : ' or its hours' }} may ask you to confirm it is you.@endif</x-slot:line>
        @if ($othersSaved)
            <div class="alert alert-info" role="status" data-testid="othersSaved">{{ SeveralCallSave::OTHERS_SAVED }}</div>
        @endif
        @if ($drawnFacts !== null)
            <input type="hidden" name="{{ ChangePlace::DRAWN_FACTS }}" value="{{ $drawnFacts }}">
        @endif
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
            <fieldset class="mb-3" data-testid="placeSessionFields" aria-describedby="placeSessionHint">
                <legend class="form-label">Session</legend>
                @foreach ([ToolSessionMode::OnAndOff->value => 'On and off', ToolSessionMode::OnOnly->value => 'On only'] as $modeValue => $modeWords)
                    <label class="form-check">
                        <input class="form-check-input" type="radio" name="{{ SavePlace::SESSION_MODE }}" value="{{ $modeValue }}" @checked($modeChosen === $modeValue) data-testid="placeSessionMode">
                        <span class="form-check-label">{{ $modeWords }}</span>
                    </label>
                @endforeach
                <x-admin.field-error field="sessionMode" id="placeSessionModeError" />
            </fieldset>
            <div class="mb-3">
                <label class="form-label" for="placeSessionMinutes">Time limit</label>
                <div class="input-group">
                    <input type="number" min="{{ ToolSessionWords::LEAST_MINUTES }}" max="{{ ToolSessionWords::MOST_MINUTES }}" step="1" inputmode="numeric" @class(['form-control', 'is-invalid' => $refused?->concerns(SavePlace::SESSION_SECONDS)])
                           id="placeSessionMinutes" name="{{ SavePlace::SESSION_MINUTES }}" value="{{ $minutes }}" aria-describedby="placeSessionHint placeSessionMinutesError">
                    <span class="input-group-text">minutes</span>
                </div>
                <div class="form-hint" id="placeSessionHint">On and off: the member scans off or presses Done. On only: it switches off by itself; scanning again starts the time over.</div>
                <x-admin.field-error :field="SavePlace::SESSION_SECONDS" id="placeSessionMinutesError" />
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
        @if ($drawnAgeLines !== null)
            <fieldset class="mb-3" @disabled($whyOff !== null) data-testid="placeAgeLinesGroup">
                <legend class="form-label">Age rules</legend>
                @if ($whyOff !== null)
                    <div class="form-hint mb-2" data-testid="placeAgeLinesNoPermission">{{ $whyOff }}</div>
                @elseif (! $tools)
                    <div class="form-hint mb-2">These rules hold for every tool and area inside {{ $place->name }}.</div>
                @endif
                <input type="hidden" name="{{ ChangePlace::DRAWN_AGE_LINES }}" value="{{ $drawnAgeLines }}">
                @foreach ($place->ageLines ?? [] as $band)
                    @php
                        $at = $band->fromAge;
                        $chosen = is_array($sentLines) && is_string($sentLines[$at][ChangePlace::LINE] ?? null) ? $sentLines[$at][ChangePlace::LINE] : PlaceAgeWords::value($band->line);
                        $fault = $faults->fieldFor(SavePlace::FORM, ChangePlace::AGE_LINES.'.'.$at.'.fromAge') ?? $faults->fieldFor(SavePlace::FORM, ChangePlace::AGE_LINES.'.'.$at.'.'.ChangePlace::LINE);
                        $bandName = CourseWords::band($band->fromAge, $band->untilAge);
                    @endphp
                    <div class="mb-3" data-testid="ageLineRow">
                        <div class="form-label" aria-hidden="true">{{ $bandName }}</div>
                        <x-choices :name="ChangePlace::AGE_LINES.'['.$at.']['.ChangePlace::LINE.']'" :id="SavePlace::FORM.'-band-'.$at" :label="$bandName" :choices="PlaceAgeWords::CHOICES" :value="$chosen" stacked data-testid="ageLineChoices" />
                        @if ($band->lineInForceFrom !== null)
                            <div class="form-hint" data-testid="ageLineFromAbove">{{ $band->lineInForceFrom->name }} sets “{{ PlaceAgeWords::inForce($band->lineInForce) }}” for this age, which holds here whatever is chosen.</div>
                        @endif
                        @if ($fault !== null)
                            <div class="invalid-feedback d-block" data-testid="ageLineFault">{{ $fault }}</div>
                        @endif
                    </div>
                @endforeach
            </fieldset>
        @endif
        @if (! $tools && $drawnHours !== null)
            <fieldset class="mb-3" @disabled($whyOff !== null) data-testid="placeHoursGroup">
                <legend class="form-label">Hours</legend>
                @if ($whyOff !== null)
                    <div class="form-hint mb-2" data-testid="placeHoursNoPermission">{{ $whyOff }}</div>
                @else
                    <div class="form-hint mb-2">These hours hold for every tool and area inside {{ $place->name }}.</div>
                @endif
                <input type="hidden" name="{{ ChangePlace::DRAWN_HOURS }}" value="{{ $drawnHours }}">
                @if ($refused?->knownCode() === RefusalCode::ChangedSinceRead)
                    <p data-testid="hoursNow">Current hours: {{ $place->hours === [] || $place->hours === null ? 'every hour' : implode('; ', array_map(HoursWords::period(...), $place->hours)) }}.</p>
                @endif
                @include('admin.shared.hoursRows', ['form' => SavePlace::FORM, 'periods' => $place->hours ?? []])
            </fieldset>
        @endif
    </x-modal-page>
</x-layouts.admin>
