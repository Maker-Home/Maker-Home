{{--
    One person's sheet of a roster, which More on their row opens (<x-feature::sessions.roster.row>): every act on
    that person, the row's one button among them, in sections with small headings, each drawn only where it
    has an act, so a long sheet reads at a glance. It is an ordinary page, the element marked
    data-mh-modal-body, which public/assets/modal.js shows in the kit's modal over the roster; with script off it
    is a page of its own, and each of its forms works as it stands. It stays in the modal (data-mh-modal-stays):
    a link of it marked for the modal (Messages, Show code, Mark completed's and Did not complete's forms, Edit
    option) opens its page in the same dialog, as the class's options do, and a press whose answer leads to the
    roster closes the dialog and redraws the parts its opener names.

    The title is the person's `name`, and under it a line of their marks (`line`), then each note of Did
    not complete the page gives (`notes`, EVT-10), a line each. A refusal of one of its
    acts (`refusal`) is drawn under it in the server's words.

    The sections, in this order, except that Sign leads for a person waiting to sign and Completion for one
    marked Did not complete, since that is what the instructor came to the sheet for:
    Guests: for a person here who brings guests, "Guests here: 2 of 3" (`guests`: `present`, `of`) with Fewer
    and More, each a PATCH to `guests['action']` carrying `guestsPresent` one lower or one higher, each drawn
    only where it has somewhere to go. Each is a step (data-mh-step): its answer comes back to this sheet, and
    in the modal the sheet stays open and is drawn again with the new count, so 3 to 1 is two presses; the
    parts its opener names are redrawn when it closes. Every other act closes the sheet and has them redrawn.
    Attendance: for a person not here yet, Check in (`arrive`: its `action` and `key`), a POST as the row's,
    and where the server answered it too early (`arrive['early']`, the server's question, EVT-9) the kit's confirm drawn
    open in its place, the question with Check in anyway, which sends it again with
    {@see \App\Services\Sessions\EarlyCheckIns::FIELD}, and Cancel;
    then the acts (`acts`) of the section `attendance`, those marked `pair` (Late and Left early) two up as
    toggles, and the rest under them, Undo check-in and Undo arrival last, since they go back.
    Sign: for a person waiting to sign, Show code (`codes`, one link for each of its `forms`, "Show code", or
    "Code: {title}" each where more than one document is left, each to its `href`, the page of the person's
    code to sign for that document, which opens in the modal), drawn disabled with the kit's sentence where
    `codes['permitted']` is false; then,
    where the page gives `email`, Email the link: "Send to" the address on record in part (`email['hint']`)
    where there is one, the line that their parent or guardian on record gets it (`email['guardian']`), a
    field for another address, and Send, a POST to `email['action']` with `delivery` `email`, the address
    typed, the key (`email['key']`) and, where the page names what is left (`email['documents']`), its
    `documentId`; where more than one is left, one form for each, each with its own field, its own key (the
    document's `key`), its own `documentId` and "Send {title}", so no two Sends share a key. Where
    `email['fault']` is given the field of the form it answered says it (`email['faulted']`, the document's
    id, or null for the one form), and holds what was typed (`email['typed']`); where `email['permitted']` is
    false the field and Send are drawn disabled with the kit's sentence.
    Completion: Mark completed (`complete`: a PUT to its `action`, with its `etag` for the form `tagForm`
    names, or a link to its `form` that names the certifications, opened in the same dialog), the acts of
    the section `completion` (Undo Did not complete), and Did not complete (`notCompleted`: its form's `href`,
    and `permitted`), which opens the form of the note in the same dialog.
    Registration: Messages (`messages`, where the page gives where it leads), with the count of the thread
    (`messageCount`) where there are any, which opens the thread with the person's side of the registration
    (EVT-46), and Edit option (`option`), where the page gives where it leads, which opens the form that
    changes the person's option (EVT-44); two up.

    Each act of `acts` is its words, a form to its `action` with its `method` and its hidden `fields`, drawn
    pressed with the check icon where `pressed` is true; an act with no `section` stands under Attendance. An
    act given an `etag`, and the guests given one, carry it as the version tag of the record they change
    (<x-record-tag>), as App\Support\Admin\RecordTags::forForm() gives it for the form `tagForm` names. Where an
    act's `permitted` is false, or `guests['permitted']` is for Fewer and More, it is drawn disabled with the
    kit's sentence (<x-permitted-action>), in place of being left out. Each form also carries
    {@see \App\Services\Sessions\RosterActions::FROM_SHEET}, so a refusal comes back to this sheet. Close, back to
    the roster (`back`). Every address and word is the page's. `testid` names the sheet; each act is named by
    its own. `level` is the title's heading level, 1 for a page of its own; each section's heading is one
    below it.

        <x-feature::sessions.roster.sheet name="Sample Person" line="Checked in 9:52" :back="$card" :acts="$acts"
            :guests="['present' => 2, 'of' => 3, 'action' => $change]" />

    Classes: .mh-roster-sheet, .mh-roster-sheet__guests, .mh-sheet-section, .mh-sheet-section__title,
    .mh-sheet-section__pair.
--}}
@props(['name', 'back', 'line' => null, 'acts' => [], 'guests' => null, 'refusal' => null, 'email' => null, 'testid' => 'rosterSheet', 'level' => 1, 'option' => null, 'notes' => [], 'notCompleted' => null, 'messages' => null, 'messageCount' => 0, 'codes' => null, 'arrive' => null, 'complete' => null])
@use('App\Services\Sessions\RosterActions')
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
    $inSection = static fn (string $section): array => array_values(array_filter($acts, static fn (array $act): bool => ($act['section'] ?? 'attendance') === $section));
    $attendance = $inSection('attendance');
    $completion = $inSection('completion');
    // Each section of acts, in its order: the items of a grid two up, a toggle or a pair taking one column and
    // anything that goes back taking the row.
    $items = [
        'attendance' => [
            ...(is_array($arrive) ? [['type' => 'arrive', 'wide' => false]] : []),
            ...array_map(static fn (array $act): array => ['type' => 'act', 'act' => $act, 'wide' => ($act['pair'] ?? false) !== true && ! is_array($arrive)], array_values(array_filter($attendance, static fn (array $act): bool => ($act['pair'] ?? false) === true))),
            ...array_map(static fn (array $act): array => ['type' => 'act', 'act' => $act, 'wide' => ! is_array($arrive)], array_values(array_filter($attendance, static fn (array $act): bool => ($act['pair'] ?? false) !== true))),
        ],
        'completion' => [
            ...(is_array($complete) ? [['type' => 'complete', 'wide' => false]] : []),
            ...(is_array($notCompleted) ? [['type' => 'notCompleted', 'wide' => false]] : []),
            ...array_map(static fn (array $act): array => ['type' => 'act', 'act' => $act, 'wide' => false], $completion),
        ],
    ];
    $titles = ['attendance' => 'Attendance', 'completion' => 'Completion'];
    $signs = is_array($codes) || is_array($email);
    $marksNotCompleted = array_filter($completion, static fn (array $act): bool => $act['testid'] === 'UndoNotCompleted') !== [];
    $order = match (true) {
        $signs => ['guests', 'sign', 'attendance', 'completion', 'registration'],
        $marksNotCompleted => ['guests', 'completion', 'attendance', 'sign', 'registration'],
        default => ['guests', 'attendance', 'sign', 'completion', 'registration'],
    };
    $heading = 'h'.min(6, (int) $level + 1);
    $steps = is_array($guests) ? [
        ['to' => (int) $guests['present'] - 1, 'glyph' => '−', 'words' => 'Fewer', 'testid' => 'Fewer'],
        ['to' => (int) $guests['present'] + 1, 'glyph' => '+', 'words' => 'More', 'testid' => 'More'],
    ] : [];
@endphp
<section class="mh-modal-page mh-roster-sheet" data-mh-modal-body data-mh-modal-title="{{ $name }}" data-mh-modal-title-id="{{ $testid }}Title" aria-labelledby="{{ $testid }}Title" data-testid="{{ $testid }}" data-mh-modal-stays>
    <x-modal-header :title="$name" :id="$testid.'Title'" :level="$level">
        @if (is_string($line) && $line !== '')
            <p class="mh-modal__line" data-testid="{{ $testid }}Line">{{ $line }}</p>
        @endif
        @foreach ($notes as $note)
            <p class="mh-modal__line" data-testid="{{ $testid }}Note">{{ $note }}</p>
        @endforeach
    </x-modal-header>
    @if ($refusal !== null)
        <div class="mh-modal__refusal" data-mh-modal-refusal tabindex="-1" data-testid="{{ $testid }}Refused">
            <x-refusal :refusal="$refusal" />
        </div>
    @endif
    @foreach ($order as $section)
        @if ($section === 'guests' && is_array($guests))
            <div class="mh-sheet-section" data-testid="{{ $testid }}SectionGuests">
                <{{ $heading }} class="mh-sheet-section__title">Guests</{{ $heading }}>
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
            </div>
        @elseif (isset($items[$section]) && $items[$section] !== [])
            <div class="mh-sheet-section" data-testid="{{ $testid }}Section{{ $titles[$section] }}">
                <{{ $heading }} class="mh-sheet-section__title">{{ $titles[$section] }}</{{ $heading }}>
                <div class="mh-sheet-section__pair">
                    @foreach ($items[$section] as $item)
                        <div @class(['mh-sheet-section__wide' => $item['wide']])>
                            @if ($item['type'] === 'arrive' && is_string($arrive['early'] ?? null) && ($arrive['permitted'] ?? true) === true)
                                <div data-testid="{{ $testid }}CheckInEarly">
                                    <x-confirm-action :id="$testid.'CheckInEarly'" label="Check in" :title="$arrive['early']" :confirm="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::CHECK_IN_ANYWAY" tone="primary" open :level="(int) $level + 1"
                                                      :action="$arrive['action']">
                                        <x-slot:fields>
                                            <input type="hidden" name="{{ \App\Services\Sessions\EarlyCheckIns::FIELD }}" value="1">
                                            @if (is_string($arrive['key'] ?? null) && $arrive['key'] !== '')
                                                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $arrive['key'] }}">
                                            @endif
                                            <input type="hidden" name="{{ RosterActions::FROM_SHEET }}" value="1">
                                        </x-slot:fields>
                                    </x-confirm-action>
                                </div>
                            @elseif ($item['type'] === 'arrive')
                                <x-permitted-action :when="($arrive['permitted'] ?? true) === true" label="Check in" :testid="$testid.'CheckIn'" class="w-100">
                                    <form method="post" action="{{ $arrive['action'] }}" class="mh-roster__form" data-testid="{{ $testid }}CheckIn">
                                        @csrf
                                        @if (is_string($arrive['key'] ?? null) && $arrive['key'] !== '')
                                            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $arrive['key'] }}">
                                        @endif
                                        <input type="hidden" name="{{ RosterActions::FROM_SHEET }}" value="1">
                                        <x-button variant="primary" class="w-100">Check in</x-button>
                                    </form>
                                </x-permitted-action>
                            @elseif ($item['type'] === 'complete' && is_string($complete['form'] ?? null) && $complete['form'] !== '')
                                <x-button variant="primary" class="w-100" :href="$complete['form']" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ROSTER" :when="($complete['permitted'] ?? true) === true" :testid="$testid.'MarkCompleted'">Mark completed</x-button>
                            @elseif ($item['type'] === 'complete')
                                <x-permitted-action :when="($complete['permitted'] ?? true) === true" label="Mark completed" :testid="$testid.'MarkCompleted'" class="w-100">
                                    <form method="post" action="{{ $complete['action'] }}" class="mh-roster__form" data-testid="{{ $testid }}MarkCompleted">
                                        @csrf
                                        @method('PUT')
                                        <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), $complete['tagForm'] ?? null, $complete['etag'] ?? null)" />
                                        <input type="hidden" name="{{ RosterActions::FROM_SHEET }}" value="1">
                                        <x-button variant="primary" class="w-100">Mark completed</x-button>
                                    </form>
                                </x-permitted-action>
                            @elseif ($item['type'] === 'notCompleted')
                                <x-button class="w-100" :href="$notCompleted['href']" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ROSTER" :when="($notCompleted['permitted'] ?? true) === true" :testid="$testid.'NotCompleted'">Did not complete</x-button>
                            @else
                                <x-permitted-action :when="($item['act']['permitted'] ?? true) === true" :label="$item['act']['words']" :testid="$testid.$item['act']['testid']" class="w-100">
                                    <form method="post" action="{{ $item['act']['action'] }}" class="mh-roster__form" data-testid="{{ $testid }}{{ $item['act']['testid'] }}">
                                        @csrf
                                        @if (strtoupper($item['act']['method']) !== 'POST')
                                            @method(strtoupper($item['act']['method']))
                                        @endif
                                        @if (array_key_exists('etag', $item['act']))
                                            <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), $item['act']['tagForm'] ?? null, $item['act']['etag'])" />
                                        @endif
                                        @foreach ($item['act']['fields'] ?? [] as $field => $value)
                                            <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                                        @endforeach
                                        <input type="hidden" name="{{ RosterActions::FROM_SHEET }}" value="1">
                                        @if (array_key_exists('pressed', $item['act']) && $item['act']['pressed'] !== null)
                                            <x-button :icon="$item['act']['pressed'] ? 'circle-check' : null" @class(['w-100', 'active' => $item['act']['pressed']]) :aria-pressed="$item['act']['pressed'] ? 'true' : 'false'">{{ $item['act']['words'] }}</x-button>
                                        @else
                                            <x-button class="w-100">{{ $item['act']['words'] }}</x-button>
                                        @endif
                                    </form>
                                </x-permitted-action>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
        @elseif ($section === 'sign' && $signs)
            <div class="mh-sheet-section" data-testid="{{ $testid }}SectionSign">
                <{{ $heading }} class="mh-sheet-section__title">Sign</{{ $heading }}>
                @if (is_array($codes))
                    @foreach ($codes['forms'] as $code)
                        <x-button variant="primary" class="w-100" :href="$code['href']" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ROSTER" :when="($codes['permitted'] ?? true) === true" :testid="$testid.'SigningCode'">{{ $code['words'] }}</x-button>
                    @endforeach
                @endif
                @if (is_array($email))
                    @foreach ($emailForms as $emailForm)
                        @php
                            $formFault = $emailForm['faulted'] ? $emailFault : null;
                        @endphp
                        <form method="post" action="{{ $email['action'] }}" class="{{ $emailForm['last'] ? 'mb-3' : 'mb-2' }}" data-testid="{{ $testid }}EmailLink">
                            @csrf
                            @if ($loop->first)
                                <p class="mb-1 fw-medium">Email the link</p>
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
            </div>
        @elseif ($section === 'registration' && ($messages !== null || $option !== null))
            <div class="mh-sheet-section" data-testid="{{ $testid }}SectionRegistration">
                <{{ $heading }} class="mh-sheet-section__title">Registration</{{ $heading }}>
                <div class="mh-sheet-section__pair">
                    @if ($messages !== null)
                        <x-button class="w-100" :href="$messages" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ROSTER" :testid="$testid.'Messages'">{{ (int) $messageCount > 0 ? 'Messages ('.(int) $messageCount.')' : 'Messages' }}</x-button>
                    @endif
                    @if ($option !== null)
                        <x-button class="w-100" :href="$option" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ROSTER" :testid="$testid.'ChangeOption'">Edit option</x-button>
                    @endif
                </div>
            </div>
        @endif
    @endforeach
    <footer class="mh-modal__actions">
        <x-button variant="link" :href="$back" :testid="($testid).'Close'" data-mh-modal-close>Close</x-button>
    </footer>
</section>
