{{--
    How many people a person brings, on either side of an event's panel, drawn only where the event takes
    guests ($limit, its guestLimit, above 0; docs/design.md R569): "People you are bringing", a choice from
    0 to the limit, and one line that each takes a seat and is not named. The same words on both sides, so
    a nonmember is never called a guest. $id is the field's id; what was chosen comes back after a refusal.
--}}
@php
    $chosen = old('guestCount', '0');
    $chosen = is_scalar($chosen) ? (string) $chosen : '0';
@endphp
<div class="mb-3" data-testid="eventGuests">
    <label class="form-label" for="{{ $id }}">People you are bringing</label>
    <select class="form-select" id="{{ $id }}" name="guestCount" aria-describedby="{{ $id }}-hint">
        @for ($count = 0; $count <= $limit; $count++)
            <option value="{{ $count }}" @selected($chosen === (string) $count)>{{ $count }}</option>
        @endfor
    </select>
    <div class="form-hint" id="{{ $id }}-hint">Each takes a seat. We do not need their names.</div>
</div>
