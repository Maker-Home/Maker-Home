{{--
    The button that starts the page's guided tour (docs/design.md POR-21), "Take the tour". It is drawn
    hidden: public/assets/tour.js shows it where the page draws a tour (<x-tour>) with a step to show,
    so with script off there is no button that does nothing.

        <x-tour.start />
--}}
<button type="button" {{ $attributes->class(['btn', 'mh-btn--soft']) }} data-mh-tour-start hidden data-testid="tourStart">Take the tour</button>
