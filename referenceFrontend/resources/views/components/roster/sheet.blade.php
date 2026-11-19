{{--
    One person's sheet of a roster, which More on their row opens (<x-roster.row>): the rare acts on that
    person, each a full-width button, so the row keeps one button. It is an ordinary page, the element
    marked data-mh-modal-body, which public/assets/modal.js shows in the kit's modal over the roster; with
    script off it is a page of its own, and each of its forms works as it stands.

    The title is the person's `name`, and under it a line of their marks (`line`). A refusal of one of its
    acts (`refusal`) is drawn under it in the server's words. Then, for a person here who brings guests,
    "Guests here: 2 of 3" (`guests`: `present`, `of`) with Fewer and More, each a PATCH to
    `guests['action']` carrying `guestsPresent` one lower or one higher, each drawn only where it has
    somewhere to go. Then each act (`acts`): its words, a form to its `action` with its `method` and its
    hidden `fields`, drawn pressed with the check icon where `pressed` is true. Each form also carries
    {@see \App\Services\Events\RosterActions::FROM_SHEET}, so a refusal comes back to this sheet. Each
    link (`links`) is a full-width button to a page of its own. Last, Close, back to the roster (`back`).
    Every address and word is the page's. `testid` names the sheet; each act and link is named by its own.
    `level` is the title's heading level, 1 for a page of its own.

        <x-roster.sheet name="Sample Person" line="Checked in 9:52" :back="$card" :acts="$acts"
            :guests="['present' => 2, 'of' => 3, 'action' => $change]" />

    Classes: .mh-roster-sheet, .mh-roster-sheet__guests, .mh-roster-sheet__acts.
--}}
@props(['name', 'back', 'line' => null, 'acts' => [], 'links' => [], 'guests' => null, 'refusal' => null, 'testid' => 'rosterSheet', 'level' => 1])
@use('App\Services\Events\RosterActions')
@php
    $steps = is_array($guests) ? [
        ['to' => (int) $guests['present'] - 1, 'glyph' => '−', 'words' => 'Fewer', 'testid' => 'Fewer'],
        ['to' => (int) $guests['present'] + 1, 'glyph' => '+', 'words' => 'More', 'testid' => 'More'],
    ] : [];
@endphp
<section class="mh-modal-page mh-roster-sheet" data-mh-modal-body data-mh-modal-title="{{ $name }}" data-mh-modal-title-id="{{ $testid }}Title" aria-labelledby="{{ $testid }}Title" data-testid="{{ $testid }}">
    <header class="mh-modal__header">
        <h{{ (int) $level }} class="mh-modal__title" id="{{ $testid }}Title">{{ $name }}</h{{ (int) $level }}>
        @if (is_string($line) && $line !== '')
            <p class="mh-modal__line" data-testid="{{ $testid }}Line">{{ $line }}</p>
        @endif
    </header>
    @if ($refusal !== null)
        <div class="mh-modal__refusal" data-mh-modal-refusal tabindex="-1" data-testid="{{ $testid }}Refused">
            <x-refusal :refusal="$refusal" />
        </div>
    @endif
    @if (is_array($guests))
        <div class="mh-roster-sheet__guests" data-testid="{{ $testid }}Guests">
            <span>Guests here: {{ (int) $guests['present'] }} of {{ (int) $guests['of'] }}</span>
            @foreach ($steps as $step)
                @if ($step['to'] >= 0 && $step['to'] <= (int) $guests['of'])
                    <form method="post" action="{{ $guests['action'] }}" class="mh-roster__form" data-testid="{{ $testid }}Guests{{ $step['testid'] }}">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="{{ RosterActions::GUESTS_PRESENT }}" value="{{ $step['to'] }}">
                        <input type="hidden" name="{{ RosterActions::FROM_SHEET }}" value="1">
                        <button type="submit" class="btn btn-outline-secondary"><span aria-hidden="true">{{ $step['glyph'] }}</span> {{ $step['words'] }}<span class="visually-hidden"> guests</span></button>
                    </form>
                @endif
            @endforeach
        </div>
    @endif
    @if ($acts !== [] || $links !== [])
        <div class="mh-roster-sheet__acts">
            @foreach ($acts as $act)
                <form method="post" action="{{ $act['action'] }}" class="mh-roster__form" data-testid="{{ $testid }}{{ $act['testid'] }}">
                    @csrf
                    @if (strtoupper($act['method']) !== 'POST')
                        @method(strtoupper($act['method']))
                    @endif
                    @foreach ($act['fields'] ?? [] as $field => $value)
                        <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                    @endforeach
                    <input type="hidden" name="{{ RosterActions::FROM_SHEET }}" value="1">
                    @if (array_key_exists('pressed', $act) && $act['pressed'] !== null)
                        <button type="submit" @class(['btn', 'btn-outline-secondary', 'w-100', 'active' => $act['pressed']]) aria-pressed="{{ $act['pressed'] ? 'true' : 'false' }}">@if ($act['pressed'])<x-icon name="circle-check" /> @endif{{ $act['words'] }}</button>
                    @else
                        <button type="submit" class="btn btn-outline-secondary w-100">{{ $act['words'] }}</button>
                    @endif
                </form>
            @endforeach
            @foreach ($links as $link)
                <a class="btn btn-outline-secondary w-100" href="{{ $link['href'] }}" data-testid="{{ $testid }}{{ $link['testid'] }}">{{ $link['words'] }}</a>
            @endforeach
        </div>
    @endif
    <footer class="mh-modal__actions">
        <a class="btn btn-link" href="{{ $back }}" data-mh-modal-close data-testid="{{ $testid }}Close">Close</a>
    </footer>
</section>
