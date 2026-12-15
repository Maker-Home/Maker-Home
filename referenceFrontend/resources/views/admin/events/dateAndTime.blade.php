{{--
    An event's day and times with how it repeats, one group, Date and time (EVT-15), as the usual calendars
    draw it: the event's page (admin/events/show.blade.php) draws it, a new event's page among them, and how it
    repeats (admin.events.repeatFields) stands directly under the times.

    Starts and Ends, each a date and a time in the organization's zone, with its Areas under them
    (admin.events.areas), offered from $areaChoices (EVT-25), shown while Location is An area, as
    $placeTypeNow, the Location the form is drawn with, says. $times holds the values drawn (`startsAt`,
    `endsAt`, `shownStartsAt`, `shownEndsAt`) and $areaRows the rows of its areas by their place, as drawn
    or as typed. For an event that exists the form carries the moments its times were drawn with, so a time
    sent back as drawn keeps its moment where the clocks repeat an hour; a new event's carries none. A new
    event's Starts is required, and its Ends left empty is a class's course's length or the length of the
    event it starts from; an event's Ends left empty keeps its length.

    $form is the form's name; $start the event's day in the organization's zone
    (App\Support\Admin\Events\RepeatStart), as drawn or as typed, or null; $ofRun, $rule and $ruleDay say,
    for an event of a run, the rule drawn disabled (admin.events.repeatFields).
--}}
@php
    $isNew = $times['shownStartsAt'] === '';
@endphp
<fieldset class="mb-3" data-testid="dateAndTime">
    <legend class="form-label visually-hidden">Date and time</legend>
    @foreach (['shownStartsAt', 'shownEndsAt'] as $shownCell)
        @if ($times[$shownCell] !== '')
            <input type="hidden" name="{{ $shownCell }}" value="{{ $times[$shownCell] }}">
        @endif
    @endforeach
    <x-field-row>
        <x-field field="startsAt" :error="$faults->fieldFor($form, 'startsAt')" :id="$form.'-startsAt'" label="Starts" type="datetime-local" width="medium" :value="$times['startsAt']" :required="$isNew" />
        <x-field field="endsAt" :error="$faults->fieldFor($form, 'endsAt')" :id="$form.'-endsAt'" label="Ends" type="datetime-local" width="medium" :value="$times['endsAt']"
                 :hint="$isNew ? 'For a class, leave it empty to use the length of its course.' : 'Left empty, it keeps its length.'" />
    </x-field-row>
    @include('admin.events.areas', ['form' => $form, 'faults' => $faults, 'prefix' => 'areas', 'rows' => $areaRows, 'areaChoices' => $areaChoices, 'shownWithPlace' => true, 'placeTypeNow' => $placeTypeNow ?? null])
    @include('admin.events.repeatFields', ['form' => $form, 'start' => $start, 'dayFrom' => 'startsAt', 'onRepeat' => null, 'ofRun' => $ofRun ?? false, 'rule' => $rule ?? null, 'ruleDay' => $ruleDay ?? null])
</fieldset>
