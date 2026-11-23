{{--
    An event's place, as the form that makes an event and the event's Edit both ask it
    (docs/design.md EVT-25, EVT-29; decision 26 of the events plan): an area, online with its link, or a
    line of words for a place that is no area of the organization's, and only the one fact the type takes.
    An area is whatever the organization calls a place; an event in an area holds it for every meeting.

    $form is the form's name; $values the value of each field as drawn (`place.type`, `place.areaId`,
    `place.onlineLink`, `place.words`); $areas the areas the API gave, or a ShownRefusal; $keptArea the
    area the event holds already, offered even where it was retired since; $leftLabel, where not null, is
    a first choice that sends no place ("Not yet"), and with null a place must be chosen. $placeTyped, where
    given false, draws the place from $values even after a refusal of the form, since what was typed of it was
    not kept or was saved; it is true where not given, so a refusal draws what was typed.
--}}
@use('App\ApiClient\EventPlaceType')
@use('App\Support\Api\ShownRefusal')
@php
    $placeFaults = ($placeTyped ?? true) ? $faults : new \App\Support\Admin\FormFaults();
    $refused = $placeFaults->form === $form;
    $type = $refused ? (is_string(old('place.type')) ? old('place.type') : '') : ($values['place.type'] ?? '');
    $areaNow = $refused ? (is_string(old('place.areaId')) ? old('place.areaId') : '') : ($values['place.areaId'] ?? '');
    $offeredAreas = [];
    foreach ($areas instanceof ShownRefusal ? [] : $areas as $area) {
        $offeredAreas[$area->id] = $area->name;
    }
    if ($keptArea !== null) {
        $offeredAreas[$keptArea->id] ??= $keptArea->name;
    }
    $types = [EventPlaceType::Area->value => 'An area', EventPlaceType::Online->value => 'Online', EventPlaceType::Elsewhere->value => 'Somewhere else'];
    if ($leftLabel !== null) {
        $types = ['' => $leftLabel, ...$types];
    }
    $areaFault = $placeFaults->fieldFor($form, 'place.areaId');
@endphp
<div class="mb-3">
    <x-choices name="place[type]" id="{{ $form }}-placeType" label="Location" :value="$type" :choices="$types" />
    @if ($placeFaults->fieldFor($form, 'place.type') !== null)
        <div class="invalid-feedback d-block">{{ $placeFaults->fieldFor($form, 'place.type') }}</div>
    @endif
    <div class="form-hint">An event in an area books it for every meeting. Online and somewhere else book no area.</div>
</div>
<div class="mb-3" data-mh-shown-when="place[type]:{{ EventPlaceType::Area->value }}">
    <label class="form-label" for="{{ $form }}-place-areaId">Area</label>
    <select @class(['form-select', 'is-invalid' => $areaFault !== null]) id="{{ $form }}-place-areaId" name="place[areaId]">
        <option value="">Choose an area</option>
        @foreach ($offeredAreas as $areaId => $areaName)
            <option value="{{ $areaId }}" @selected($areaNow === $areaId)>{{ $areaName }}</option>
        @endforeach
    </select>
    @if ($areaFault !== null)
        <div class="invalid-feedback">{{ $areaFault }}</div>
    @endif
    @if ($offeredAreas === [] && ! $areas instanceof ShownRefusal)
        <div class="form-hint">No area is set up yet. An admin who manages areas adds one first.</div>
    @endif
    @if ($areas instanceof ShownRefusal)
        <x-refusal :refusal="$areas" />
    @endif
</div>
<div data-mh-shown-when="place[type]:{{ EventPlaceType::Online->value }}">
    @include('admin.shared.field', ['form' => $form, 'field' => 'place.onlineLink', 'name' => 'place[onlineLink]', 'label' => 'The link people join by', 'type' => 'url', 'value' => $values['place.onlineLink'] ?? '', 'faults' => $placeFaults, 'hint' => 'Only admins see it here.'])
</div>
<div data-mh-shown-when="place[type]:{{ EventPlaceType::Elsewhere->value }}">
    @include('admin.shared.field', ['form' => $form, 'field' => 'place.words', 'name' => 'place[words]', 'label' => 'Location, in a few words', 'value' => $values['place.words'] ?? '', 'faults' => $placeFaults, 'hint' => 'One line, for a place that is not one of the areas, such as the venue of a fair.'])
</div>
