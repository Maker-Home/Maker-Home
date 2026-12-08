{{--
    What a person's own registration says of a certification on its way (CERT-5,
    App\Support\Portal\OnItsWayWords): a line for each certification it rests on, with the earlier seat
    that gives it, and a line naming the later registrations that depend on it. $restsOn and $linked are
    the two lists as the server answers them with the registration, from a list or from its read; nothing
    is drawn where neither has anything to say.
--}}
@use('App\Support\Portal\OnItsWayWords')
@foreach (OnItsWayWords::restsOn($restsOn) as $restsOnLine)
    <p class="mb-1" data-testid="restsOn">{{ $restsOnLine }}</p>
@endforeach
@if (OnItsWayWords::dependents(OnItsWayWords::named($linked)) !== null)
    <p class="mb-1" data-testid="dependsOnThis">{{ OnItsWayWords::dependents(OnItsWayWords::named($linked)) }}</p>
@endif
