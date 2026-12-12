{{--
    An event's section Date and place, as the event's page draws it (docs/design.md EVT-15, EVT-8), in two
    parts, each drawn where `parts` names it:
    - `times`: while $timesOpen says the event is not over, Date and time (admin.events.dateAndTime), a row
      for each meeting, or one empty row where it has none, with how it repeats under them, worded from the
      first row's start, and for an event of a run its rule, disabled, the line of its run and All events in
      this series. Each row has its Areas under its times (admin.events.meetingAreas, EVT-25), offered from
      $areas and every area a meeting names already, shown while Location is An area. The group carries,
      under `drawn`, each meeting's id as drawn and what its areas said. An event that is over draws its
      meetings as text, a row for each, with its areas and their times.
    - `place`: while the event is not over, Location (admin.events.place), with a double booking shown as a warning at the place (admin.events.doubleBooking,
      from $refusal) and Book anyway beside its words (admin.events.saveAnyway); and for a published event the
      Reason for a move, which people read on the calendar, marked data-mh-shown-on-change
      (public/assets/formFits.js), so with script it is shown once a time or the place is changed, and with
      script off it is always shown; drawn again after a sending, it is shown. The group carries, under
      `drawn`, the place as drawn. An event that is over shows its location alone, as words, with the online
      link, which only admins see.

    Save sends the times only where they or the place changed. Each time is drawn and typed in the
    organization's zone (App\Services\Admin\OrganizationTime), and each row carries the moment it was drawn
    with, so a time sent back as drawn keeps its moment where the clocks repeat an hour. Each group is drawn
    disabled with the kit's sentence where $ownWhyOff is not null, and without it where $closed says the
    event is canceled, and nothing of it is sent.

    Where $timesSaved says the times were saved before a later call was refused, or a new event's repeat was
    refused, the rows and the place are drawn as the event holds them, the rule as sent. The rows and the
    place are drawn as typed only where they were sent back with a refusal, and otherwise from the event.
    Where the form is drawn again from what was sent with its tag (App\Support\Admin\RecordTags::keptFromSending(),
    nothing saved), the place and the meetings' ids go back under `drawn` as they were sent, so a second
    press sends only what the person changed.

    The idempotency key the repeat is sent with is not in it: it stands before the form's sections, since a
    key drawn anew is no change of a field. $event is the event as readEvent answered it, $form the form's
    name and $faults the page's faults.

    On a new event's page $event is null: `times` is the first meeting's Starts and Ends and its Areas, with
    how it repeats under them, worded from the start as it was typed ($typedStart), so one Create makes a repeating event; and
    `place` is Location as $values holds it, its empty choice saying $leftLabel, with a double booking's words
    and Book anyway beside them.
--}}
@use('App\ApiClient\EventState')
@use('App\Http\Controllers\Admin\Events\EventInput')
@use('App\Support\Admin\Events\EventWords')
@use('App\Support\Admin\Events\RepeatStart')
@use('App\Support\Admin\Events\MeetingAreaRows')
@inject('organization', 'App\Services\Admin\OrganizationTime')
@php
    $areaChoices = MeetingAreaRows::choices($areas instanceof \App\Support\Api\ShownRefusal ? [] : $areas, $event?->meetings ?? []);
@endphp
@if ($event === null)
@php
    $parts ??= ['times', 'place'];
    $refusal = $faults->refusalFor($form);
    // The Location the form is drawn with, which a meeting's Areas follow; a new event's first choice is none yet.
    $placeTypeNow = $faults->form === $form ? (is_string(old('place.type')) ? old('place.type') : '') : ($values['place.type'] ?? '');
@endphp
@if (in_array('times', $parts, true))
    <fieldset @disabled($ownWhyOff !== null || ($closed ?? false)) data-testid="eventTimes">
        @include('admin.events.dateAndTime', ['form' => $form, 'rows' => null, 'start' => $typedStart, 'ofRun' => false, 'areaChoices' => $areaChoices, 'firstAreas' => $firstAreas ?? [], 'placeTypeNow' => $placeTypeNow])
    </fieldset>
@endif
@if (in_array('place', $parts, true))
    <fieldset @disabled($ownWhyOff !== null || ($closed ?? false)) data-testid="eventPlace">
        @include('admin.events.place', ['form' => $form, 'values' => $values, 'areas' => $areas, 'leftLabel' => $leftLabel])
        @include('admin.events.doubleBooking', ['refusal' => $refusal])
        @include('admin.events.saveAnyway', ['refusal' => $refusal])
    </fieldset>
