{{--
    One person on the roster (<x-roster>): the photo (`photo`, its address, with `photoWidth` and
    `photoHeight`), 3rem square, where there is one, and nothing in its place where there is none; the
    name; under it one line, drawn only where it has something to say, with how many guests they bring
    (`guests`) and "Waiver not signed" where they have not signed the waiver the event asks
    (`waiverSigned`); then the state, "Not checked in", "No-show" (`noShow`) with the warning's icon,
    "Arrived, waiver not signed" (`arrived`, a check-in with no time while the waiver waits) in amber with
    the warning's icon, or "Checked in" with the time (`checkedInAt`, in the organization's time zone), and
    "Completed" where the mark is set (`completed`), with under it the certifications earned (`earned`, by
    name) where the page gives them; then the buttons, each a form of its own, so the row works with script off.

    The first sends to `checkIn`: "Check in" as a POST, carrying the idempotency key `key` where one is
    given, or, once checked in or arrived, "Undo" as a DELETE. Where `noShowAction` is given and the person
    is neither checked in nor arrived, a quiet "No-show" beside it sends a PUT there, or, once marked, "Undo" a DELETE; "Check
    in" stays, since a person may arrive after all. The last sends to `completion`: "Mark completed" as a
    PUT or, once completed, "Undo" as a DELETE; "Mark completed" is disabled while the person is not
    checked in. Where `completionForm` is given, "Mark completed" is a link to that form's page in place
    of the PUT, which the modal opens. Once checked in, where `checkInChange` is given, a line under the buttons holds two
    toggles, "Late" (`late`) and "Left early" (`leftEarly`), each a PATCH there carrying its one field
    with the value it would change to; a set mark is drawn pressed, with the check icon. Where no toggle
    is drawn, a set mark is said in words in the state.

    Once checked in at the meeting shown, where `guestsPresent` is given for a person who brings guests,
    the line says "Guests here: 2 of 3" in place of how many they bring; where `guestsChange` is given,
    two small buttons beside it, "One guest fewer" and "One guest more" to a screen reader, each a PATCH
    there carrying `guestsPresent` one lower or one higher, each drawn only where it has somewhere to go.

    Where the class has an ID check step (`identityChecked` not null) the line says "ID not checked", in
    the colour and with the icon of "Waiver not signed", with a small "Check ID", a link to the form's page
    `identityCheck`, which the modal opens; or "ID checked", in the colour of a thing done, with a small
    "Photo", a link to the photo's form `orientationPhoto`. Each link is drawn only where it is given.

    Where the marks can no longer be changed (`editable` false) the row draws the words and no button and
    no form. Every address and value is the page's: the row calls nothing and works nothing out. Each
    button names the person to a screen reader, and each state has its words and its icon, so the colour
    is never the only sign. `testid` names the row.

        <x-roster.row name="Sample Person" :guests="2" :waiver-signed="false" :checked-in-at="$arrived"
            :completed="false" :late="true" :check-in="$checkIn" :completion="$completion" :key="$key"
            :no-show-action="$noShow" :check-in-change="$change" />
        <x-roster.row name="Waiting Person" :waiver-signed="false" :arrived="true" :check-in="$checkIn"
            :completion="$completion" />
        <x-roster.row name="Guest Person" :guests="3" :guests-present="2" :guests-change="$change" :checked-in-at="$arrived"
            :identity-checked="false" :identity-check="$checkForm" :check-in="$checkIn" :completion="$completion" />

    Classes: .mh-roster__row, .mh-roster__row--photo, .mh-roster__row--wide, .mh-roster__photo,
    .mh-roster__who, .mh-roster__name, .mh-roster__line, .mh-roster__waiver, .mh-roster__state,
    .mh-roster__mark, .mh-roster__mark--in, .mh-roster__mark--done, .mh-roster__mark--absent, .mh-roster__mark--arrived,
    .mh-roster__actions, .mh-roster__form, .mh-roster__toggles, .mh-roster__toggle, .mh-roster__guests,
    .mh-roster__step, .mh-roster__step--needed, .mh-roster__step--done, .mh-roster__small.
--}}
@props(['name', 'checkIn', 'completion', 'guests' => 0, 'waiverSigned' => true, 'checkedInAt' => null, 'completed' => false, 'key' => null, 'photo' => null, 'photoWidth' => null, 'photoHeight' => null, 'editable' => true, 'noShow' => false, 'late' => false, 'leftEarly' => false, 'noShowAction' => null, 'checkInChange' => null, 'arrived' => false, 'completionForm' => null, 'earned' => [], 'guestsPresent' => null, 'guestsChange' => null, 'identityChecked' => null, 'identityCheck' => null, 'orientationPhoto' => null, 'testid' => 'rosterRow'])
@inject('organizationTime', 'App\Services\Admin\OrganizationTime')
@php
    $checkedIn = $checkedInAt instanceof \DateTimeInterface;
    $guestCount = max(0, (int) $guests);
    $waiting = ! $checkedIn && (bool) $arrived;
    $inAt = $checkedIn ? \DateTimeImmutable::createFromInterface($checkedInAt) : null;
    $hasPhoto = is_string($photo) && $photo !== '';
    $absent = ! $checkedIn && ! $waiting && (bool) $noShow;
    $earnedNames = array_values(array_filter((array) $earned, 'is_string'));
    $opensForm = is_string($completionForm) && $completionForm !== '';
    $offersNoShow = $editable && ! $checkedIn && ! $waiting && is_string($noShowAction) && $noShowAction !== '';
    $offersToggles = $editable && $checkedIn && is_string($checkInChange) && $checkInChange !== '';
    $toggles = [
        ['field' => 'late', 'set' => (bool) $late, 'word' => 'Late', 'before' => 'Mark '.$name.' ', 'testid' => 'Late'],
        ['field' => 'leftEarly', 'set' => (bool) $leftEarly, 'word' => 'Left early', 'before' => 'Mark '.$name.' as ', 'testid' => 'LeftEarly'],
    ];
    $present = $checkedIn && $guestCount > 0 && $guestsPresent !== null ? max(0, min($guestCount, (int) $guestsPresent)) : null;
    $offersGuests = $editable && $present !== null && is_string($guestsChange) && $guestsChange !== '';
    $guestSteps = [
        ['to' => $present === null ? null : $present - 1, 'glyph' => '−', 'words' => 'One guest fewer', 'testid' => 'Fewer'],
        ['to' => $present === null ? null : $present + 1, 'glyph' => '+', 'words' => 'One guest more', 'testid' => 'More'],
    ];
    $asksId = $identityChecked !== null;
    $idDone = $identityChecked === true;
    $idLink = ! $editable ? null : ($idDone ? $orientationPhoto : $identityCheck);
    $idLink = is_string($idLink) && $idLink !== '' ? $idLink : null;
