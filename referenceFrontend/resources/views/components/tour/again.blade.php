{{--
    A small link, "Take the tour", on a page whose guided tour is on another page (docs/design.md POR-21),
    kept once the notice that offers it (<x-tour.offer>) has ended: it names the tour by its declaration
    (`tour`, App\Support\Tours\Tour) and leads to that page (`href`). It loads public/assets/tour.js alone,
    never the library. It is drawn hidden: the script shows it while that tour, at its version, is taken in
    this browser, and as Not now on the offer is pressed. With script off it stays hidden.

        <x-tour.again :tour="$tour" :href="$practicePage" />
--}}
@props(['tour', 'href'])
<a {{ $attributes->class(['btn', 'btn-sm', 'btn-ghost-primary']) }} href="{{ $href }}" hidden data-mh-tour-again="{{ $tour->name }}" data-mh-tour-version="{{ $tour->version }}" data-testid="tourAgain">Take the tour</a>
@once('tourScript')
    <script src="/assets/tour.js?v={{ (int) filemtime(public_path('assets/tour.js')) }}" defer></script>
@endonce