@endif
@else
@php
    $parts ??= ['times', 'place'];
    $runRanges = $event->ranges !== null && $event->ranges->thisAndFollowing !== null ? $event->ranges : null;
    $cells = ['id', 'startsAt', 'endsAt', 'shownStartsAt', 'shownEndsAt'];
    $timesTyped = $faults->form === $form && ! $timesSaved && is_array(old('meetings'));
    $rows = [];
    foreach ($timesTyped ? array_values(old('meetings')) : [] as $sent) {
        $sent = is_array($sent) ? $sent : [];
        $rows[] = [...array_map(static fn (string $cell): string => is_string($sent[$cell] ?? null) ? $sent[$cell] : '', array_combine($cells, $cells)), 'areas' => MeetingAreaRows::typed(is_array($sent['areas'] ?? null) ? $sent['areas'] : [])];
    }
    $drawnAreas = [];
    foreach ($timesTyped ? [] : $event->meetings as $meeting) {
        $meetingAreas = MeetingAreaRows::ofMeeting($meeting, $organization);
        $drawnAreas[$meeting->id] = MeetingAreaRows::signature($meetingAreas);
        $rows[] = ['id' => $meeting->id, 'startsAt' => $organization->forField($meeting->startsAt), 'endsAt' => $organization->forField($meeting->endsAt), 'shownStartsAt' => $meeting->startsAt->format(\DateTimeInterface::ATOM), 'shownEndsAt' => $meeting->endsAt->format(\DateTimeInterface::ATOM), 'areas' => $meetingAreas];
    }
    if ($timesTyped) {
        foreach ($event->meetings as $meeting) {
            $drawnAreas[$meeting->id] = MeetingAreaRows::signature(MeetingAreaRows::ofMeeting($meeting, $organization));
        }
    }
    $place = $event->place;
    $placeValues = [
        'place.type' => $place === null ? '' : ($place->type instanceof \BackedEnum ? $place->type->value : $place->type),
        'place.onlineLink' => $event->onlineLink ?? '',
        'place.words' => $place?->words ?? '',
    ];
    $ofRun = $event->firstOfRunId !== null || $event->runEndsOn !== null || $event->recurrence !== null || $runRanges !== null;
    $firstDay = $event->meetings === [] ? null : (\DateTimeImmutable::createFromFormat('!Y-m-d', $event->meetings[0]->day) ?: null);
    $typedFirst = $timesTyped && is_string(old('meetings.0.startsAt')) ? old('meetings.0.startsAt') : null;
    $start = $typedFirst !== null
        ? RepeatStart::typed($typedFirst, $organization->zone())
        : ($event->meetings === [] ? null : RepeatStart::of($event->meetings[0]->startsAt, $organization->zone()));
    $placeTyped = ! $timesSaved && is_array(old('place'));
    $timesFaults = $placeTyped ? $faults : new \App\Support\Admin\FormFaults();
    $sentDrawn = \App\Support\Admin\RecordTags::keptFromSending(request(), $form) ? old(EventInput::DRAWN) : null;
    $sentDestination = is_array($sentDrawn) && is_array($sentDrawn['place'] ?? null) ? $sentDrawn['place'] : null;
    $drawnPlace = $placeValues;
    $drawnMeetingIds = array_map(static fn ($meeting): string => $meeting->id, $event->meetings);
    if ($sentDestination !== null) {
        foreach (array_keys($placeValues) as $field) {
            $sentValue = $sentDestination[substr($field, strlen('place.'))] ?? null;
            $drawnPlace[$field] = is_string($sentValue) ? $sentValue : '';
        }
        $drawnMeetingIds = array_values(array_filter(is_array($sentDrawn[EventInput::MEETING_IDS] ?? null) ? $sentDrawn[EventInput::MEETING_IDS] : [], is_string(...)));
        $drawnAreas = array_filter(is_array($sentDrawn[EventInput::MEETING_AREAS] ?? null) ? $sentDrawn[EventInput::MEETING_AREAS] : [], is_string(...));
    }
    $placeTypeTyped = $placeTyped && $faults->form === $form ? old('place.type') : null;
    $placeTypeNow = is_string($placeTypeTyped) ? $placeTypeTyped : $placeValues['place.type'];
    $placeTypeNow = $placeTypeNow === '' ? null : $placeTypeNow;
    $isMove = $event->state === EventState::Published;
    $refusal = $faults->refusalFor($form);
