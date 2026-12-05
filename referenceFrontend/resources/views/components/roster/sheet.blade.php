{{--
    One person's sheet of a roster, which More on their row opens (<x-roster.row>): the rare acts on that
    person, each a full-width button, so the row keeps one button. It is an ordinary page, the element
    marked data-mh-modal-body, which public/assets/modal.js shows in the kit's modal over the roster; with
    script off it is a page of its own, and each of its forms works as it stands.

    The title is the person's `name`, and under it a line of their marks (`line`), then each note of Did
    not complete the page gives (`notes`, EVT-10), a line each. A refusal of one of its
    acts (`refusal`) is drawn under it in the server's words. Then, for a person here who brings guests,
    "Guests here: 2 of 3" (`guests`: `present`, `of`) with Fewer and More, each a PATCH to
    `guests['action']` carrying `guestsPresent` one lower or one higher, each drawn only where it has
    somewhere to go. Each is a step (data-mh-step): its answer comes back to this sheet, and in the modal
    the sheet stays open and is drawn again with the new count, so 3 to 1 is two presses; the parts its
    opener names are redrawn when it closes. Every other act closes the sheet and has them redrawn. Then, for a person waiting to sign where the page gives `email`, Email the link:
    the heading, "Send to" the address on record in part (`email['hint']`) where there is one, the line
    that their parent or guardian on record gets it (`email['guardian']`), a field for another address,
    and Send, a POST to `email['action']` with `delivery` `email`, the address typed, the key
    (`email['key']`) and, where the page names what is left (`email['documents']`), its `documentId`;
    where more than one is left, one form for each, each with its own field, its own key (the
    document's `key`), its own `documentId` and "Send {title}", so no two Sends share a key. Where
    `email['fault']` is given the field of the form it answered says it (`email['faulted']`, the
    document's id, or null for the one form), and holds what was typed
    (`email['typed']`); where `email['permitted']` is false the field and Send are drawn disabled with the
    kit's sentence. Then each act (`acts`): its words, a form to its `action` with its `method` and its
    hidden `fields`, drawn pressed with the check icon where `pressed` is true. An act given an `etag`, and
    the guests given one, carry it as the version tag of the record they change (<x-record-tag>), as
    App\Support\Admin\RecordTags::forForm() gives it for the form `tagForm` names. Where an act's `permitted`
    is false, or `guests['permitted']` is for Fewer and More, it is drawn disabled with the kit's sentence
    (<x-permitted-action>), in place of being left out. Each form also carries
    {@see \App\Services\Events\RosterActions::FROM_SHEET}, so a refusal comes back to this sheet. Last,
    Did not complete (`notCompleted`: its form's `href`, and `permitted`), which opens the form of the note
    in the same dialog, drawn disabled with the kit's sentence where `permitted` is false. Then
    Edit option (`option`), where the page gives where it leads, which opens the form that changes the
    person's option in the same dialog (EVT-44). Messages (`messages`), where the page gives where it leads,
    which opens the thread with the person's side of the registration in the same dialog (EVT-46). Close, back to the roster (`back`). Every address and word is the page's. `testid` names the sheet;
    each act is named by its own.
    `level` is the title's heading level, 1 for a page of its own.

        <x-roster.sheet name="Sample Person" line="Checked in 9:52" :back="$card" :acts="$acts"
            :guests="['present' => 2, 'of' => 3, 'action' => $change]" />

    Classes: .mh-roster-sheet, .mh-roster-sheet__guests, .mh-roster-sheet__acts.
--}}
@props(['name', 'back', 'line' => null, 'acts' => [], 'guests' => null, 'refusal' => null, 'email' => null, 'testid' => 'rosterSheet', 'level' => 1, 'option' => null, 'notes' => [], 'notCompleted' => null, 'messages' => null])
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
    $emailDocuments = is_array($email) ? array_values(array_filter((array) ($email['documents'] ?? []), static fn (mixed $document): bool => is_array($document) && is_string($document['documentId'] ?? null) && is_string($document['title'] ?? null))) : [];
    $emailKey = is_array($email) && is_string($email['key'] ?? null) ? $email['key'] : '';
    $emailFaulted = is_array($email) && is_string($email['faulted'] ?? null) ? $email['faulted'] : null;
    // One form for each document where more than one is left, each with its own key; otherwise the one form.
    $emailForms = count($emailDocuments) > 1
        ? array_map(static fn (array $document, int $index): array => ['documentId' => $document['documentId'], 'send' => 'Send '.$document['title'], 'key' => is_string($document['key'] ?? null) ? $document['key'] : '', 'id' => $emailId.'-'.($index + 1), 'faulted' => $emailFaulted === $document['documentId'], 'last' => $index === count($emailDocuments) - 1], $emailDocuments, array_keys($emailDocuments))
        : [['documentId' => $emailDocuments[0]['documentId'] ?? null, 'send' => 'Send', 'key' => $emailKey, 'id' => $emailId, 'faulted' => true, 'last' => true]];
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
        @foreach ($notes as $note)
            <p class="mh-modal__line" data-testid="{{ $testid }}Note">{{ $note }}</p>
        @endforeach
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
                            @if (array_key_exists('etag', $guests))
                                <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), $guests['tagForm'] ?? null, $guests['etag'])" />
                            @endif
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
        @foreach ($emailForms as $emailForm)
            @php
                $formFault = $emailForm['faulted'] ? $emailFault : null;
            @endphp
            <form method="post" action="{{ $email['action'] }}" class="{{ $emailForm['last'] ? 'mb-3' : 'mb-2' }}" data-testid="{{ $testid }}EmailLink">
                @csrf
                @if ($loop->first)
                    <h{{ (int) $level + 1 }} class="h4 mb-2">Email the link</h{{ (int) $level + 1 }}>
                    @if ($hint !== null)
                        <p class="mb-1" data-testid="{{ $testid }}EmailHint">Send to {{ $hint }}</p>
                    @endif
                    @if ($guardian)
                        <p class="mb-2 text-secondary" data-testid="{{ $testid }}EmailGuardian">{{ $hint !== null ? 'Their parent or guardian on record gets it too.' : 'It goes to their parent or guardian on record.' }}</p>
                    @endif
                @endif
                <input type="hidden" name="{{ TeachingSignatureRequests::DELIVERY }}" value="email">
                @if ($emailForm['key'] !== '')
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $emailForm['key'] }}">
                @endif
                @if ($emailForm['documentId'] !== null)
                    <input type="hidden" name="{{ TeachingSignatureRequests::DOCUMENT }}" value="{{ $emailForm['documentId'] }}">
                @endif
                <input type="hidden" name="{{ RosterActions::FROM_SHEET }}" value="1">
                <x-field :field="TeachingSignatureRequests::EMAIL" :id="$emailForm['id']" :label="$hint !== null || $guardian ? 'Or another email address' : 'Email address'" type="email" width="long"
                         :value="$emailForm['faulted'] && is_string($email['typed'] ?? null) ? $email['typed'] : ''" autocomplete="off" inputmode="email" :no-permission="! $emailPermitted" :error="$formFault" />
                <x-permitted-action :when="$emailPermitted" :label="$emailForm['send']" :testid="$testid.'EmailSend'" class="w-100">
                    <x-button variant="primary" :testid="($testid).'EmailSend'" class="w-100">{{ $emailForm['send'] }}</x-button>
                </x-permitted-action>
            </form>
        @endforeach
    @endif
    @if ($acts !== [])
        <div class="mh-roster-sheet__acts">
            @foreach ($acts as $act)
                <x-permitted-action :when="($act['permitted'] ?? true) === true" :label="$act['words']" :testid="$testid.$act['testid']" class="w-100">
                    <form method="post" action="{{ $act['action'] }}" class="mh-roster__form" data-testid="{{ $testid }}{{ $act['testid'] }}">
                        @csrf
                        @if (strtoupper($act['method']) !== 'POST')
                            @method(strtoupper($act['method']))
                        @endif
                        @if (array_key_exists('etag', $act))
                            <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), $act['tagForm'] ?? null, $act['etag'])" />
                        @endif
                        @foreach ($act['fields'] ?? [] as $field => $value)
                            <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                        @endforeach
                        <input type="hidden" name="{{ RosterActions::FROM_SHEET }}" value="1">
                        @if (array_key_exists('pressed', $act) && $act['pressed'] !== null)
                            <x-button :icon="$act['pressed'] ? 'circle-check' : null" @class(['w-100', 'active' => $act['pressed']]) :aria-pressed="$act['pressed'] ? 'true' : 'false'">{{ $act['words'] }}</x-button>
                        @else
                            <x-button class="w-100">{{ $act['words'] }}</x-button>
                        @endif
                    </form>
                </x-permitted-action>
            @endforeach
        </div>
    @endif
    @if (is_array($notCompleted))
        <x-button class="w-100 mt-2" :href="$notCompleted['href']" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ROSTER" :when="($notCompleted['permitted'] ?? true) === true" :testid="$testid.'NotCompleted'">Did not complete</x-button>
    @endif
    @if ($messages !== null)
        <x-button class="w-100 mt-2" :href="$messages" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ROSTER" :testid="$testid.'Messages'">Messages</x-button>
    @endif
    @if ($option !== null)
        <x-button class="w-100 mt-2" :href="$option" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ROSTER" :testid="$testid.'ChangeOption'">Edit option</x-button>
    @endif
    <footer class="mh-modal__actions">
        <x-button variant="link" :href="$back" :testid="($testid).'Close'" data-mh-modal-close>Close</x-button>
    </footer>
</section>
