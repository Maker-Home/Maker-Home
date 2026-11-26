{{--
    The parts that act in place (App\Http\Controllers\Kit\ShowInPlaceParts), in the member's layout, each a
    pattern of public/assets/parts.js with sample words. Each press names the parts of this page its answer
    redraws (data-mh-target, or a kit part's `target`), each such part carries an id and data-mh-part, and
    every form sends to the kit's own address ($send, App\Http\Controllers\Kit\SendInPlaceSample), which
    comes back here, so with script off each press draws the page whole and says what it did at its top
    (admin.shared.done).

    In order: a press in a long list ($people, ShowInPlaceParts::ROSTER), where Check in moves the row to
    Here, with the count above the list redrawn with it; a card redrawn by a modal's save (the note,
    $noteForm); a card redrawn when a sheet closes whose Fewer and More are steps that keep it open (the
    guests, $guestsSheet); a confirm box whose Delete removes a row ($files); a list with the list's bar,
    its tour's "?" button, a built-in view with its gear, Sort after Apply, Joined among its filters, a range of days with its presets, its order and its pages ($bar, $rows, $firstPage, $nextPage, App\Support\Admin\Lists\ListBar::TARGET), whose
    address follows with only what is set; two parts that read themselves again ($readAt), the first
    naming a third drawn from its answer, the second holding a button, which keeps the reads going, and a
    field, which holds them; a refusal drawn beside its press, inside the part;
    a press whose answer a person can lose by turning the network off in the browser's tools ($sent); a
    press the sample answers with a fault, with how many times its route was reached ($reached), which
    the script never sends twice; a part whose answer, after its press ($hostile), holds a script ($mark),
    an inline handler, an address of javascript: and a refresh to $refreshTo, none of which may run, with
    a line that says which ran ($refreshed); three forms with a target: one with a password and one
    marked for a passkey, which the script leaves to the browser, and one whose second button sends to a
    route of its own, which the script follows ($routed); Start and its Undo ($started,
    ShowInPlaceParts::START), each of which takes its own button away, with an empty part first in their
    set, so the focus goes to the part that held the button and never to an empty part or the page; and
    Show the code ($codeShown), whose panel is marked data-mh-reveal and stands below the page's header;
    and Count ($counted), beside a part that reads itself again every second, whose notice is said for
    every press however a read meets it, since a read never uses up what a press flashed.
    $components is the component page in the member's layout.
--}}
@php
    $kit = \App\Http\Controllers\Kit\ShowInPlaceParts::class;
    $which = \App\Http\Controllers\Kit\SendInPlaceSample::WHICH;
    $key = \App\Support\Admin\IdempotencyKeys::FIELD;
    $groups = ['Not here' => array_filter($people, static fn (array $person): bool => ! $person['here']), 'Here' => array_filter($people, static fn (array $person): bool => $person['here'])];
    $refused = $faults->refusalFor($kit::REFUSED_FORM);
