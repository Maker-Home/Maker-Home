{{--
    A check-in or Start class too early: where the server answered the press `tooEarly`, the kit's confirm box,
    drawn open as a modal as the page is drawn, with the server's words and one button that sends the same press
    again with the confirmation (EVT-9, INS-2). $early is the box: the words, the press's address, its method,
    its button and the idempotency key its form carries, or null, when nothing is drawn. It is an ordinary form,
    so with script off the box stands open in the page and works the same; with script its Confirm acts in
    place, Start class redrawing the card's top and a check-in the roster's parts, which the teaching card and
    the admin's attendance page both draw. The box stands inside the part `cardEarly`, which those presses
    redraw, so it is shown as a modal when the answer is drawn in place.
--}}
@if ($early !== null)
    <div class="mb-3" data-testid="earlyCheckIn">
        @if (strtolower($early['method']) === 'put')
            <x-confirm-action id="earlyCheckInBox" :label="$early['confirm']" :title="$early['words']" :confirm="$early['confirm']" :method="$early['method']"
                              :action="$early['action']" tone="primary" opens :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::TIME">
                <x-slot:fields>
                    <input type="hidden" name="{{ \App\Services\Sessions\EarlyCheckIns::FIELD }}" value="1">
                    @if ($early['key'] !== null)
                        <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $early['key'] }}">
                    @endif
                </x-slot:fields>
            </x-confirm-action>
        @else
            <x-confirm-action id="earlyCheckInBox" :label="$early['confirm']" :title="$early['words']" :confirm="$early['confirm']" :method="$early['method']"
                              :action="$early['action']" tone="primary" opens :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ROSTER">
                <x-slot:fields>
                    <input type="hidden" name="{{ \App\Services\Sessions\EarlyCheckIns::FIELD }}" value="1">
                    @if ($early['key'] !== null)
                        <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $early['key'] }}">
                    @endif
                </x-slot:fields>
            </x-confirm-action>
        @endif
    </div>
@endif
