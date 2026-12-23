{{--
    Which sessions of a run a cancel, a move, an edit or a change of instructors reaches, as a calendar's box
    for a recurring session asks it: three plain radios, This session, This and following sessions, All sessions
    (EVT-15). $form is the form, whose refusal of `range` is drawn under the choice and whose sent choice is
    drawn again after a refusal, This session chosen otherwise; $ranges the counts the session's read answered,
    a choice that would change no session drawn disabled with $nothingLeft as its title and as words a screen
    reader reads; $thisEventOpen true keeps This session open on a session that is over, since an edit or a
    change of instructors acts on it too; $formAttribute, where given, the id of a form elsewhere on the page
    that each radio belongs to. The form's button follows the choice.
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
