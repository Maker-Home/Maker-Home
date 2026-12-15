{{--
    An event's section Date and place, as the event's page draws it (docs/design.md EVT-15, EVT-8), in two
    parts, each drawn where `parts` names it:
    - `times`: while $timesOpen says the event is not over, Date and time (admin.events.dateAndTime), its
      Starts and Ends with its Areas under them (admin.events.areas, EVT-25), offered from $areas and every
      area it books already, shown while Location is An area, and how it repeats under them, worded from its
      start, and for an event of a run its rule, disabled, the line of its run and All events in this
      run. The group carries, under `drawn`, what its areas said as drawn. An event that is over draws
      its start, its end and its areas as text.
    - `place`: while the event is not over, Location (admin.events.place), with a double booking shown as a warning at the place (admin.events.doubleBooking,
      from $refusal) and Book anyway beside its words (admin.events.saveAnyway); and for a published event the
      Reason for a move, which people read on the calendar, marked data-mh-shown-on-change
      (public/assets/formFits.js), so with script it is shown once a time, an area or the place is changed,
      and with script off it is always shown; drawn again after a sending, it is shown. The group carries,
      under `drawn`, the place as drawn. An event that is over shows its location alone, as words, with the
      online link, which only admins see.

    Save sends the times, the areas and the place only where they changed. Each time is drawn and typed in
    the organization's zone (App\Services\Admin\OrganizationTime), and carries the moment it was drawn with,
    so a time sent back as drawn keeps its moment where the clocks repeat an hour. Each group is drawn
    disabled with the kit's sentence where $ownWhyOff is not null, and without it where $closed says the
    event is canceled, and nothing of it is sent.

    Where $timesSaved says the times were saved before a later call was refused, or a new event's repeat was
    refused, the times, the areas and the place are drawn as the event holds them, the rule as sent. They
    are drawn as typed only where they were sent back with a refusal, and otherwise from the event. Where
    the form is drawn again from what was sent with its tag (App\Support\Admin\RecordTags::keptFromSending(),
    nothing saved), the place and the areas go back under `drawn` as they were sent, so a second press
    sends only what the person changed.

    The idempotency key the repeat is sent with is not in it: it stands before the form's sections, since a
    key drawn anew is no change of a field. $event is the event as readEvent answered it, $form the form's
    name and $faults the page's faults.

    On a new event's page $event is null: `times` is Starts and Ends and its Areas, with how it repeats
    under them, worded from the start as it was typed ($typedStart), so one Create makes a repeating event;
    and `place` is Location as $values holds it, its empty choice saying $leftLabel, with a double booking's
    words and Book anyway beside them.
--}}
@use('App\ApiClient\EventState')
@use('App\Http\Controllers\Admin\Events\EventInput')
@use('App\Support\Admin\Events\EventWords')
@use('App\Support\Admin\Events\RepeatStart')
@use('App\Support\Admin\Events\AreaRows')
@inject('organization', 'App\Services\Admin\OrganizationTime')
@inject('clock', 'Psr\Clock\ClockInterface')
@php
    $areaChoices = AreaRows::choices($areas instanceof \App\Support\Api\ShownRefusal ? [] : $areas, $event?->areas ?? []);
@endphp
@if ($event === null)
@php
    $parts ??= ['times', 'place'];
    $refusal = $faults->refusalFor($form);
    // The Location the form is drawn with, which its Areas follow; a new event's first choice is none yet.
    $placeTypeNow = $faults->form === $form ? (is_string(old('place.type')) ? old('place.type') : '') : ($values['place.type'] ?? '');
    $typedNew = $faults->form === $form;
    $newTimes = ['shownStartsAt' => '', 'shownEndsAt' => ''];
    foreach (['startsAt', 'endsAt'] as $cell) {
        $newTimes[$cell] = $typedNew && is_string(old($cell)) ? old($cell) : '';
    }
    $newAreaRows = AreaRows::typed($typedNew && is_array(old('areas')) ? old('areas') : ($firstAreas ?? []));
