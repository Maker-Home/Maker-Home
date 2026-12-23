{{--
    A session's day and times with how it repeats, one group, Date and time: Starts and Ends, each a date and a
    time in the organization's zone, with its Areas under them and how it repeats directly under the times, as
    the usual calendars draw it (EVT-15, EVT-25). $form is the form's name; $times the values drawn (`startsAt`,
    `endsAt`, `shownStartsAt`, `shownEndsAt`); $areaRows the rows of its areas by their place, as drawn or as
    typed, offered from $areaChoices and shown while Location is An area, as $placeTypeNow says; $start the
    session's day as drawn or as typed, or null; $knownProgram the page's program and $from the session a new
    one starts from, which the hint of a new session's Ends, left empty for its program's length, names; $ofRun,
    $rule and $ruleDay the rule of a session of a run, drawn disabled. A session that exists carries the moments
    its times were drawn with, so a time sent back as drawn keeps its moment where the clocks repeat an hour; a
    new session's Starts is required, and a session's Ends left empty keeps its length.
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
