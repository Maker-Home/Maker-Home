{{--
    An event's place, as the form that makes an event and the form for its times and place both ask it
    (docs/design.md EVT-25, EVT-29; decision 26 of the events plan): a room, online with its link, or a
    line of words for a place that is no room of the organization's, and only the one fact the type takes.
    A room is whatever the organization calls a place; an event in a room holds it for every meeting.

    $form is the form's name; $values the value of each field as drawn (`place.type`, `place.roomId`,
    `place.onlineLink`, `place.words`); $rooms the rooms the API gave, or a ShownRefusal; $keptRoom the
    room the event holds already, offered even where it was retired since; $leftLabel, where not null, is
    a first choice that sends no place ("Not yet"), and with null a place must be chosen.
--}}
@use('App\ApiClient\EventPlaceType')
@use('App\Support\Api\ShownRefusal')
@php
    $refused = $faults->form === $form;
    $type = $refused ? (is_string(old('place.type')) ? old('place.type') : '') : ($values['place.type'] ?? '');
    $roomNow = $refused ? (is_string(old('place.roomId')) ? old('place.roomId') : '') : ($values['place.roomId'] ?? '');
    $offeredRooms = [];
    foreach ($rooms instanceof ShownRefusal ? [] : $rooms as $room) {
        $offeredRooms[$room->id] = $room->name;
    }
    if ($keptRoom !== null) {
        $offeredRooms[$keptRoom->id] ??= $keptRoom->name;
    }
    $types = [EventPlaceType::Room->value => 'A room', EventPlaceType::Online->value => 'Online', EventPlaceType::Elsewhere->value => 'Somewhere else'];
    if ($leftLabel !== null) {
        $types = ['' => $leftLabel, ...$types];
    }
    $roomFault = $faults->fieldFor($form, 'place.roomId');
@endphp
<div class="mb-3">
    <x-choices name="place[type]" id="{{ $form }}-placeType" label="Location" :value="$type" :choices="$types" />
    @if ($faults->fieldFor($form, 'place.type') !== null)
        <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'place.type') }}</div>
    @endif
    <div class="form-hint">An event in a room books it for every meeting, so no other event can have it then. Online and somewhere else book no room.</div>
</div>
<div class="mb-3" data-mh-shown-when="place[type]:{{ EventPlaceType::Room->value }}">
    <label class="form-label" for="{{ $form }}-place-roomId">Room</label>
    <select @class(['form-select', 'is-invalid' => $roomFault !== null]) id="{{ $form }}-place-roomId" name="place[roomId]">
        <option value="">Choose a room</option>
        @foreach ($offeredRooms as $roomId => $roomName)
            <option value="{{ $roomId }}" @selected($roomNow === $roomId)>{{ $roomName }}</option>
        @endforeach
    </select>
    @if ($roomFault !== null)
        <div class="invalid-feedback">{{ $roomFault }}</div>
    @endif
    @if ($offeredRooms === [] && ! $rooms instanceof ShownRefusal)
        <div class="form-hint">No room is set up yet. An admin who keeps the rooms creates one first.</div>
    @endif
    @if ($rooms instanceof ShownRefusal)
        <x-refusal :refusal="$rooms" />
    @endif
</div>
<div data-mh-shown-when="place[type]:{{ EventPlaceType::Online->value }}">
    @include('admin.shared.field', ['form' => $form, 'field' => 'place.onlineLink', 'name' => 'place[onlineLink]', 'label' => 'The link people join by', 'type' => 'url', 'value' => $values['place.onlineLink'] ?? '', 'hint' => 'Only admins see it here.'])
</div>
<div data-mh-shown-when="place[type]:{{ EventPlaceType::Elsewhere->value }}">
    @include('admin.shared.field', ['form' => $form, 'field' => 'place.words', 'name' => 'place[words]', 'label' => 'Location, in a few words', 'value' => $values['place.words'] ?? '', 'hint' => 'One line, for a place that is not one of the rooms, such as the venue of a fair.'])
</div>
