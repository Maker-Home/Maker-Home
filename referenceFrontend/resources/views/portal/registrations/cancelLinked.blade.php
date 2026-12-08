{{--
    In the box that confirms a cancel of a registration, after what is given back: where registrations of
    the person are linked to it (CERT-5, EVT-7), that canceling it cancels each of them, named with its
    day, that each is refunded by its own class's terms, and the field that says to cancel them too
    (App\Http\Controllers\Portal\Registrations\LinkedCancels). $linked is the list LinkedCancels::of()
    gives; nothing is drawn where it is empty. $own, true unless given, says it to the person; false says
    it to an admin, in the third person. The box's button reads OnItsWayWords::button() where it is not empty.
--}}
@use('App\Http\Controllers\Portal\Registrations\LinkedCancels')
@use('App\Support\Portal\OnItsWayWords')
@if ($linked !== [])
    <input type="hidden" name="{{ LinkedCancels::FIELD }}" value="1">
    <p @class(['mb-0 mt-2' => $own ?? true]) data-testid="cancelLinked">{{ OnItsWayWords::warning($linked, $own ?? true) }} {{ OnItsWayWords::eachRefunded() }}</p>
@endif
