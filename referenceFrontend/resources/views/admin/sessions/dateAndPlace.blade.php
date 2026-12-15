{{--
    A session's section Date and place, as the session's page draws it (docs/design.md EVT-15, EVT-8), in two
    parts, each drawn where `parts` names it:
    - `times`: while $timesOpen says the session is not over, Date and time (admin.events.dateAndTime), its
      Starts and Ends with its Areas under them (admin.events.areas, EVT-25), offered from $areas and every
      area it books already, shown while Location is An area, and how it repeats under them, worded from its
      start, and for a session of a run its rule, disabled, the line of its run and All sessions in this
      run. The group carries, under `drawn`, what its areas said as drawn. A session that is over draws
      its start, its end and its areas as text.
    - `place`: while the session is not over, Location (admin.events.place), with a double booking shown as a warning at the place (admin.events.doubleBooking,
      from $refusal) and Book anyway beside its words (admin.events.saveAnyway); and for a published session the
      Reason for a move, which people read on the calendar, marked data-mh-shown-on-change
      (public/assets/formFits.js), so with script it is shown once a time, an area or the place is changed,
      and with script off it is always shown; drawn again after a sending, it is shown. The group carries,
      under `drawn`, the place as drawn. A session that is over shows its location alone, as words, with the
      online link, which only admins see.

    Save sends the times, the areas and the place only where they changed. Each time is drawn and typed in
    the organization's zone (App\Services\Admin\OrganizationTime), and carries the moment it was drawn with,
    so a time sent back as drawn keeps its moment where the clocks repeat an hour. Each group is drawn
    disabled with the kit's sentence where $ownWhyOff is not null, and without it where $closed says the
    session is canceled, and nothing of it is sent.

    Where $timesSaved says the times were saved before a later call was refused, or a new session's repeat was
    refused, the times, the areas and the place are drawn as the session holds them, the rule as sent. They
    are drawn as typed only where they were sent back with a refusal, and otherwise from the session. Where
    the form is drawn again from what was sent with its tag (App\Support\Admin\RecordTags::keptFromSending(),
    nothing saved), the place and the areas go back under `drawn` as they were sent, so a second press
    sends only what the person changed.

    The idempotency key the repeat is sent with is not in it: it stands before the form's sections, since a
    key drawn anew is no change of a field. $session is the session as readSession answered it, $form the form's
    name and $faults the page's faults.

    On a new session's page $session is null: `times` is Starts and Ends and its Areas, with how it repeats
    under them, worded from the start as it was typed ($typedStart), so one Create makes a repeating session;
    and `place` is Location as $values holds it, its empty choice saying $leftLabel, with a double booking's
    words and Book anyway beside them.
--}}
@use('App\ApiClient\SessionState')
@use('App\Http\Controllers\Admin\Sessions\SessionInput')
@use('App\Support\Admin\Sessions\SessionWords')
@use('App\Support\Admin\Sessions\RepeatStart')
@use('App\Support\Admin\Sessions\AreaRows')
@inject('organization', 'App\Services\Admin\OrganizationTime')
@inject('clock', 'Psr\Clock\ClockInterface')
@php
    $areaChoices = AreaRows::choices($areas instanceof \App\Support\Api\ShownRefusal ? [] : $areas, $session?->areas ?? []);
@endphp
@if ($session === null)
@php
    $parts ??= ['times', 'place'];
    $refusal = $faults->refusalFor($form);
    // The Location the form is drawn with, which its Areas follow; a new session's first choice is none yet.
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
        @include('admin.sessions.dateAndTime', ['form' => $form, 'times' => $newTimes, 'areaRows' => $newAreaRows, 'start' => $typedStart, 'ofRun' => false, 'areaChoices' => $areaChoices, 'placeTypeNow' => $placeTypeNow])
    </fieldset>
@endif
@if (in_array('place', $parts, true))
    <fieldset @disabled($ownWhyOff !== null || ($closed ?? false)) data-testid="eventPlace">
        @include('admin.sessions.place', ['form' => $form, 'values' => $values, 'areas' => $areas, 'leftLabel' => $leftLabel])
        @include('admin.sessions.doubleBooking', ['refusal' => $refusal])
        @include('admin.sessions.saveAnyway', ['refusal' => $refusal])
    </fieldset>
