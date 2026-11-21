{{--
    A small link that reads "?", named "Take the tour" for a screen reader and on hover, on a page whose
    guided tour is on another page (docs/design.md POR-21),
    kept once the notice that offers it (<x-tour.offer>) has ended: it names the tour by its declaration
    (`tour`, App\Support\Tours\Tour) and leads to that page (`href`). It loads public/assets/tour.js alone,
    never the library. It carries the version the person took, as the frontend keeps it with them, or `unknown`
    (App\Services\Tours\ToursTaken). It is drawn hidden: the script shows it while that tour, at its
    version, is taken, by that or the browser's own note, and as Not now on the offer is pressed. With script off it stays hidden.

        <x-tour.again :tour="$tour" :href="$practicePage" />
--}}
@props(['tour', 'href'])
@inject('toursTaken', 'App\Services\Tours\ToursTaken')
<a {{ $attributes->class(['btn', 'btn-sm', 'btn-icon', 'btn-ghost-primary', 'mh-tour-help']) }} href="{{ $href }}" hidden aria-label="Take the tour" title="Take the tour" data-mh-tour-again="{{ $tour->name }}" data-mh-tour-version="{{ $tour->version }}" data-mh-tour-taken="{{ $toursTaken->version($tour->name) ?? 'unknown' }}" data-testid="tourAgain">?</a>
@once('tourScript')
    <script src="/assets/tour.js?v={{ (int) filemtime(public_path('assets/tour.js')) }}" defer></script>
@endonce
