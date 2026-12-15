{{--
    A check-in or Start class too early (docs/design.md EVT-9, INS-2): where the server answered the press
    `tooEarly`, the kit's confirm box, drawn open and shown as a modal as the page is drawn, with the
    server's words, which give the class's time, and one button, "Check in" or "Start class", which sends
    the same press again with the confirmation (App\Services\Sessions\EarlyCheckIns::FIELD). It is an
    ordinary form, so with script off the box stands open in the page and its button works the same.
    With script, its Confirm acts in place (public/assets/parts.js): Start class again (a PUT) redraws
    the card's top (App\Http\Controllers\Portal\Teaching\ShowTeachingCard::TIME), and a check-in the
    roster's parts (ShowTeachingCard::ROSTER), which the teaching card and the admin's attendance page
    both draw. The page draws the box inside the part `cardEarly`, which those presses redraw, so the
    box is shown as a modal when the answer to the press is drawn in place.

    $early is App\Services\Sessions\EarlyCheckIns::box(): the words, the press's address, its method, its
    button and the idempotency key its form carries, or null; nothing is drawn for null.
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