@endphp
@if (in_array('times', $parts, true))
    <fieldset @disabled($ownWhyOff !== null || ($closed ?? false)) data-testid="eventTimes">
        @include('admin.events.dateAndTime', ['form' => $form, 'times' => $newTimes, 'areaRows' => $newAreaRows, 'start' => $typedStart, 'ofRun' => false, 'areaChoices' => $areaChoices, 'placeTypeNow' => $placeTypeNow])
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
    $cells = ['startsAt', 'endsAt', 'shownStartsAt', 'shownEndsAt'];
    $timesTyped = $faults->form === $form && ! $timesSaved && is_string(old('startsAt'));
    $times = $timesTyped
        ? array_map(static fn (string $cell): string => is_string(old($cell)) ? old($cell) : '', array_combine($cells, $cells))
        : ['startsAt' => $organization->forField($event->startsAt), 'endsAt' => $organization->forField($event->endsAt), 'shownStartsAt' => $event->startsAt->format(\DateTimeInterface::ATOM), 'shownEndsAt' => $event->endsAt->format(\DateTimeInterface::ATOM)];
    $areaRows = $timesTyped ? AreaRows::typed(is_array(old('areas')) ? old('areas') : []) : AreaRows::ofEvent($event, $organization);
    $drawnAreas = AreaRows::signature(AreaRows::ofEvent($event, $organization));
    $place = $event->place;
    $placeValues = [
        'place.type' => $place === null ? '' : ($place->type instanceof \BackedEnum ? $place->type->value : $place->type),
        'place.onlineLink' => $event->onlineLink ?? '',
        'place.words' => $place?->words ?? '',
    ];
    $ofRun = $event->firstOfRunId !== null || $event->runEndsOn !== null || $event->recurrence !== null || $runRanges !== null;
    $firstDay = \DateTimeImmutable::createFromFormat('!Y-m-d', $event->startsOn) ?: null;
    $start = $timesTyped
        ? RepeatStart::typed($times['startsAt'], $organization->zone())
        : RepeatStart::of($event->startsAt, $organization->zone());
    $placeTyped = ! $timesSaved && is_array(old('place'));
    $timesFaults = $placeTyped ? $faults : new \App\Support\Admin\FormFaults();
    $sentDrawn = \App\Support\Admin\RecordTags::keptFromSending(request(), $form) ? old(EventInput::DRAWN) : null;
    $sentDestination = is_array($sentDrawn) && is_array($sentDrawn['place'] ?? null) ? $sentDrawn['place'] : null;
    $drawnPlace = $placeValues;
    if ($sentDestination !== null) {
        foreach (array_keys($placeValues) as $field) {
            $sentValue = $sentDestination[substr($field, strlen('place.'))] ?? null;
            $drawnPlace[$field] = is_string($sentValue) ? $sentValue : '';
        }
        $drawnAreas = is_string($sentDrawn[EventInput::AREAS] ?? null) ? $sentDrawn[EventInput::AREAS] : '';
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
            <input type="hidden" name="{{ EventInput::DRAWN }}[{{ EventInput::AREAS }}]" value="{{ $drawnAreas }}">
            @include('admin.events.dateAndTime', ['form' => $form, 'times' => $times, 'areaRows' => $areaRows, 'start' => $start, 'ofRun' => $ofRun, 'rule' => $event->recurrence, 'ruleDay' => $firstDay, 'areaChoices' => $areaChoices, 'placeTypeNow' => $placeTypeNow])
            @if ($ownWhyOff !== null)
                <div class="form-hint mb-3" data-testid="eventTimesNoPermission">{{ $ownWhyOff }}</div>
            @endif
        </fieldset>
    @else
        <x-facts class="mb-3" testid="eventWhen">
            <x-facts.fact label="When" :value="EventWords::when($event, $organization->zone(), $clock->now())" />
            @if (($event->areas ?? []) !== [])
                <x-facts.fact label="Areas" :value="EventWords::areas($event->areas ?? [], $organization->zone())" />
            @endif
        </x-facts>
    @endif
    @if ($event->runEndsOn !== null || $event->recurrence !== null)
        <p class="mb-0" data-testid="run">
            @if ($event->recurrence !== null)
                <span data-testid="runRule">Repeats {{ lcfirst(EventWords::recurrence($event->recurrence, $firstDay)) }}</span> ·
            @endif
            <a href="{{ route('admin.events.index', ['firstOfRunId' => $event->firstOfRunId ?? $event->id]) }}" data-testid="runEvents">All events in this run</a>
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
                <div data-testid="moveReason"@if ($faults->form !== $form) data-mh-shown-on-change="startsAt endsAt areas place"@endif>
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
