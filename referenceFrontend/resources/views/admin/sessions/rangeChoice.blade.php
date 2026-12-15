{{--
    Which sessions of a run a cancel, a move, an edit or a change of instructors reaches (docs/design.md
    EVT-15), as a calendar's box for a recurring session asks it: three plain radios, This session, This and
    following sessions, All sessions. A choice that would change no session, as the session's read answered it
    ($ranges, App\ApiClient\SessionRangeCounts), is drawn disabled, with $nothingLeft ("Nothing left to
    cancel") as its title and as words a screen reader reads after it; where $thisEventOpen is true, This
    session never is, since an edit or a change of instructors acts on a session that is over too. $form is the
    form, whose refusal of `range` is drawn under the choice, and whose sent choice is drawn again after a
    refusal; This session is chosen otherwise. $formAttribute, where given, is the id of a form elsewhere on
    the page that each radio belongs to (its form attribute), for a choice drawn inside another form. The form's button follows the choice (<x-fits>), drawn by the
    choice as App\Support\Admin\Sessions\SessionDetailsDrawn::rangeChosen(request(), ) gives it.
--}}
@use('App\ApiClient\SessionRange')
@use('App\Http\Controllers\Admin\Sessions\SessionInput')
@use('App\Support\Admin\Sessions\SessionWords')
@php
    $name = SessionInput::RANGE;
    $counts = [
        SessionRange::ThisSession->value => $ranges->thisSession,
        SessionRange::ThisAndFollowing->value => $ranges->thisAndFollowing,
        SessionRange::AllSessions->value => $ranges->allSessions,
    ];
    $chosen = \App\Support\Admin\Sessions\SessionDetailsDrawn::rangeChosen(request(), $ranges, $faults, $form, $thisEventOpen ?? false);
    $rangeFault = $faults->fieldFor($form, $name);
    $thisEventOpen ??= false;
    $formAttribute ??= null;
@endphp
<fieldset class="mb-3" data-testid="rangeChoice">
    <legend class="visually-hidden">Which sessions</legend>
    @foreach ($counts as $value => $count)
        @if ($count !== null)
            @php($off = $count->sessions === 0 && ! ($thisEventOpen && $value === SessionRange::ThisSession->value))
            <div class="form-check" data-testid="range-{{ $value }}"@if ($off) title="{{ $nothingLeft }}"@endif>
                <input class="form-check-input" type="radio" id="{{ $form }}-range-{{ $loop->index }}" name="{{ $name }}" value="{{ $value }}"@if ($formAttribute !== null) form="{{ $formAttribute }}"@endif @checked(! $off && $value === $chosen) @disabled($off)>
                <label class="form-check-label" for="{{ $form }}-range-{{ $loop->index }}">{{ SessionWords::range(SessionRange::from($value)) }}@if ($off)<span class="visually-hidden">, {{ $nothingLeft }}</span>@endif</label>
            </div>
        @endif
    @endforeach
    @if ($rangeFault !== null)
        <div class="invalid-feedback d-block">{{ $rangeFault }}</div>
    @endif
</fieldset>