@endphp
@if (in_array('times', $parts, true))
    @if ($timesOpen)
        <fieldset @disabled($ownWhyOff !== null || ($closed ?? false)) data-testid="eventTimes">
            @foreach ($drawnMeetingIds as $meetingId)
                <input type="hidden" name="{{ EventInput::DRAWN }}[{{ EventInput::MEETING_IDS }}][]" value="{{ $meetingId }}">
            @endforeach
            @foreach ($drawnAreas as $meetingId => $signature)
                <input type="hidden" name="{{ EventInput::DRAWN }}[{{ EventInput::MEETING_AREAS }}][{{ $meetingId }}]" value="{{ $signature }}">
            @endforeach
            @include('admin.events.dateAndTime', ['form' => $form, 'rows' => $rows, 'start' => $start, 'ofRun' => $ofRun, 'rule' => $event->recurrence, 'ruleDay' => $firstDay, 'areaChoices' => $areaChoices, 'placeTypeNow' => $placeTypeNow])
            @if ($ownWhyOff !== null)
                <div class="form-hint mb-3" data-testid="eventTimesNoPermission">{{ $ownWhyOff }}</div>
            @endif
        </fieldset>
    @elseif ($event->meetings !== [])
        <div data-testid="meetings">
        <x-table label="Meetings" :headings="['Meeting', 'Starts', 'Ends', 'Areas']">
            @foreach ($event->meetings as $meeting)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td><x-moment :at="$meeting->startsAt" /></td>
                    <td><x-moment :at="$meeting->endsAt" /></td>
                    <td data-testid="meetingAreasWords">{{ EventWords::meetingAreas($meeting, $organization->zone()) }}</td>
                </tr>
            @endforeach
        </x-table>
        </div>
    @endif
    @if ($event->runEndsOn !== null || $event->recurrence !== null)
        <p class="mb-0" data-testid="run">
            @if ($event->recurrence !== null)
                <span data-testid="runRule">Repeats {{ lcfirst(EventWords::recurrence($event->recurrence, $firstDay)) }}</span> ·
            @endif
            <a href="{{ route('admin.events.index', ['firstOfRunId' => $event->firstOfRunId ?? $event->id]) }}" data-testid="runEvents">All events in this series</a>
        </p>
    @endif
@endif
@if (in_array('place', $parts, true))
    @if ($timesOpen)
        <fieldset @disabled($ownWhyOff !== null || ($closed ?? false)) data-testid="eventPlace">
            @foreach ($drawnPlace as $field => $value)
                <input type="hidden" name="{{ EventInput::DRAWN }}{{ collect(explode('.', $field))->map(fn (string $part): string => '['.$part.']')->implode('') }}" value="{{ $value }}">
            @endforeach
            @include('admin.events.place', ['form' => $form, 'values' => $placeValues, 'areas' => $areas, 'leftLabel' => null, 'placeTyped' => $placeTyped])
            @include('admin.events.doubleBooking', ['refusal' => $refusal])
            @include('admin.events.saveAnyway', ['refusal' => $refusal])
            @if ($isMove)
                <div data-testid="moveReason"@if ($faults->form !== $form) data-mh-shown-on-change="meetings place"@endif>
                    <x-field :form="$form" :faults="$timesFaults" field="reason" label="Reason" type="textarea" hint="Asked where a time or the location changes. People read it on the calendar, beside the event." />
                </div>
            @endif
            @if ($ownWhyOff !== null)
                <div class="form-hint mb-3" data-testid="eventPlaceNoPermission">{{ $ownWhyOff }}</div>
            @endif
        </fieldset>
    @else
        <div data-testid="eventLocation">
            <p class="mb-0" data-testid="eventLocationWords">{{ EventWords::place($event->place) }}</p>
            @if ($event->place !== null && $event->place->type === \App\ApiClient\EventPlaceType::Online && $event->onlineLink !== null)
                <p class="mb-0 mt-2">The link, which only admins see here: <span class="text-break" data-testid="onlineLink">{{ $event->onlineLink }}</span></p>
            @endif
        </div>
    @endif
@endif
@endif
