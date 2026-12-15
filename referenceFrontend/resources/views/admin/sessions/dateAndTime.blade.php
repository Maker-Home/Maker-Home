{{--
    A session's day and times with how it repeats, one group, Date and time (EVT-15), as the usual calendars
    draw it: the session's page (admin/sessions/show.blade.php) draws it, a new session's page among them, and how it
    repeats (admin.events.repeatFields) stands directly under the times.

    Starts and Ends, each a date and a time in the organization's zone, with its Areas under them
    (admin.events.areas), offered from $areaChoices (EVT-25), shown while Location is An area, as
    $placeTypeNow, the Location the form is drawn with, says. $times holds the values drawn (`startsAt`,
    `endsAt`, `shownStartsAt`, `shownEndsAt`) and $areaRows the rows of its areas by their place, as drawn
    or as typed. For a session that exists the form carries the moments its times were drawn with, so a time
    sent back as drawn keeps its moment where the clocks repeat an hour; a new session's carries none. A new
    session's Starts is required, and its Ends left empty is its program's length, which its hint names where
    the program is known ($knownProgram, the page's), or the length of the session it starts from ($from); a
    session's Ends left empty keeps its length.

    $form is the form's name; $start the session's day in the organization's zone
    (App\Support\Admin\Sessions\RepeatStart), as drawn or as typed, or null; $ofRun, $rule and $ruleDay say,
    for a session of a run, the rule drawn disabled (admin.events.repeatFields).
--}}
@php
    $isNew = $times['shownStartsAt'] === '';
    $hintProgram = $knownProgram ?? null;
    $endsHint = match (true) {
        ! $isNew => 'Left empty, it keeps its length.',
        ($from ?? null) !== null => 'Left empty, it keeps the length of the session it starts from.',
        $hintProgram === null => 'Left empty, it ends after the program\'s length. Needed where the program states no length.',
        $hintProgram->lengthSeconds === null => 'Needed where the program states no length.',
        default => 'Left empty, it ends after the program\'s length, '.\App\Http\Controllers\Admin\Programs\ProgramWords::length($hintProgram->lengthSeconds).'.',
    };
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
                 :hint="$endsHint" />
    </x-field-row>
    @include('admin.sessions.areas', ['form' => $form, 'faults' => $faults, 'prefix' => 'areas', 'rows' => $areaRows, 'areaChoices' => $areaChoices, 'shownWithPlace' => true, 'placeTypeNow' => $placeTypeNow ?? null])
    @include('admin.sessions.repeatFields', ['form' => $form, 'start' => $start, 'dayFrom' => 'startsAt', 'onRepeat' => null, 'ofRun' => $ofRun ?? false, 'rule' => $rule ?? null, 'ruleDay' => $ruleDay ?? null])
</fieldset>
