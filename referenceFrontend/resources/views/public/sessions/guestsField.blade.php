{{--
    How many people a person brings, on either side of a session's panel, drawn only where the session takes
    guests ($limit, its guestLimit, above 0; docs/design.md R569): "People you are bringing", a choice from
    0 to the limit, and one line that each takes a seat and is not named. The same words on both sides, so
    a nonmember is never called a guest. $id is the field's id; what was chosen comes back after a refusal.
--}}
@php
    $chosen = old('guestCount', '0');
@endphp
<div data-testid="eventGuests">
    <x-field field="guestCount" :id="$id" label="People you are bringing" type="select" width="short" :options="array_combine(range(0, $limit), range(0, $limit))" :value="is_scalar($chosen) ? (string) $chosen : '0'"
             hint="Each takes a seat. We do not need their names." />
</div>
