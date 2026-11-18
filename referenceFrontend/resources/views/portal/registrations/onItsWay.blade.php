{{--
    What a person's own registration says of a certification on its way (CERT-5,
    App\Support\Portal\OnItsWayWords): a line for each certification it rests on, with the earlier seat
    that gives it, and a line naming the later registrations that depend on it. $onItsWay is the
    registration as the server answers it to its person; nothing is drawn for null, or where it rests on
    nothing and nothing rests on it.
--}}
@use('App\Support\Portal\OnItsWayWords')
@if ($onItsWay !== null)
    @foreach (OnItsWayWords::restsOn($onItsWay) as $restsOnLine)
        <p class="mb-1" data-testid="restsOn">{{ $restsOnLine }}</p>
    @endforeach
    @if (OnItsWayWords::heldUp(OnItsWayWords::named($onItsWay->heldUp)) !== null)
        <p class="mb-1" data-testid="heldUp">{{ OnItsWayWords::heldUp(OnItsWayWords::named($onItsWay->heldUp)) }}</p>
    @endif
@endif
