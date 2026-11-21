{{--
    A notice on a page whose guided tour is on another page (docs/design.md POR-21): the page's words
    (the slot), Take the tour, a link to that page (`href`), and Not now. It names the tour it offers by
    its declaration (`tour`, App\Support\Tours\Tour) and loads public/assets/tour.js alone, never the
    library. It carries the version the person took, as the frontend keeps it with them, or `unknown`
    (App\Services\Tours\ToursTaken). It is drawn hidden: the script shows it while that tour, at its
    version, has not been taken, by that or the browser's own note. Not now keeps the tour as taken, so the offer ends for good; the page the link opens
    starts the tour by itself (<x-tour auto>), which ends it too. It dims nothing. With script off it
    stays hidden.

        <x-tour.offer :tour="$tour" :href="$practicePage">First time here? Take the tour on a practice class.</x-tour.offer>
--}}
@props(['tour', 'href'])
@inject('toursTaken', 'App\Services\Tours\ToursTaken')
<div {{ $attributes->class(['alert', 'alert-info', 'mh-tour-offer']) }} hidden data-mh-tour-offer="{{ $tour->name }}" data-mh-tour-version="{{ $tour->version }}" data-mh-tour-taken="{{ $toursTaken->version($tour->name) ?? 'unknown' }}" data-testid="tourOffer">
    <p class="mh-tour-offer__line">{{ $slot }}</p>
    <div class="mh-tour-offer__actions">
        <a class="btn btn-primary" href="{{ $href }}" data-testid="tourOfferTake">Take the tour</a>
        <button type="button" class="btn mh-btn--soft" data-mh-tour-dismiss data-testid="tourOfferDismiss">Not now</button>
    </div>
</div>
@once('tourScript')
    <script src="/assets/tour.js?v={{ (int) filemtime(public_path('assets/tour.js')) }}" defer></script>
@endonce
