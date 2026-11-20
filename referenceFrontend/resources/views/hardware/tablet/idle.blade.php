{{--
    A check-in tablet that is not pointed at a class (App\Http\Controllers\Hardware\Tablet\ShowTablet,
    docs/design.md HW-11): a screen of its own on the page shell as a kiosk, with no menu and nothing a
    touch could follow, and nothing of anyone. The two lines of what it is, then the line that reads the
    page again every $readAgain seconds, the tablet's heartbeat (#tabletStatus): empty while the server
    answers, the server's words where it refused ($refusal), and the words that check-in is not working
    once nothing was answered for ShowTabletClass::STALE_SECONDS (its template). Once the tablet is
    pointed, the read is answered with the class's screen, which the browser loads whole.
--}}
@use('App\Http\Controllers\Hardware\Tablet\ShowTabletClass')
@use('App\Support\Hardware\TabletWords')
<x-layouts.page :title="TabletWords::TITLE" :site-name="$siteName" width="reading" kiosk>
    <div class="py-5 text-center" data-testid="tabletIdle">
        <h1 class="display-6 mb-3">{{ TabletWords::IDLE }}</h1>
        <p class="h3 text-secondary mb-4">{{ TabletWords::IDLE_HOW }}</p>
        <div id="tabletStatus" data-mh-part data-mh-read-again="{{ $readAgain }}" data-mh-good-for="{{ ShowTabletClass::STALE_SECONDS }}" data-testid="tabletStatus">
            @if ($refusal !== null)
                <x-refusal :refusal="$refusal" />
            @endif
        </div>
        <template data-mh-stale-for="tabletStatus"><p class="h3 mb-0">{{ TabletWords::STALE }}</p></template>
    </div>
</x-layouts.page>
