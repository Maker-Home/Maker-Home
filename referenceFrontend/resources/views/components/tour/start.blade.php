{{--
    The button that starts the page's guided tour (docs/design.md POR-21): a small button that reads "?",
    named "Take the tour" for a screen reader and on hover. It is drawn
    hidden: public/assets/tour.js shows it where the page draws a tour (<x-tour>) with a step to show,
    so with script off there is no button that does nothing.

        <x-tour.start />
--}}
<button type="button" {{ $attributes->class(['btn', 'btn-icon', 'mh-btn--soft', 'mh-tour-help']) }} data-mh-tour-start hidden aria-label="Take the tour" title="Take the tour" data-testid="tourStart">?</button>