@endphp
<li {{ $attributes->class(['mh-roster__row', 'mh-roster__row--photo' => $hasPhoto, 'mh-roster__row--wide' => $offersNoShow]) }} data-testid="{{ $testid }}">
    @if ($hasPhoto)
        <img class="mh-roster__photo" src="{{ $photo }}" @if ($photoWidth !== null) width="{{ (int) $photoWidth }}" @endif @if ($photoHeight !== null) height="{{ (int) $photoHeight }}" @endif alt="" loading="lazy" data-testid="{{ $testid }}Photo">
    @endif
    <div class="mh-roster__who">
        <span class="mh-roster__name" data-testid="{{ $testid }}Name">{{ $name }}</span>
        @if ($guestCount > 0 || ! $waiverSigned || $asksId)
            <span class="mh-roster__line">
                @if ($present !== null)
                    <span class="mh-roster__guests" data-testid="{{ $testid }}Guests">
                        <span>Guests here: {{ $present }} of {{ $guestCount }}</span>
                        @if ($offersGuests)
                            @foreach ($guestSteps as $step)
                                @if ($step['to'] >= 0 && $step['to'] <= $guestCount)
                                    <form method="post" action="{{ $guestsChange }}" class="mh-roster__form" data-testid="{{ $testid }}Guests{{ $step['testid'] }}">
                                        @csrf
                                        @method('PATCH')
                                        <input type="hidden" name="guestsPresent" value="{{ $step['to'] }}">
                                        <button type="submit" class="btn btn-sm btn-outline-secondary mh-roster__small"><span aria-hidden="true">{{ $step['glyph'] }}</span><span class="visually-hidden">{{ $step['words'] }} for {{ $name }}</span></button>
                                    </form>
                                @endif
                            @endforeach
                        @endif
                    </span>
                @elseif ($guestCount > 0)
                    <span>{{ $guestCount }} {{ $guestCount === 1 ? 'guest' : 'guests' }}</span>
                @endif
                @if (! $waiverSigned)
                    <span class="mh-roster__waiver"><x-icon name="alert-triangle" /> Waiver not signed</span>
                @endif
                @if ($asksId)
                    <span @class(['mh-roster__step', 'mh-roster__step--done' => $idDone, 'mh-roster__step--needed' => ! $idDone]) data-testid="{{ $testid }}Id">
                        @if ($idDone)
                            <span class="mh-roster__mark"><x-icon name="circle-check" /> ID checked</span>
                        @else
                            <span class="mh-roster__mark"><x-icon name="alert-triangle" /> ID not checked</span>
                        @endif
                        @if ($idLink !== null)
                            <a @class(['btn', 'btn-sm', 'mh-roster__small', 'btn-outline-secondary' => $idDone, 'btn-outline-primary' => ! $idDone]) href="{{ $idLink }}" data-mh-modal data-testid="{{ $testid }}{{ $idDone ? 'OrientationPhoto' : 'CheckId' }}">{{ $idDone ? 'Photo' : 'Check ID' }}<span class="visually-hidden"> for {{ $name }}</span></a>
                        @endif
                    </span>
                @endif
            </span>
        @endif
    </div>
    <p class="mh-roster__state" data-testid="{{ $testid }}State">
        @if ($inAt !== null)
            <span class="mh-roster__mark mh-roster__mark--in"><x-icon name="circle-check" /> Checked in <time datetime="{{ $inAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z') }}">{{ $inAt->setTimezone($organizationTime->zone())->format('g:i A') }}</time></span>
            @if (! $offersToggles)
                @foreach ($toggles as $toggle)
                    @if ($toggle['set'])
                        <span class="mh-roster__mark">{{ $toggle['word'] }}</span>
                    @endif
                @endforeach
            @endif
        @elseif ($waiting)
            <span class="mh-roster__mark mh-roster__mark--arrived"><x-icon name="alert-triangle" /> Arrived, waiver not signed</span>
        @elseif ($absent)
            <span class="mh-roster__mark mh-roster__mark--absent"><x-icon name="alert-triangle" /> No-show</span>
        @else
            <span class="mh-roster__mark">Not checked in</span>
        @endif
        @if ($completed)
            <span class="mh-roster__mark mh-roster__mark--done"><x-icon name="circle-check" /> Completed</span>
            @if ($earnedNames !== [])
                <span class="mh-roster__mark" data-testid="{{ $testid }}Earned">{{ implode(', ', $earnedNames) }}</span>
            @endif
        @endif
    </p>
    @if ($editable)
        <div class="mh-roster__actions">
            <form method="post" action="{{ $checkIn }}" class="mh-roster__form" data-testid="{{ $testid }}CheckIn">
                @csrf
                @if ($checkedIn || $waiting)
                    @method('DELETE')
                    <button type="submit" class="btn btn-outline-secondary w-100">Undo<span class="visually-hidden"> check-in for {{ $name }}</span></button>
                @else
                    @if ($key !== null && $key !== '')
                        <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $key }}">
                    @endif
                    <button type="submit" class="btn btn-primary w-100">Check in<span class="visually-hidden"> {{ $name }}</span></button>
                @endif
            </form>
            @if ($offersNoShow)
                <form method="post" action="{{ $noShowAction }}" class="mh-roster__form" data-testid="{{ $testid }}NoShow">
                    @csrf
                    @if ($absent)
                        @method('DELETE')
                        <button type="submit" class="btn btn-ghost-secondary w-100">Undo<span class="visually-hidden"> no-show for {{ $name }}</span></button>
                    @else
                        @method('PUT')
                        <button type="submit" class="btn btn-ghost-secondary w-100"><span class="visually-hidden">Mark {{ $name }} a </span>No-show</button>
                    @endif
                </form>
            @endif
            @if (! $completed && $checkedIn && $opensForm)
                <div class="mh-roster__form" data-testid="{{ $testid }}Completion">
                    <a class="btn btn-outline-primary w-100" href="{{ $completionForm }}" data-mh-modal>Mark completed<span class="visually-hidden"> for {{ $name }}</span></a>
                </div>
            @else
                <form method="post" action="{{ $completion }}" class="mh-roster__form" data-testid="{{ $testid }}Completion">
                    @csrf
                    @if ($completed)
                        @method('DELETE')
                        <button type="submit" class="btn btn-outline-secondary w-100">Undo<span class="visually-hidden"> completed for {{ $name }}</span></button>
                    @else
                        @method('PUT')
                        <button type="submit" class="btn btn-outline-primary w-100" @disabled(! $checkedIn)>Mark completed<span class="visually-hidden"> for {{ $name }}</span></button>
                    @endif
                </form>
            @endif
        </div>
        @if ($offersToggles)
            <div class="mh-roster__toggles" data-testid="{{ $testid }}Toggles">
                @foreach ($toggles as $toggle)
                    <form method="post" action="{{ $checkInChange }}" class="mh-roster__form" data-testid="{{ $testid }}{{ $toggle['testid'] }}">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="{{ $toggle['field'] }}" value="{{ $toggle['set'] ? '0' : '1' }}">
                        <button type="submit" @class(['btn', 'btn-outline-secondary', 'w-100', 'mh-roster__toggle', 'active' => $toggle['set']]) aria-pressed="{{ $toggle['set'] ? 'true' : 'false' }}">@if ($toggle['set'])<x-icon name="circle-check" /> @endif<span class="visually-hidden">{{ $toggle['before'] }}</span>{{ $toggle['word'] }}</button>
                    </form>
                @endforeach
            </div>
        @endif
    @endif
</li>
