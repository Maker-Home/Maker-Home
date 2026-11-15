{{--
    An event's place, as the form that makes an event and the form for its times and place both ask it
    (docs/design.md EVT-25, EVT-29; decision 26 of the events plan): a room, online with its link, or a
    line of words for a place that is no room of the organization's, and only the one fact the kind takes.
    A room is whatever the organization calls a place; an event in a room holds it for every meeting.

    $form is the form's name; $values the value of each field as drawn (`place.kind`, `place.roomId`,
    `place.onlineLink`, `place.words`); $rooms the rooms the API gave, or a ShownRefusal; $keptRoom the
    room the event holds already, offered even where it was retired since; $leftLabel, where not null, is
    a first choice that sends no place ("Not yet"), and with null a place must be chosen.
--}}
@use('App\ApiClient\EventPlaceKind')
@use('App\Support\Api\ShownRefusal')
@php
    $refused = $faults->form === $form;
    $kind = $refused ? (is_string(old('place.kind')) ? old('place.kind') : '') : ($values['place.kind'] ?? '');
    $roomNow = $refused ? (is_string(old('place.roomId')) ? old('place.roomId') : '') : ($values['place.roomId'] ?? '');
    $offeredRooms = [];
    foreach ($rooms instanceof ShownRefusal ? [] : $rooms as $room) {
        $offeredRooms[$room->id] = $room->name;
    }
    if ($keptRoom !== null) {
        $offeredRooms[$keptRoom->id] ??= $keptRoom->name;
    }
    $kinds = [EventPlaceKind::Room->value => 'A room', EventPlaceKind::Online->value => 'Online', EventPlaceKind::Elsewhere->value => 'Somewhere else'];
    if ($leftLabel !== null) {
        $kinds = ['' => $leftLabel, ...$kinds];
    }
    $roomFault = $faults->fieldFor($form, 'place.roomId');
@endphp
<div class="mb-3">
    <x-choices name="place[kind]" id="{{ $form }}-placeKind" label="Where it is" :value="$kind" :choices="$kinds" />
    @if ($faults->fieldFor($form, 'place.kind') !== null)
        <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'place.kind') }}</div>
    @endif
    <div class="form-hint">An event in a room holds it for every meeting, so no other event can have it then. Online and somewhere else hold no room.</div>
</div>
<div class="mb-3" data-mh-shown-when="place[kind]:{{ EventPlaceKind::Room->value }}">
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
        <div class="form-hint">No room is set up yet. An admin who keeps the rooms makes one first.</div>
    @endif
    @if ($rooms instanceof ShownRefusal)
        <x-refusal :refusal="$rooms" />
    @endif
</div>
<div data-mh-shown-when="place[kind]:{{ EventPlaceKind::Online->value }}">
    @include('admin.shared.field', ['form' => $form, 'field' => 'place.onlineLink', 'name' => 'place[onlineLink]', 'label' => 'The link people join by', 'type' => 'url', 'value' => $values['place.onlineLink'] ?? '', 'hint' => 'Only admins see it here.'])
</div>
<div data-mh-shown-when="place[kind]:{{ EventPlaceKind::Elsewhere->value }}">
    @include('admin.shared.field', ['form' => $form, 'field' => 'place.words', 'name' => 'place[words]', 'label' => 'Where, in a few words', 'value' => $values['place.words'] ?? '', 'hint' => 'One line, for a place that is not one of the rooms, such as the venue of a fair.'])
</div>