@endif
@else
@php
    $parts ??= ['times', 'place'];
    $runRanges = $session->ranges !== null && $session->ranges->thisAndFollowing !== null ? $session->ranges : null;
    $cells = ['startsAt', 'endsAt', 'shownStartsAt', 'shownEndsAt'];
    $timesTyped = $faults->form === $form && ! $timesSaved && is_string(old('startsAt'));
    $times = $timesTyped
        ? array_map(static fn (string $cell): string => is_string(old($cell)) ? old($cell) : '', array_combine($cells, $cells))
        : ['startsAt' => $organization->forField($session->startsAt), 'endsAt' => $organization->forField($session->endsAt), 'shownStartsAt' => $session->startsAt->format(\DateTimeInterface::ATOM), 'shownEndsAt' => $session->endsAt->format(\DateTimeInterface::ATOM)];
    $areaRows = $timesTyped ? AreaRows::typed(is_array(old('areas')) ? old('areas') : []) : AreaRows::ofEvent($session, $organization);
    $drawnAreas = AreaRows::signature(AreaRows::ofEvent($session, $organization));
    $place = $session->place;
    $placeValues = [
        'place.type' => $place === null ? '' : ($place->type instanceof \BackedEnum ? $place->type->value : $place->type),
        'place.onlineLink' => $session->onlineLink ?? '',
        'place.words' => $place?->words ?? '',
    ];
    $ofRun = $session->firstOfRunId !== null || $session->runEndsOn !== null || $session->recurrence !== null || $runRanges !== null;
    $firstDay = \DateTimeImmutable::createFromFormat('!Y-m-d', $session->startsOn) ?: null;
    $start = $timesTyped
        ? RepeatStart::typed($times['startsAt'], $organization->zone())
        : RepeatStart::of($session->startsAt, $organization->zone());
    $placeTyped = ! $timesSaved && is_array(old('place'));
    $timesFaults = $placeTyped ? $faults : new \App\Support\Admin\FormFaults();
    $sentDrawn = \App\Support\Admin\RecordTags::keptFromSending(request(), $form) ? old(SessionInput::DRAWN) : null;
    $sentDestination = is_array($sentDrawn) && is_array($sentDrawn['place'] ?? null) ? $sentDrawn['place'] : null;
    $drawnPlace = $placeValues;
    if ($sentDestination !== null) {
        foreach (array_keys($placeValues) as $field) {
            $sentValue = $sentDestination[substr($field, strlen('place.'))] ?? null;
            $drawnPlace[$field] = is_string($sentValue) ? $sentValue : '';
        }
        $drawnAreas = is_string($sentDrawn[SessionInput::AREAS] ?? null) ? $sentDrawn[SessionInput::AREAS] : '';
    }
    $placeTypeTyped = $placeTyped && $faults->form === $form ? old('place.type') : null;
    $placeTypeNow = is_string($placeTypeTyped) ? $placeTypeTyped : $placeValues['place.type'];
    $placeTypeNow = $placeTypeNow === '' ? null : $placeTypeNow;
    $isMove = $session->state === SessionState::Published;
    $refusal = $faults->refusalFor($form);
@endphp
@if (in_array('times', $parts, true))
    @if ($timesOpen)
        <fieldset @disabled($ownWhyOff !== null || ($closed ?? false)) data-testid="eventTimes">
            <input type="hidden" name="{{ SessionInput::DRAWN }}[{{ SessionInput::AREAS }}]" value="{{ $drawnAreas }}">
            @include('admin.sessions.dateAndTime', ['form' => $form, 'times' => $times, 'areaRows' => $areaRows, 'start' => $start, 'ofRun' => $ofRun, 'rule' => $session->recurrence, 'ruleDay' => $firstDay, 'areaChoices' => $areaChoices, 'placeTypeNow' => $placeTypeNow])
            @if ($ownWhyOff !== null)
                <div class="form-hint mb-3" data-testid="eventTimesNoPermission">{{ $ownWhyOff }}</div>
            @endif
        </fieldset>
    @else
        <x-facts class="mb-3" testid="eventWhen">
            <x-facts.fact label="When" :value="SessionWords::when($session, $organization->zone(), $clock->now())" />
            @if (($session->areas ?? []) !== [])
                <x-facts.fact label="Areas" :value="SessionWords::areas($session->areas ?? [], $organization->zone())" />
            @endif
        </x-facts>
    @endif
    @if ($session->runEndsOn !== null || $session->recurrence !== null)
        <p class="mb-0" data-testid="run">
            @if ($session->recurrence !== null)
                <span data-testid="runRule">Repeats {{ lcfirst(SessionWords::recurrence($session->recurrence, $firstDay)) }}</span> ·
            @endif
            <a href="{{ route('admin.sessions.index', ['firstOfRunId' => $session->firstOfRunId ?? $session->id]) }}" data-testid="runEvents">All sessions in this run</a>
        </p>
    @endif
@endif
@if (in_array('place', $parts, true))
    @if ($timesOpen)
        <fieldset @disabled($ownWhyOff !== null || ($closed ?? false)) data-testid="eventPlace">
            @foreach ($drawnPlace as $field => $value)
                <input type="hidden" name="{{ SessionInput::DRAWN }}{{ collect(explode('.', $field))->map(fn (string $part): string => '['.$part.']')->implode('') }}" value="{{ $value }}">
            @endforeach
            @include('admin.sessions.place', ['form' => $form, 'values' => $placeValues, 'areas' => $areas, 'leftLabel' => null, 'placeTyped' => $placeTyped])
            @include('admin.sessions.doubleBooking', ['refusal' => $refusal])
            @include('admin.sessions.saveAnyway', ['refusal' => $refusal])
            @if ($isMove)
                <div data-testid="moveReason"@if ($faults->form !== $form) data-mh-shown-on-change="startsAt endsAt areas place"@endif>
                    <x-field :form="$form" :faults="$timesFaults" field="reason" label="Reason" type="textarea" hint="Asked where a time or the location changes. People read it on the calendar, beside the session." />
                </div>
            @endif
            @if ($ownWhyOff !== null)
                <div class="form-hint mb-3" data-testid="eventPlaceNoPermission">{{ $ownWhyOff }}</div>
            @endif
        </fieldset>
    @else
        <div data-testid="eventLocation">
            <p class="mb-0" data-testid="eventLocationWords">{{ SessionWords::place($session->place) }}</p>
            @if ($session->place !== null && $session->place->type === \App\ApiClient\SessionPlaceType::Online && $session->onlineLink !== null)
                <p class="mb-0 mt-2">The link, which only admins see here: <span class="text-break" data-testid="onlineLink">{{ $session->onlineLink }}</span></p>
            @endif
        </div>
    @endif
@endif
@endif
