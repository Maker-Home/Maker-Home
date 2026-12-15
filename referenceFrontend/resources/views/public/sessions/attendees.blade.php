{{--
    Who is attending, inside a form of the member's side that registers (public/sessions/memberSide.blade.php)
    or takes a seat offered (public/sessions/waitlistButtons.blade.php), docs/design.md EVT-3, EVT-12, AGE-6.
    $who is the list App\Http\Controllers\Public\Sessions\MemberSides::who() reads from the server's
    `yours.others`: "Me, {name}" first, then each other person in the server's order, adults first, each a
    tick. A child's name has "Under 18" under it, or "Under 18. Comes with a guardian."; a person the server
    says cannot be registered now has the tick drawn disabled and the server's words under the name, and is
    never left out. Who was ticked at the last press is put back; otherwise "Me" alone is ticked. $adultsSign
    draws the line that each adult signs their own agreements under the list. $idPrefix keeps the ids of
    the list apart where the page draws it twice. Each row is a label round its tick, so it works with script
    off and wraps at phone width.
--}}
@use('App\Http\Controllers\Public\Sessions\MemberSide')
@php
    $ticked = old('who');
    $chosen = is_array($ticked) ? array_values(array_filter($ticked, 'is_string')) : null;
    $idPrefix ??= 'eventWho';
@endphp
<fieldset class="mb-3" data-testid="eventWho">
    <legend class="form-label">Attendees</legend>
    <input type="hidden" name="whoAsked" value="1">
    @foreach ($who as $index => $coming)
        <label @class(['form-check', 'text-secondary' => $coming['disabled']]) data-testid="eventWhoRow">
            <input class="form-check-input" type="checkbox" name="who[]" value="{{ $coming['id'] }}" @checked(! $coming['disabled'] && ($chosen === null ? $coming['own'] : in_array($coming['id'], $chosen, true))) @disabled($coming['disabled'])@if ($coming['words'] !== null) aria-describedby="{{ $idPrefix }}Words{{ $index }}"@endif>
            <span class="form-check-label">{{ $coming['own'] ? 'Me, '.$coming['name'] : $coming['name'] }}</span>
            @if ($coming['words'] !== null)
                <small class="form-hint d-block" id="{{ $idPrefix }}Words{{ $index }}" data-testid="eventWhoWords">{{ $coming['words'] }}</small>
            @endif
        </label>
    @endforeach
    @if ($adultsSign ?? false)
        <p class="form-hint mb-0" data-testid="eventAdultsSign">{{ MemberSide::ADULTS_SIGN }}</p>
    @endif
</fieldset>
