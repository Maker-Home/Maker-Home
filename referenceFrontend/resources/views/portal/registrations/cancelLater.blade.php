{{--
    In the box that confirms a person's cancel of their own registration, after what is given back: where
    later registrations rest on it (CERT-5, EVT-7), that canceling it cancels each of them, named with its
    day, and the field that says to cancel them too (App\Http\Controllers\Portal\Registrations\LaterCancels).
    $later is the list LaterCancels::of() gives; nothing is drawn where it is empty. The box's button reads
    OnItsWayWords::button() where it is not.
--}}
@use('App\Http\Controllers\Portal\Registrations\LaterCancels')
@use('App\Support\Portal\OnItsWayWords')
@if ($later !== [])
    <input type="hidden" name="{{ LaterCancels::FIELD }}" value="1">
    <p class="mb-0 mt-2" data-testid="cancelLater">{{ OnItsWayWords::warning($later) }}</p>
@endif
