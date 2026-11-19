{{--
    The sample guests' sheet (App\Http\Controllers\Kit\ShowInPlaceGuests), which the kit's parts that act
    in place open in the modal from the guests' card: how many guests come, with Fewer and More, and Done.
    Fewer and More are steps (data-mh-step): each is sent from the modal, the sheet is read again and
    drawn in it, and the modal stays open; when it closes, the card it was opened from is drawn again
    (public/assets/modal.js). A step past the edge is refused in the sheet, in the server's words. With
    script off the sheet is a page of its own, to which each step comes back, and Done leads back to the
    kit's page. $guests is how many come, $most the most allowed and $refusal the refusal of the last step.
--}}
<x-layouts.portal title="Guests" width="reading">
    <section class="mh-modal-page" data-mh-modal-body data-mh-modal-title-id="inPlaceGuestsSheetTitle" aria-labelledby="inPlaceGuestsSheetTitle" data-testid="inPlaceGuestsSheet">
        <header class="mh-modal__header">
            <h1 class="mh-modal__title" id="inPlaceGuestsSheetTitle">Guests</h1>
        </header>
        @if ($refusal !== null)
            <div class="mh-modal__refusal" data-mh-modal-refusal tabindex="-1">
                <x-refusal :refusal="$refusal" />
            </div>
        @endif
        <div class="mh-modal__fields">
            <p class="h2 mb-3" data-testid="inPlaceGuestsSheetCount">{{ $guests === 1 ? '1 guest' : $guests.' guests' }}</p>
            <div class="btn-list">
                <form method="post" action="{{ route('kit.inPlace.send', ['press' => 'fewer'], false) }}" data-mh-step>
                    @csrf
                    <button type="submit" class="btn btn-outline-secondary" data-testid="inPlaceFewer" @disabled($guests === 0)>Fewer</button>
                </form>
                <form method="post" action="{{ route('kit.inPlace.send', ['press' => 'more'], false) }}" data-mh-step>
                    @csrf
                    <button type="submit" class="btn btn-outline-secondary" data-testid="inPlaceMore">More</button>
                </form>
            </div>
            <p class="text-secondary mt-2 mb-0">At most {{ $most }}.</p>
        </div>
        <footer class="mh-modal__actions">
            <a class="btn btn-primary" href="{{ route('kit.inPlace', [], false) }}" data-mh-modal-close data-testid="inPlaceGuestsDone">Done</a>
        </footer>
    </section>
</x-layouts.portal>
