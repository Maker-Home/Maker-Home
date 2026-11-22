{{--
    The one form for an event's times and place (App\Http\Controllers\Admin\Events\ShowEventMeetings,
    EVT-15, EVT-8): a row for each meeting it has, which keeps the meeting's id so the meeting keeps its
    row when it moves, with Remove; $newRows empty rows for more; its place (admin.events.place); and for a
    published event the reason for the move, which people read on the calendar. Each time is drawn and
    typed in the organization's zone, through App\Services\Admin\OrganizationTime, and each row carries the
    moment it was drawn with, so a time sent back as drawn keeps its moment where the clocks repeat an
    hour. $event is the event as readEvent answered it, $areas what the
    API gave or a ShownRefusal. It is a form's own page (<x-modal-page>). A double booking is shown as a
    warning at the place, with Save anyway beside Save (admin.events.doubleBooking).
    For an event of a run, the form first asks which events take them (admin/events/rangeChoice.blade.php,
    EVT-15): This event, This and following events or All events. The button alone carries the count
    the read answered ($event->ranges), "Save" or "Save 4 events", and follows the choice by
    data-mh-shown-when.
--}}
@use('App\ApiClient\EventRange')
@use('App\ApiClient\EventState')
@use('App\ApiClient\RefusalCode')
@use('App\Http\Controllers\Admin\Events\SetEventMeetings')
@inject('organization', 'App\Services\Admin\OrganizationTime')
@php
    $form = SetEventMeetings::FORM;
    $refusal = $faults->refusalFor($form);
    $doubleBooked = $refusal?->knownCode() === RefusalCode::AreaClash;
    $refused = $faults->form === $form;
    $isMove = $event->state === EventState::Published;
    $title = $isMove ? 'Move the event' : 'Times and location';
    $kept = $refused && is_array(old('meetings')) ? array_values(old('meetings')) : [];
    $rows = [];
    foreach ($event->meetings as $meeting) {
        $rows[] = ['id' => $meeting->id, 'startsAt' => $organization->forField($meeting->startsAt), 'endsAt' => $organization->forField($meeting->endsAt), 'shownStartsAt' => $meeting->startsAt->format(\DateTimeInterface::ATOM), 'shownEndsAt' => $meeting->endsAt->format(\DateTimeInterface::ATOM)];
    }
    $count = max(count($rows) + $newRows, count($kept));
    $cell = static function (int $index, string $name) use ($refused, $kept, $rows): string {
        $value = $refused ? ($kept[$index][$name] ?? '') : ($rows[$index][$name] ?? '');

        return is_string($value) ? $value : '';
    };
    $place = $event->place;
    $values = [
        'place.type' => $place === null ? '' : ($place->type instanceof \BackedEnum ? $place->type->value : $place->type),
        'place.areaId' => $place?->area?->id ?? '',
        'place.onlineLink' => $event->onlineLink ?? '',
        'place.words' => $place?->words ?? '',
    ];
    $fault = static fn (string $field): ?string => $faults->fieldFor($form, $field);
    $runRanges = $event->ranges !== null && $event->ranges->thisAndFollowing !== null ? $event->ranges : null;
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="$title" id="eventMeetings" testid="eventMeetingsForm" :save="$isMove ? 'Move it' : ($runRanges !== null ? 'Save' : 'Save the times and location')" method="put"
                  :back="route('admin.events.show', ['eventId' => $event->id])"
                  :action="route('admin.events.setMeetings', ['eventId' => $event->id])"
                  :refusal="$doubleBooked ? null : $refusal"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), SetEventMeetings::FORM, $event->etag)"
                  :saveShownWhen="$runRanges !== null ? 'range:'.EventRange::ThisEvent->value : null">
        <x-slot:actions>
            @if ($runRanges !== null)
                @foreach ([EventRange::ThisAndFollowing->value => $runRanges->thisAndFollowing, EventRange::AllEvents->value => $runRanges->allEvents] as $range => $rangeCount)
                    @if ($rangeCount !== null && $rangeCount->events > 0)
                        <button type="submit" class="btn btn-primary" data-mh-shown-when="range:{{ $range }}" data-testid="saveRange-{{ $range }}">Save {{ $rangeCount->events === 1 ? '1 event' : $rangeCount->events.' events' }}</button>
                    @endif
                @endforeach
            @endif
            @include('admin.events.saveAnyway', ['refusal' => $refusal])
        </x-slot:actions>
        <x-slot:line>{{ $event->title }}.{{ $isMove ? ' The calendar shows that it moved, and why.' : '' }}</x-slot:line>
        @if ($runRanges !== null)
            @include('admin.events.rangeChoice', ['form' => $form, 'ranges' => $runRanges, 'nothingLeft' => 'Nothing left to move'])
        @endif
        <fieldset class="mb-3" data-testid="meetingRows">
            <legend class="form-label">Meetings</legend>
            <p class="form-hint mt-0">Each meeting of a series is a row. Leave a new row empty to add nothing. An end left empty is the start and the event's duration.</p>
            @for ($index = 0; $index < $count; $index++)
                @php
                    $id = $cell($index, 'id');
                @endphp
                <div class="border-bottom pb-2 mb-3" data-testid="meetingRow">
                    <p class="fw-medium mb-2">{{ $id === '' ? 'A new meeting' : 'Meeting '.($index + 1) }}</p>
                    @if ($id !== '')
                        <input type="hidden" name="meetings[{{ $index }}][id]" value="{{ $id }}">
                        <input type="hidden" name="meetings[{{ $index }}][shownStartsAt]" value="{{ $cell($index, 'shownStartsAt') }}">
                        <input type="hidden" name="meetings[{{ $index }}][shownEndsAt]" value="{{ $cell($index, 'shownEndsAt') }}">
                    @endif
                    <div class="row g-2">
                        @foreach (['startsAt' => 'Starts', 'endsAt' => 'Ends'] as $cellName => $label)
                            @php
                                $field = 'meetings.'.$index.'.'.$cellName;
                                $inputId = $form.'-meetings-'.$index.'-'.$cellName;
                            @endphp
                            <div class="col-12 col-sm-6">
                                <label class="form-label" for="{{ $inputId }}">{{ $label }}</label>
                                <input type="datetime-local" @class(['form-control', 'is-invalid' => $fault($field) !== null]) id="{{ $inputId }}"
                                       name="meetings[{{ $index }}][{{ $cellName }}]" value="{{ $cell($index, $cellName) }}"
                                       @if ($fault($field) !== null) aria-invalid="true" aria-describedby="{{ $inputId }}-error" @endif>
                                @if ($fault($field) !== null)
                                    <div class="invalid-feedback" id="{{ $inputId }}-error">{{ $fault($field) }}</div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                    @if ($id !== '')
                        <label class="form-check mt-2">
                            <input class="form-check-input" type="checkbox" name="meetings[{{ $index }}][remove]" value="1" @checked($cell($index, 'remove') === '1')>
                            <span class="form-check-label">Remove this meeting</span>
                        </label>
                    @endif
                </div>
            @endfor
            @if ($fault('meetings') !== null && ! $doubleBooked)
                <div class="invalid-feedback d-block">{{ $fault('meetings') }}</div>
            @endif
        </fieldset>
        @include('admin.events.place', ['form' => $form, 'values' => $values, 'areas' => $areas, 'keptArea' => $place?->area, 'leftLabel' => null])
        @include('admin.events.doubleBooking', ['refusal' => $refusal])
        @if ($isMove)
            @include('admin.shared.field', ['form' => $form, 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason', 'type' => 'textarea', 'required' => true, 'hint' => 'People read it on the calendar, beside the event.'])
        @endif
    </x-modal-page>
</x-layouts.admin>
