{{--
    An event's day and times with how it repeats, one group, Date and time (EVT-15), as the usual calendars
    draw it: the event's page (admin/events/show.blade.php) draws it, a new event's page among them, and how it
    repeats (admin.events.repeatFields) stands
    directly under the times.

    For a new event ($rows null) the times are its first meeting's Starts and Ends, with its Areas under
    them (admin.events.meetingAreas), filled from $firstAreas where given (a duplicate's). For an event that exists, a row for each meeting it has, or one empty
    row where it has none, with Remove on each and "+ Add meeting" under them (<x-repeater>,
    admin.events.meetingRow), each with its Areas under its times; $rows holds each row's values (`id`,
    `startsAt`, `endsAt`, `shownStartsAt`, `shownEndsAt`, `areas`), as drawn or as typed. $areaChoices are
    the areas offered, by id (EVT-25), shown while Location is An area, as $placeTypeNow, the Location the
    form is drawn with, says. A refusal the server
    gives the meetings as a whole, a refusal of the range among them, is drawn under the rows.

    $form is the form's name; $start the first meeting's day in the organization's zone
    (App\Support\Admin\Events\RepeatStart), as drawn or as typed, or null; $ofRun, $rule and $ruleDay say,
    for an event of a run, the rule drawn disabled (admin.events.repeatFields).
--}}
@use('App\ApiClient\RefusalCode')
@php
    $cells = ['id', 'startsAt', 'endsAt', 'shownStartsAt', 'shownEndsAt'];
    $wholeFault = $faults->refusalFor($form)?->knownCode() === RefusalCode::AreaClash ? null : $faults->fieldFor($form, 'meetings');
@endphp
<fieldset class="mb-3" data-testid="dateAndTime">
    <legend class="form-label">Date and time</legend>
    @if ($rows === null)
        <x-field-row>
            <x-field :form="$form" :faults="$faults" field="meetings.0.startsAt" label="Starts" type="datetime-local" width="medium" hint="Left empty, the event has no time yet." />
            <x-field :form="$form" :faults="$faults" field="meetings.0.endsAt" label="Ends" type="datetime-local" width="medium" hint="For a class, leave it empty to use the course's duration." />
        </x-field-row>
        @php
            $typedAreas = $faults->form === $form && is_array(old('meetings.0.areas')) ? old('meetings.0.areas') : ($firstAreas ?? []);
        @endphp
        @include('admin.events.meetingAreas', ['form' => $form, 'faults' => $faults, 'prefix' => 'meetings.0.areas', 'rows' => \App\Support\Admin\Events\MeetingAreaRows::typed($typedAreas), 'areaChoices' => $areaChoices, 'mark' => \App\Support\Kit\Repeater::PLACE, 'shownWithPlace' => true, 'placeTypeNow' => $placeTypeNow ?? null])
    @else
        <div class="mb-3" data-testid="meetingRows">
            <p class="form-hint mt-0">An end left empty is the start and the event's duration.</p>
            <x-repeater name="meetings" thing="meeting" :rows="$rows" :blank="[...array_fill_keys($cells, ''), 'areas' => []]" row="admin.events.meetingRow"
                        :with="['form' => $form, 'faults' => $faults, 'areaChoices' => $areaChoices, 'placeTypeNow' => $placeTypeNow ?? null]" />
            @if ($wholeFault !== null)
                <div class="invalid-feedback d-block" data-testid="meetingsRefused">{{ $wholeFault }}</div>
            @endif
        </div>
    @endif
    @include('admin.events.repeatFields', ['form' => $form, 'start' => $start, 'dayFrom' => 'meetings[0][startsAt]', 'onRepeat' => null, 'ofRun' => $ofRun ?? false, 'rule' => $rule ?? null, 'ruleDay' => $ruleDay ?? null])
</fieldset>