@endphp
<x-layouts.portal title="In-place parts" width="reading">
    <x-page-header title="In-place parts" :back="$components" back-label="Components">
        Each press here acts in place: the parts it names are drawn again, the page does not move, and a notice says what was done.
    </x-page-header>

    @include('admin.shared.done', ['faults' => $faults])

    <section class="mh-kit-part" aria-labelledby="inPlaceListTitle" data-testid="inPlaceListPart">
        <h2 class="mh-kit-part__title" id="inPlaceListTitle">A press in a long list</h2>
        <p class="mh-kit-part__line">Check in moves the row to Here. The row stays where it was on the screen and keeps the focus, and the count above the list is drawn again with it.</p>
        <p class="mb-2" id="inPlaceCount" data-mh-part data-testid="inPlaceCount">{{ $hereCount }} of {{ count($people) }} here</p>
        <div id="inPlaceRoster" data-mh-part data-testid="inPlaceRoster">
            @foreach ($groups as $group => $members)
                <h3 class="h4 mt-3">{{ $group }} ({{ count($members) }})</h3>
                <ul class="list-group">
                    @foreach ($members as $person)
                        <li class="list-group-item d-flex align-items-center justify-content-between gap-2" id="inPlaceRow-{{ $person['number'] }}" data-testid="inPlaceRow">
                            <span>{{ $person['name'] }}</span>
                            <form method="post" action="{{ $send('checkIn') }}" data-mh-target="{{ \App\Http\Controllers\Kit\ShowInPlaceParts::ROSTER }}">
                                @csrf
                                <input type="hidden" name="{{ $which }}" value="{{ $person['number'] }}">
                                <input type="hidden" name="{{ $key }}" value="{{ $person['key'] }}">
                                <button type="submit" @class(['btn', 'btn-primary' => ! $person['here'], 'btn-outline-secondary' => $person['here']])>{{ $person['here'] ? 'Undo' : 'Check in' }}<span class="visually-hidden"> {{ $person['name'] }}</span></button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endforeach
        </div>
    </section>

    <section class="mh-kit-part" aria-labelledby="inPlaceCardsTitle" data-testid="inPlaceCardsPart">
        <h2 class="mh-kit-part__title" id="inPlaceCardsTitle">A modal that redraws a card, and a sheet with steps</h2>
        <p class="mh-kit-part__line">Edit opens the note's form in the modal: an empty note is refused there, and Save closes it and draws the card again. The guests' sheet stays open through Fewer and More, and its card is drawn again when it closes.</p>
        <div class="mh-kit-samples">
            <div class="mh-kit-sample">
                <x-card title="A sample note" id="inPlaceNoteTitle" part="inPlaceNote" testid="inPlaceNote" :level="3" plain>
                    <p data-testid="inPlaceNoteText">{{ $note }}</p>
                    <x-slot:actions>
                        <a class="btn btn-sm mh-btn--soft" href="{{ $noteForm }}" data-mh-modal data-mh-target="inPlaceNote" data-testid="inPlaceNoteEdit">Edit</a>
                    </x-slot:actions>
                </x-card>
            </div>
            <div class="mh-kit-sample">
                <x-card title="Guests" id="inPlaceGuestsTitle" part="inPlaceGuests" testid="inPlaceGuests" :level="3" plain>
                    <p data-testid="inPlaceGuestsCount">{{ $guests === 1 ? '1 guest is coming.' : $guests.' guests are coming.' }}</p>
                    <x-slot:actions>
                        <a class="btn btn-sm mh-btn--soft" href="{{ $guestsSheet }}" data-mh-modal data-mh-target="inPlaceGuests" data-testid="inPlaceGuestsChange">Change</a>
                    </x-slot:actions>
                </x-card>
            </div>
        </div>
    </section>

    <section class="mh-kit-part" aria-labelledby="inPlaceFilesTitle" data-testid="inPlaceFilesPart">
        <h2 class="mh-kit-part__title" id="inPlaceFilesTitle">A confirm that removes a row</h2>
        <p class="mh-kit-part__line">Delete asks first, in the modal. Its Delete closes it and the row is gone, and the focus is on this part's heading, since the row that held it is gone.</p>
        <div id="inPlaceFiles" data-mh-part data-testid="inPlaceFiles">
            @if ($files === [])
                <p class="text-secondary">No files.</p>
            @else
                <ul class="list-group mb-3">
                    @foreach ($files as $at => $file)
                        <li class="list-group-item d-flex align-items-center justify-content-between gap-2" id="inPlaceFile-{{ $at }}" data-testid="inPlaceFile">
                            <span>{{ $file }}</span>
                            <x-confirm-action :id="'inPlaceDelete-'.$at" testid="inPlaceDelete" small label="Delete" :title="'Delete '.$file.'?'" confirm="Delete" :action="$send('delete')" target="inPlaceFiles" :level="3">
                                <x-slot:fields><input type="hidden" name="{{ $which }}" value="{{ $at }}"></x-slot:fields>
                                <p class="mb-0">It is taken off the list.</p>
                            </x-confirm-action>
                        </li>
                    @endforeach
                </ul>
            @endif
            @if (count($files) < count(\App\Support\Kit\InPlaceSamples::FILES))
                <form method="post" action="{{ $send('putBack') }}" data-mh-target="inPlaceFiles">
                    @csrf
                    <button type="submit" class="btn btn-outline-secondary" data-testid="inPlacePutBack">Put them back</button>
                </form>
            @endif
        </div>
    </section>

    <section class="mh-kit-part" aria-labelledby="inPlaceBrowseTitle" data-testid="inPlaceBrowsePart">
        <h2 class="mh-kit-part__title" id="inPlaceBrowseTitle">A list with Apply, order and pages</h2>
        <p class="mh-kit-part__line">Joined is a range of days: a preset, such as Last 30 days, or a custom range. Apply, the order and the pages draw the list again in place. The address follows, with only what is set in it, in the order the list's own links write it, and Back draws the list as it was.</p>
        <x-list-bar :bar="$bar" label="Sample people" class="mb-3" />
        <x-list-bar.results>
            @if ($rows === [])
                <p class="text-secondary" data-testid="inPlaceNoRows">Nobody matches.</p>
            @else
                <ul class="list-group mb-2">
                    @foreach ($rows as $row)
                        <li class="list-group-item d-flex justify-content-between" data-testid="inPlaceListRow"><span>{{ $row['name'] }}</span><span class="text-secondary">{{ $row['here'] ? 'Here' : 'Not here' }}</span></li>
                    @endforeach
                </ul>
            @endif
            <x-admin.pager :first="$firstPage" :previous="$previousPage" :next="$nextPage" label="Pages of the sample list" :target="\App\Support\Admin\Lists\ListBar::TARGET" />
        </x-list-bar.results>
    </section>

    <section class="mh-kit-part" aria-labelledby="inPlaceAgainTitle" data-testid="inPlaceAgainPart">
        <h2 class="mh-kit-part__title" id="inPlaceAgainTitle">A part that reads itself again</h2>
        <p class="mh-kit-part__line">Two parts are read again every {{ $kit::READ_AGAIN_SECONDS }} seconds while they are shown, side by side, and neither drops the other's answer. The first names a third part, which is drawn from the same answer. A read waits while a dialog is open or a field of its part holds the focus, and goes on while a button holds it, which keeps the focus.</p>
        <div id="inPlaceClock" data-mh-part data-mh-read-again="{{ $kit::READ_AGAIN_SECONDS }}" data-mh-target="inPlaceClockEcho" data-testid="inPlaceClock">
            <p class="mb-0">Read at <span data-testid="inPlaceReadAt">{{ $readAt }}</span></p>
        </div>
        <div id="inPlaceClockEcho" data-mh-part data-testid="inPlaceClockEcho">
            <p class="mb-0">Drawn with the first at <span data-testid="inPlaceEchoAt">{{ $readAt }}</span></p>
        </div>
        <div id="inPlaceFocus" data-mh-part data-mh-read-again="{{ $kit::READ_AGAIN_SECONDS }}" data-testid="inPlaceFocus">
            <p>Read at <span data-testid="inPlaceFocusAt">{{ $readAt }}</span></p>
            <button type="button" class="btn btn-outline-secondary mb-2" id="inPlaceFocusButton" data-testid="inPlaceFocusButton">A button that keeps the reads going</button>
            <label class="form-label" for="inPlaceFocusField">A field that holds the reads</label>
            <input type="text" class="form-control" id="inPlaceFocusField" data-testid="inPlaceFocusField">
        </div>
    </section>

    <section class="mh-kit-part" aria-labelledby="inPlaceRefusalTitle" data-testid="inPlaceRefusalPart">
        <h2 class="mh-kit-part__title" id="inPlaceRefusalTitle">A refusal beside the press</h2>
        <p class="mh-kit-part__line">The sample refuses this press every time. Its refusal is drawn here, beside the button, in the server's words.</p>
        <div id="inPlaceRefusal" data-mh-part data-testid="inPlaceRefusal">
            @if ($refused !== null)
                <x-refusal :refusal="$refused" />
            @endif
            <form method="post" action="{{ $send('refuse') }}" data-mh-target="inPlaceRefusal">
                @csrf
                <button type="submit" class="btn btn-primary" data-testid="inPlaceRefuse">Check in Sample Person 31</button>
            </form>
        </div>
    </section>

    <section class="mh-kit-part" aria-labelledby="inPlaceLostTitle" data-testid="inPlaceLostPart">
        <h2 class="mh-kit-part__title" id="inPlaceLostTitle">A press whose answer does not arrive</h2>
        <p class="mh-kit-part__line">To see it, turn the network off in the browser's tools and press Send. The notice says it may have gone through, and never to try again.</p>
        <div id="inPlaceLost" data-mh-part data-testid="inPlaceLost">
            <p>{{ $sent === 1 ? 'Sent once.' : 'Sent '.$sent.' times.' }}</p>
            <form method="post" action="{{ $send('lost') }}" data-mh-target="inPlaceLost">
                @csrf
                <button type="submit" class="btn btn-primary" data-testid="inPlaceSend">Send</button>
            </form>
        </div>
    </section>

    <section class="mh-kit-part" aria-labelledby="inPlaceFailTitle" data-testid="inPlaceFailPart">
        <h2 class="mh-kit-part__title" id="inPlaceFailTitle">A press answered with a fault</h2>
        <p class="mh-kit-part__line">The sample answers this press with a fault. A notice says so and stays, and the press is not sent again: the count goes up by one for each press.</p>
        <div id="inPlaceFail" data-mh-part data-testid="inPlaceFail">
            <p data-testid="inPlaceReached">{{ $reached === 1 ? 'Its route was reached once.' : 'Its route was reached '.$reached.' times.' }}</p>
            <form method="post" action="{{ $send('fail') }}" data-mh-target="inPlaceFail">
                @csrf
                <button type="submit" class="btn btn-primary" data-testid="inPlaceFailSend">Send, and fail</button>
            </form>
        </div>
    </section>

    <section class="mh-kit-part" aria-labelledby="inPlaceSafeTitle" data-testid="inPlaceSafePart">
        <h2 class="mh-kit-part__title" id="inPlaceSafeTitle">Nothing in a part runs</h2>
        <p class="mh-kit-part__line">Draw the part: its answer holds a script, an inline handler, a javascript: link and a refresh. None of them runs, so the line below keeps saying so.</p>
        <p data-testid="inPlaceRan">{{ $refreshed ? 'The refresh in the part ran.' : 'Nothing in the part ran.' }}</p>
        <div id="inPlaceHostile" data-mh-part data-testid="inPlaceHostile">
            @if ($hostile)
                <script src="{{ $mark }}"></script>
                <meta http-equiv="refresh" content="0;url={{ $refreshTo }}">
                <p><button type="button" class="btn btn-outline-secondary" onclick="document.title = 'ran'" data-testid="inPlaceHandler">A button with an inline handler</button></p>
                <p><a href="java&#9;script:document.title='ran'" data-testid="inPlaceScriptLink">A javascript: link</a></p>
            @endif
            <form method="post" action="{{ $send('hostile') }}" data-mh-target="inPlaceHostile">
                @csrf
                <button type="submit" class="btn btn-primary" data-testid="inPlaceHostileDraw">Draw the part</button>
            </form>
        </div>
    </section>

    <section class="mh-kit-part" aria-labelledby="inPlacePagesTitle" data-testid="inPlacePagesPart">
        <h2 class="mh-kit-part__title" id="inPlacePagesTitle">Forms the script leaves alone, and a button with a route of its own</h2>
        <p class="mh-kit-part__line">Each form names a part. The first holds a password and the second is marked for a passkey, so each is sent as a page of its own and the page loads. The third's second button sends to a route of its own, and the part says which route was reached.</p>
        <div id="inPlacePages" data-mh-part data-testid="inPlacePages">
            <p data-testid="inPlaceRouted">{{ match ($routed) { 'first' => 'Sent last to the first route.', 'second' => 'Sent last to the second route.', default => 'Not sent to either route yet.' } }}</p>
            <form method="post" action="{{ $send('plain') }}" data-mh-target="inPlacePages" data-testid="inPlacePasswordForm" class="mb-3">
                @csrf
                <label class="form-label" for="inPlacePassword">Sample password</label>
                <input type="password" class="form-control mb-2" id="inPlacePassword" name="samplePassword" autocomplete="off">
                <button type="submit" class="btn btn-outline-secondary">Send with the password</button>
            </form>
            <form method="post" action="{{ $send('plain') }}" data-mh-target="inPlacePages" data-mh-passkey="get" data-testid="inPlacePasskeyForm" class="mb-3">
                @csrf
                <button type="submit" class="btn btn-outline-secondary">Send the passkey's form</button>
            </form>
            <form method="post" action="{{ $send('first') }}" data-mh-target="inPlacePages" data-testid="inPlaceRoutesForm">
                @csrf
                <div class="btn-list">
                    <button type="submit" class="btn btn-outline-secondary" data-testid="inPlaceFirst">Send to the first route</button>
                    <button type="submit" class="btn btn-outline-secondary" formaction="{{ $send('second') }}" data-testid="inPlaceSecond">Send to the second route</button>
                </div>
            </form>
        </div>
    </section>

    <section class="mh-kit-part" aria-labelledby="inPlaceStartTitle" data-testid="inPlaceStartPart">
        <h2 class="mh-kit-part__title" id="inPlaceStartTitle">A press that takes its own button away</h2>
        <p class="mh-kit-part__line">Start redraws two parts: first one that draws nothing, then the one that holds the button, which is gone after the press. The focus goes to the part that held the button, never to the empty part or the page.</p>
        <div id="inPlaceStartEarly" data-mh-part data-testid="inPlaceStartEarly"></div>
        <div id="inPlaceStart" data-mh-part data-testid="inPlaceStart">
            @if ($started)
                <h3 class="h4">Started</h3>
                <form method="post" action="{{ $send('start') }}" data-mh-target="{{ \App\Http\Controllers\Kit\ShowInPlaceParts::START }}">
                    @csrf
                    <button type="submit" class="btn btn-outline-secondary" data-testid="inPlaceUndoStart">Undo start</button>
                </form>
            @else
                <form method="post" action="{{ $send('start') }}" data-mh-target="{{ \App\Http\Controllers\Kit\ShowInPlaceParts::START }}">
                    @csrf
                    <button type="submit" class="btn btn-primary" data-testid="inPlaceStartButton">Start</button>
                </form>
            @endif
        </div>
    </section>

    <section class="mh-kit-part" aria-labelledby="inPlaceCodeTitle" data-testid="inPlaceCodePart">
        <h2 class="mh-kit-part__title" id="inPlaceCodeTitle">A panel to look at</h2>
        <p class="mh-kit-part__line">Show the code opens a panel, which is scrolled into view with its top below the page's header, and takes the focus.</p>
        <div id="inPlaceCode" data-mh-part data-testid="inPlaceCode">
            @if ($codeShown)
                <div class="card" id="inPlaceCodePanel" data-mh-reveal data-testid="inPlaceCodePanel">
                    <div class="card-body">
                        <h3 class="h4">Sample code</h3>
                        <p class="mb-3">The code would stand here, for the person to scan.</p>
                        <form method="post" action="{{ $send('code') }}" data-mh-target="inPlaceCode">
                            @csrf
                            <button type="submit" class="btn btn-outline-secondary" data-testid="inPlaceCodeClose">Close</button>
                        </form>
                    </div>
                </div>
            @else
                <form method="post" action="{{ $send('code') }}" data-mh-target="inPlaceCode">
                    @csrf
                    <button type="submit" class="btn btn-primary" data-testid="inPlaceCodeShow">Show the code</button>
                </form>
            @endif
        </div>
    </section>

    <section class="mh-kit-part" aria-labelledby="inPlaceQuickTitle" data-testid="inPlaceQuickPart">
        <h2 class="mh-kit-part__title" id="inPlaceQuickTitle">A press beside a part that reads every second</h2>
        <p class="mh-kit-part__line">The first part reads itself again every second. Each press of Count says its notice, however the press meets a read.</p>
        <div id="inPlaceTicker" data-mh-part data-mh-read-again="{{ $kit::QUICK_READ_SECONDS }}" data-testid="inPlaceTicker">
            <p class="mb-0">Read at <span data-testid="inPlaceTickerAt">{{ $readAt }}</span></p>
        </div>
        <div id="inPlaceCounted" data-mh-part data-testid="inPlaceCounted">
            <p>{{ $counted === 1 ? 'Counted once.' : 'Counted '.$counted.' times.' }}</p>
            <form method="post" action="{{ $send('count') }}" data-mh-target="inPlaceCounted">
                @csrf
                <button type="submit" class="btn btn-primary" data-testid="inPlaceCountPress">Count</button>
            </form>
        </div>
    </section>
</x-layouts.portal>
