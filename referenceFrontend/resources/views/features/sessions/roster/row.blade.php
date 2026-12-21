{{--
    One person on the roster (<x-feature::sessions.roster>), laid out for an instructor at the door: the photo (`photo`,
    its address, with `photoWidth` and `photoHeight`), 3rem square, where there is one, and where the page gives
    the address of the person's photo drawn large (`photoHref`), a link the modal opens, "Photo of {name}" to a
    screen reader, as the gallery's thumbnail is (<x-gallery.picture>), with script off a page of its own; the name; one
    short line under it; and on the right one button at most, then More. Every address and value is the
    page's: the row calls nothing and works nothing out.

    The line says what the person's state needs said, each with its words and its icon, so the colour is
    never the only sign. Not here yet: "with 3 guests" where they bring any (`guests`), "Not signed yet"
    in amber where something the session asks is left for them to sign (`signed` false), and "No-show" in
    amber where they are marked one (`noShow`). Waiting to sign (`arrived`, a check-in with no time, and
    `signed` false): the page's line of what is left and who still signs it (`waitingLine`), or "Waiting
    to sign" where it gives none, in amber and, under it, "Ask them to sign it on their phone." until a
    link is sent, then the page's line of where it went (`sent`), and the row has an amber edge. A person
    who arrived with nothing left to sign (`arrived`, `signed`) is drawn as not here yet. Here (`checkedInAt`, in the organization's time zone): the guests here
    (`guestsPresent` of `guests`), the time with the check icon in green, "Late" (`late`), "Left early"
    (`leftEarly`), and the certifications earned (`earned`, by name) where the page gives them. A person
    marked Did not complete (`notCompleted`) reads "Did not complete" in amber with the alert icon, here or
    once the marks can no longer be changed, and Mark completed stays their button, which replaces the mark
    (EVT-10). A person marked Did not complete in an earlier class of the program (`notCompletedBefore`)
    reads "Did not complete before" under the line, the note itself on their sheet. Where there are messages
    about the person's registration (`messages`, a count, EVT-46) and the page gives where their thread is
    (`messagesHref`), the row draws a badge before its button: the chat icon and the count, "{n} messages
    with {name}" to a screen reader, a link the modal opens, drawn filled (the kit's soft look) while any is
    unread to the person reading (`unread`, a count above zero) and plain otherwise.

    The one button, each a form of its own, so the row works with script off, and drawn only while the
    marks can be changed (`editable`): Check in, a POST to `checkIn` carrying the idempotency key `key`,
    for a person not here yet, a no-show included, since a person may arrive after all, and one who arrived
    and has nothing left to sign, whom it checks in; for a person here,
    where the page gives `completion` (the class has started and grants a
    certification), Mark completed, a PUT there, or a link to the form that names the certifications
    (`completionForm`), which the modal opens, and once set "Completed" with the check icon, drawn pressed,
    which a press undoes as a DELETE; either carries the version tag of the person's row of the roster
    that the page gives (`completionTag`), empty where it gives none. For a person waiting to sign, where the page gives `signing`
    (its `action` and `key`), Show code, a POST there with `delivery` `code`, the key and, where
    the page names what is left (`signing['documents']`, each its `documentId`, `title` and `key`), the
    first's `documentId`; where more than one is left, one such form for each, "Code: {title}",
    each with its own document and key, stacked; where
    `signing['permitted']` is false it is drawn disabled with the kit's sentence (<x-permitted-action>),
    whether or not the marks can be changed. Where the person may not take the attendance (`permitted`
    false) the one button, whichever it is, is drawn disabled with the kit's sentence in place of being
    left out, and More still opens the sheet, whose acts are drawn disabled the same way. Where no button
    is drawn for a person here, the time stands on the right in its place.

    On a class of an Onboarding program the page gives two more (App\Services\Portal\OnboardingRosterScreen).
    `onboarded`: the line of a person not here yet with nothing left to sign says "Onboarded", and the line of a person here adds
    "· Onboarded" after the time. `onboard`, for a person here (its `href`, `permitted` and `onboarded`):
    Onboard, a link to the person's page of steps, or the quiet Open in its place once they are onboarded,
    drawn before Mark completed where the row offers that too, whether or not the marks can be changed,
    and disabled with the kit's sentence where `permitted` is false. The time then stays in the line.

    More (`more`, the person's sheet, <x-feature::sessions.roster.sheet>) is the kit's secondary button with three dots, "More for" and
    the name to a screen reader, a link the modal opens; with script off it is a page of its own.

    Each form, the form that names the certifications and More name the parts of the teaching card their
    answer redraws (data-mh-target, App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ROSTER), the
    roster with its summary, its codes, Submit's count and the place of a check-in too early; the admin's
    attendance page draws the same parts. A press acts in place there (public/assets/parts.js), and the
    row keeps its place on the screen by the id the page gives it (`id`, passed to the row's element).
    Where the page drew none of those parts, the forms are sent as ordinary forms. A refusal of the row's
    own press (`refusal`, App\Support\Api\ShownRefusal) is drawn under its line, in the server's words. Where
    the marks can no longer be changed (`editable` false, the record's state) the row draws the words,
    "Completed" on the right where it is set, and no button, no More and no form. `testid` names the row.
    Show code, Check in, Mark completed and More each name themselves for the guided tour of the
    card (`data-mh-tour-target`, App\Support\Portal\TeachingCardTour), which lights the first on the page.

        <x-feature::sessions.roster.row name="Sample Person" :check-in="$checkIn" :key="$key" :more="$sheet" />
        <x-feature::sessions.roster.row name="Waiting Person" :signed="false" :arrived="true" :signing="$signing" sent="Link sent to s•••@g•••.com at 9:58" :more="$sheet" />
        <x-feature::sessions.roster.row name="Writing Person" :messages="2" :unread="1" :messages-href="$thread" :check-in="$checkIn" :key="$key" :more="$sheet" />
        <x-feature::sessions.roster.row name="Here Person" :guests="3" :guests-present="3" :checked-in-at="$at" :completion="$completion" :more="$sheet" />
        <x-feature::sessions.roster.row name="Onboarding Person" :checked-in-at="$at" :onboard="['href' => $steps, 'permitted' => true, 'onboarded' => false]" :more="$sheet" />

    `level`, where given, is the name of the pricing level the person registered as, drawn muted after the
    name, as the page gives it where the session offers several (EVT-43).

    The page chooses the look of the row's button by where the class stands: `checkInVariant` for Check in,
    primary unless the page says secondary (after the class's end, when arriving is the exception), and
    `completionVariant` for Mark completed, secondary unless the page says primary (after the end, when
    completion is the work). A page that gives no `checkIn` and no `completion` draws More alone.

    Classes: .mh-roster__row, .mh-roster__row--photo, .mh-roster__row--waiting, .mh-roster__photo, .mh-roster__photo-link,
    .mh-roster__who, .mh-roster__name, .mh-roster__line, .mh-roster__unsigned, .mh-roster__mark,
    .mh-roster__mark--in, .mh-roster__mark--done, .mh-roster__mark--absent, .mh-roster__mark--waiting,
    .mh-roster__hint, .mh-roster__aside, .mh-roster__form, .mh-roster__signs, .mh-roster__messages, .mh-roster__more.
--}}
@props(['name', 'checkIn' => null, 'completion' => null, 'more' => null, 'guests' => 0, 'signed' => true, 'checkedInAt' => null, 'completed' => false, 'key' => null, 'photo' => null, 'photoHref' => null, 'photoWidth' => null, 'photoHeight' => null, 'editable' => true, 'noShow' => false, 'late' => false, 'leftEarly' => false, 'arrived' => false, 'completionForm' => null, 'earned' => [], 'guestsPresent' => null, 'signing' => null, 'sent' => null, 'permitted' => true, 'refusal' => null, 'testid' => 'rosterRow', 'onboard' => null, 'onboarded' => false, 'waitingLine' => null, 'completionTag' => null, 'level' => null, 'notCompleted' => false, 'notCompletedBefore' => false, 'messages' => 0, 'messagesHref' => null, 'unread' => 0, 'checkInVariant' => 'primary', 'completionVariant' => 'secondary'])
@inject('organizationTime', 'App\Services\Admin\OrganizationTime')
@php
    $checkedIn = $checkedInAt instanceof \DateTimeInterface;
    $guestCount = max(0, (int) $guests);
    $waiting = ! $checkedIn && (bool) $arrived && ! $signed;
    $inAt = $checkedIn ? \DateTimeImmutable::createFromInterface($checkedInAt) : null;
    $hasPhoto = is_string($photo) && $photo !== '';
    $absent = ! $checkedIn && ! $waiting && (bool) $noShow;
    $earnedNames = array_values(array_filter((array) $earned, 'is_string'));
    $given = static fn (mixed $address): bool => is_string($address) && $address !== '';
    $offersCheckIn = $editable && ! $checkedIn && ! $waiting && $given($checkIn);
    $offersCompletion = $editable && $checkedIn && $given($completion);
    $opensForm = $offersCompletion && ! $completed && $given($completionForm);
    $offersMore = $editable && $given($more);
    $offersOnboard = $checkedIn && is_array($onboard) && $given($onboard['href'] ?? null);
    $onboardedShown = $onboarded === true;
    $present = $checkedIn && $guestCount > 0 ? max(0, min($guestCount, (int) ($guestsPresent ?? $guestCount))) : null;
    $timeAside = $checkedIn && ! $offersCompletion && ! $offersOnboard && ! ($completed && ! $editable);
    $signs = $waiting && is_array($signing) && $given($signing['action'] ?? null);
    $signsPermitted = $signs && $permitted === true && ($signing['permitted'] ?? true) === true;
    $offersSigning = $signs && (! $signsPermitted || $editable);
    $signChoices = $signs ? array_values(array_filter((array) ($signing['documents'] ?? []), static fn (mixed $choice): bool => is_array($choice) && is_string($choice['documentId'] ?? null) && is_string($choice['title'] ?? null))) : [];
@endphp
<li {{ $attributes->class(['mh-roster__row', 'mh-roster__row--photo' => $hasPhoto, 'mh-roster__row--waiting' => $waiting]) }} data-testid="{{ $testid }}">
    @if ($hasPhoto && $given($photoHref))
        <a class="mh-roster__photo-link" href="{{ $photoHref }}" data-mh-modal data-mh-page aria-label="Photo of {{ $name }}" data-testid="{{ $testid }}PhotoLink">
            <img class="mh-roster__photo" src="{{ $photo }}" @if ($photoWidth !== null) width="{{ (int) $photoWidth }}" @endif @if ($photoHeight !== null) height="{{ (int) $photoHeight }}" @endif alt="" loading="lazy" data-testid="{{ $testid }}Photo">
        </a>
    @elseif ($hasPhoto)
        <img class="mh-roster__photo" src="{{ $photo }}" @if ($photoWidth !== null) width="{{ (int) $photoWidth }}" @endif @if ($photoHeight !== null) height="{{ (int) $photoHeight }}" @endif alt="" loading="lazy" data-testid="{{ $testid }}Photo">
    @endif
    <div class="mh-roster__who">
        <span class="mh-roster__name" data-testid="{{ $testid }}Name">{{ $name }}</span>
        @if ($level !== null)
            <span class="text-secondary small" data-testid="{{ $testid }}Level">{{ $level }}</span>
        @endif
        @if ($waiting)
            <span class="mh-roster__line" data-testid="{{ $testid }}State">
                <span class="mh-roster__mark mh-roster__mark--waiting"><x-icon name="alert-triangle" /> {{ is_string($waitingLine) && $waitingLine !== '' ? $waitingLine : 'Waiting to sign' }}</span>
            </span>
            <span class="mh-roster__hint" data-testid="{{ $testid }}Hint">{{ is_string($sent) && $sent !== '' ? $sent : \App\Services\Portal\TeachingSignatureRequests::ASK }}</span>
        @elseif ($checkedIn)
            <span class="mh-roster__line" data-testid="{{ $testid }}State">
                @if ($present !== null)
                    <span data-testid="{{ $testid }}Guests">{{ $present === $guestCount ? $guestCount : $present.' of '.$guestCount }} {{ $guestCount === 1 ? 'guest' : 'guests' }} here</span>
                @endif
                @unless ($timeAside)
                    <span class="mh-roster__mark mh-roster__mark--in"><x-icon name="circle-check" /> <span class="visually-hidden">Checked in </span><time datetime="{{ $inAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z') }}">{{ $inAt->setTimezone($organizationTime->zone())->format('g:i') }}</time></span>
                @endunless
                @if ($onboardedShown)
                    <span class="mh-roster__mark" data-testid="{{ $testid }}Onboarded">{{ $timeAside ? 'Onboarded' : '· Onboarded' }}</span>
                @endif
                @if ($late)
                    <span class="mh-roster__mark">Late</span>
                @endif
                @if ($leftEarly)
                    <span class="mh-roster__mark">Left early</span>
                @endif
                @if ($notCompleted && ! $completed)
                    <span class="mh-roster__mark mh-roster__mark--absent" data-testid="{{ $testid }}NotCompleted"><x-icon name="alert-triangle" /> Did not complete</span>
                @endif
                @if ($completed && $editable && ! $offersCompletion)
                    <span class="mh-roster__mark mh-roster__mark--done"><x-icon name="circle-check" /> Completed</span>
                @endif
                @if ($completed && $earnedNames !== [])
                    <span class="mh-roster__mark" data-testid="{{ $testid }}Earned">{{ implode(', ', $earnedNames) }}</span>
                @endif
            </span>
        @elseif ($guestCount > 0 || ! $signed || $absent || ($onboardedShown && $signed))
            <span class="mh-roster__line" data-testid="{{ $testid }}State">
                @if ($onboardedShown && $signed)
                    <span class="mh-roster__mark" data-testid="{{ $testid }}Onboarded">Onboarded</span>
                @endif
                @if ($guestCount > 0)
                    <span>with {{ $guestCount }} {{ $guestCount === 1 ? 'guest' : 'guests' }}</span>
                @endif
                @if (! $signed)
                    <span class="mh-roster__unsigned"><x-icon name="alert-triangle" /> Not signed yet</span>
                @endif
                @if ($absent)
                    <span class="mh-roster__mark mh-roster__mark--absent"><x-icon name="alert-triangle" /> No-show</span>
                @endif
            </span>
        @endif
        @if ($notCompletedBefore)
            <span class="mh-roster__hint" data-testid="{{ $testid }}NotCompletedBefore">Did not complete before</span>
        @endif
        @if ($refusal !== null)
            <div class="mt-1" data-testid="{{ $testid }}Refused"><x-refusal :refusal="$refusal" /></div>
        @endif
    </div>
    <div class="mh-roster__aside">
        @if ((int) $messages > 0 && $given($messagesHref))
            <x-button :variant="(int) $unread > 0 ? 'soft' : 'secondary'" :href="$messagesHref" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ROSTER" class="mh-roster__messages"
                      :testid="$testid.'Messages'" :aria-label="(int) $messages.((int) $messages === 1 ? ' message' : ' messages').' with '.$name" :data-mh-unread="(int) $unread > 0 ? 'true' : null" icon="message-circle">{{ (int) $messages }}</x-button>
        @endif
        @if ($offersOnboard)
            @php($opens = ($onboard['onboarded'] ?? false) === true)
            <x-button :variant="$opens ? 'secondary' : 'primary'" :href="$onboard['href']" :of="$name" :testid="$testid.'Onboard'" :when="($onboard['permitted'] ?? false) === true">{{ $opens ? 'Open' : 'Onboard' }}</x-button>
        @endif
        @if ($offersSigning && count($signChoices) > 1)
            <div class="mh-roster__signs" data-testid="{{ $testid }}SigningCodes">
                @foreach ($signChoices as $choice)
                    <x-permitted-action :when="$signsPermitted" :label="'Code: '.$choice['title']" :testid="$testid.'SigningCode'">
                        <form method="post" action="{{ $signing['action'] }}" class="mh-roster__form" data-testid="{{ $testid }}SigningCode" data-mh-target="{{ \App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ROSTER }}">
                            @csrf
                            <input type="hidden" name="{{ \App\Services\Portal\TeachingSignatureRequests::DELIVERY }}" value="code">
                            <input type="hidden" name="{{ \App\Services\Portal\TeachingSignatureRequests::DOCUMENT }}" value="{{ $choice['documentId'] }}">
                            @if (is_string($choice['key'] ?? null) && $choice['key'] !== '')
                                <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $choice['key'] }}">
                            @endif
                            <x-button variant="primary" :of="'for '.$name" :data-mh-tour-target="$loop->first ? 'signingCode' : null">Code: {{ $choice['title'] }}</x-button>
                        </form>
                    </x-permitted-action>
                @endforeach
            </div>
        @elseif ($offersSigning)
            <x-permitted-action :when="$signsPermitted" label="Show code" :testid="$testid.'SigningCode'">
                <form method="post" action="{{ $signing['action'] }}" class="mh-roster__form" data-testid="{{ $testid }}SigningCode" data-mh-target="{{ \App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ROSTER }}">
                    @csrf
                    <input type="hidden" name="{{ \App\Services\Portal\TeachingSignatureRequests::DELIVERY }}" value="code">
                    @if ($signChoices !== [])
                        <input type="hidden" name="{{ \App\Services\Portal\TeachingSignatureRequests::DOCUMENT }}" value="{{ $signChoices[0]['documentId'] }}">
                    @endif
                    @if (is_string($signing['key'] ?? null) && $signing['key'] !== '')
                        <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $signing['key'] }}">
                    @endif
                    <x-button variant="primary" :of="'for '.($name)" data-mh-tour-target="signingCode">Show code</x-button>
                </form>
            </x-permitted-action>
        @elseif ($offersCheckIn)
            <x-permitted-action :when="$permitted === true" label="Check in" :testid="$testid.'CheckIn'">
                <form method="post" action="{{ $checkIn }}" class="mh-roster__form" data-testid="{{ $testid }}CheckIn" data-mh-target="{{ \App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ROSTER }}">
                    @csrf
                    @if ($key !== null && $key !== '')
                        <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $key }}">
                    @endif
                    <x-button :variant="$checkInVariant" :of="$name" data-mh-tour-target="checkIn">Check in</x-button>
                </form>
            </x-permitted-action>
        @elseif ($opensForm)
            <x-permitted-action :when="$permitted === true" label="Mark completed" :testid="$testid.'Completion'">
                <div class="mh-roster__form" data-testid="{{ $testid }}Completion">
                    <x-button :variant="$completionVariant" :href="$completionForm" :of="'for '.($name)" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ROSTER">Mark completed</x-button>
                </div>
            </x-permitted-action>
        @elseif ($offersCompletion)
            <x-permitted-action :when="$permitted === true" :label="$completed ? 'Completed' : 'Mark completed'" :testid="$testid.'Completion'">
                <form method="post" action="{{ $completion }}" class="mh-roster__form" data-testid="{{ $testid }}Completion" data-mh-target="{{ \App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ROSTER }}">
                    @csrf
                    @if ($completed)
                        @method('DELETE')
                        <x-record-tag :etag="$completionTag" />
                        <x-button variant="soft" icon="circle-check" class="mh-roster__done" aria-pressed="true" :of="'for '.$name.'. Press to undo'">Completed</x-button>
                    @else
                        @method('PUT')
                        <x-record-tag :etag="$completionTag" />
                        <x-button :variant="$completionVariant" :of="'for '.($name)" data-mh-tour-target="markCompleted">Mark completed</x-button>
                    @endif
                </form>
            </x-permitted-action>
        @elseif ($completed && ! $editable)
            <span class="mh-roster__mark mh-roster__mark--done" data-testid="{{ $testid }}Completed"><x-icon name="circle-check" /> Completed</span>
        @elseif ($timeAside)
            <span class="mh-roster__mark mh-roster__mark--in" data-testid="{{ $testid }}Time"><x-icon name="circle-check" /> <span class="visually-hidden">Checked in </span><time datetime="{{ $inAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z') }}">{{ $inAt->setTimezone($organizationTime->zone())->format('g:i') }}</time></span>
        @endif
        @if ($offersMore)
            <x-button :href="$more" class="mh-roster__more" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ROSTER" :testid="$testid.'More'" data-mh-tour-target="rowMore" :of="'More for '.$name"><span aria-hidden="true">&hellip;</span></x-button>
        @endif
    </div>
</li>
