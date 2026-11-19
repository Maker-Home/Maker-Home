{{--
    One person's sheet of a roster, which More on their row opens (<x-roster.row>): the rare acts on that
    person, each a full-width button, so the row keeps one button. It is an ordinary page, the element
    marked data-mh-modal-body, which public/assets/modal.js shows in the kit's modal over the roster; with
    script off it is a page of its own, and each of its forms works as it stands.

    The title is the person's `name`, and under it a line of their marks (`line`). A refusal of one of its
    acts (`refusal`) is drawn under it in the server's words. Then, for a person here who brings guests,
    "Guests here: 2 of 3" (`guests`: `present`, `of`) with Fewer and More, each a PATCH to
    `guests['action']` carrying `guestsPresent` one lower or one higher, each drawn only where it has
    somewhere to go. Each is a step (data-mh-step): its answer comes back to this sheet, and in the modal
    the sheet stays open and is drawn again with the new count, so 3 to 1 is two presses; the parts its
    opener names are redrawn when it closes. Every other act closes the sheet and has them redrawn. Then, for a person waiting on the waiver where the page gives `email`, Email the link:
    the heading, "Send to" the address on record in part (`email['hint']`) where there is one, the line
    that their parent or guardian on record gets it (`email['guardian']`), a field for another address,
    and Send, a POST to `email['action']` with `delivery` `email`, the address typed and the key
    (`email['key']`). Where `email['fault']` is given the field says it, and holds what was typed
    (`email['typed']`); where `email['permitted']` is false the field and Send are drawn disabled with the
    kit's sentence. Then each act (`acts`): its words, a form to its `action` with its `method` and its
    hidden `fields`, drawn pressed with the check icon where `pressed` is true. Where an act's `permitted`
    is false, or `guests['permitted']` is for Fewer and More, it is drawn disabled with the kit's sentence
    (<x-permitted-action>), in place of being left out. Each form also carries
    {@see \App\Services\Events\RosterActions::FROM_SHEET}, so a refusal comes back to this sheet. Each
    link (`links`) is a full-width button to a page of its own. Last, Close, back to the roster (`back`).
    Every address and word is the page's. `testid` names the sheet; each act and link is named by its own.
    `level` is the title's heading level, 1 for a page of its own.

        <x-roster.sheet name="Sample Person" line="Checked in 9:52" :back="$card" :acts="$acts"
            :guests="['present' => 2, 'of' => 3, 'action' => $change]" />

    Classes: .mh-roster-sheet, .mh-roster-sheet__guests, .mh-roster-sheet__acts.
--}}
@props(['name', 'back', 'line' => null, 'acts' => [], 'links' => [], 'guests' => null, 'refusal' => null, 'email' => null, 'testid' => 'rosterSheet', 'level' => 1])
@use('App\Services\Events\RosterActions')
@use('App\Services\Portal\TeachingSignatureRequests')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Kit\NoPermission')
@php
    $hint = is_array($email) && is_string($email['hint'] ?? null) && $email['hint'] !== '' ? $email['hint'] : null;
    $guardian = is_array($email) && ($email['guardian'] ?? false) === true;
    $emailPermitted = is_array($email) && ($email['permitted'] ?? true) === true;
    $emailFault = is_array($email) && is_string($email['fault'] ?? null) && $email['fault'] !== '' ? $email['fault'] : null;
    $emailId = $testid.'Email';
    $emailDescribed = trim((! $emailPermitted ? $emailId.'-hint ' : '').($emailFault !== null ? $emailId.'-error' : ''));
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
                    <x-permitted-action :when="($guests['permitted'] ?? true) === true" :label="$step['words']" :testid="$testid.'Guests'.$step['testid']">
                        <form method="post" action="{{ $guests['action'] }}" class="mh-roster__form" data-testid="{{ $testid }}Guests{{ $step['testid'] }}" data-mh-step>
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="{{ RosterActions::GUESTS_PRESENT }}" value="{{ $step['to'] }}">
                            <input type="hidden" name="{{ RosterActions::FROM_SHEET }}" value="1">
                            <button type="submit" class="btn btn-outline-secondary"><span aria-hidden="true">{{ $step['glyph'] }}</span> {{ $step['words'] }}<span class="visually-hidden"> guests</span></button>
                        </form>
                    </x-permitted-action>
                @endif
            @endforeach
        </div>
    @endif
    @if (is_array($email))
        <form method="post" action="{{ $email['action'] }}" class="mb-3" data-testid="{{ $testid }}EmailLink">
            @csrf
            <h{{ (int) $level + 1 }} class="h4 mb-2">Email the link</h{{ (int) $level + 1 }}>
            @if ($hint !== null)
                <p class="mb-1" data-testid="{{ $testid }}EmailHint">Send to {{ $hint }}</p>
            @endif
            @if ($guardian)
                <p class="mb-2 text-secondary" data-testid="{{ $testid }}EmailGuardian">{{ $hint !== null ? 'Their parent or guardian on record gets it too.' : 'It goes to their parent or guardian on record.' }}</p>
            @endif
            <input type="hidden" name="{{ TeachingSignatureRequests::DELIVERY }}" value="email">
            @if (is_string($email['key'] ?? null) && $email['key'] !== '')
                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $email['key'] }}">
            @endif
            <input type="hidden" name="{{ RosterActions::FROM_SHEET }}" value="1">
            <div class="mb-2">
                <label class="form-label" for="{{ $emailId }}">{{ $hint !== null || $guardian ? 'Or another email address' : 'Email address' }}</label>
                <input type="email" @class(['form-control', 'is-invalid' => $emailFault !== null]) id="{{ $emailId }}" name="{{ TeachingSignatureRequests::EMAIL }}"
                       value="{{ is_string($email['typed'] ?? null) ? $email['typed'] : '' }}" autocomplete="off" inputmode="email"
                       @if (! $emailPermitted) disabled @endif @if ($emailFault !== null) aria-invalid="true" @endif
                       @if ($emailDescribed !== '') aria-describedby="{{ $emailDescribed }}" @endif>
                @if (! $emailPermitted)
                    <div class="form-hint" id="{{ $emailId }}-hint">{{ NoPermission::WORDS }}</div>
                @endif
                @if ($emailFault !== null)
                    <div class="invalid-feedback" id="{{ $emailId }}-error" data-testid="{{ $testid }}EmailFault">{{ $emailFault }}</div>
                @endif
            </div>
            <x-permitted-action :when="$emailPermitted" label="Send" :testid="$testid.'EmailSend'" class="w-100">
                    <button type="submit" class="btn btn-primary w-100" data-testid="{{ $testid }}EmailSend">Send</button>
            </x-permitted-action>
        </form>
    @endif
    @if ($acts !== [] || $links !== [])
        <div class="mh-roster-sheet__acts">
            @foreach ($acts as $act)
                <x-permitted-action :when="($act['permitted'] ?? true) === true" :label="$act['words']" :testid="$testid.$act['testid']" class="w-100">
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
                </x-permitted-action>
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
