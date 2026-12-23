{{--
    The member's home (App\Http\Controllers\Portal\Home\ShowHome): no title is drawn, and the page's one
    main heading, Home, is read only by a screen reader. The calendar stands at the centre with the cards
    beside it on a wide screen, Utilities (portal.home.utilities) and what is left to finish at the top of the
    side column. On a phone, under 62rem, the page starts with Utilities, whose first tile there is the
    membership's QR code, then what is left to finish, the calendar and the rest. The home has no membership
    card: the membership's facts are on Billing (POR-19). Each card shows what one operation answered, or the API's refusal in its own words; a card with
    nothing to tell says so in a plain sentence, or is not drawn where the plan says it is not.

    The Announcements card ($announcements, announcements.card) stands at the top, over the calendar, and
    is not drawn where there is none.

    The cards a person works from stand first with what is left to finish: the first cards the portal's areas add (App\Support\Portal\PortalSlots::firstCards), as Teaching
    is. They are above the calendar on a phone and at the top of the side column on a wide
    screen. The other cards stand below the calendar on a phone and under the month on a wide screen.

    The calendar is what the server lists for the person ($calendar, App\Support\Calendar\CalendarShown),
    with its three views.

    At the top, the standing (portal.home.standing, the part ShowHome::STANDING): a warning only where the
    membership's standing asks something of the person or stops it counting. $emailToConfirm is the address for messages
    while it is not confirmed; $secondFactorMissing whether the person holds a role with no second factor;
    $agreementsDue the agreements they are not current in, each with the way to its signing page, which comes
    back to the home. What a person owes is on Billing, never here. $blockedUntil is the day a block from registering for missed classes ends, in words,
    while one holds; the warning at the top of the page says it on a phone and wide alike. $noShowWarning is the
    warning for a missed class that is not acknowledged, first in To finish, and $noShowMissedOn the day its class
    ended, in words; beside Acknowledge, Appeal where $noShowAppealOffered, which opens the appeal's form in
    the modal (EVT-22), or the appeal's status in words ($noShowAppealStatus) once one is on file.

    Every press acts in place (public/assets/parts.js). Keep membership redraws ShowHome::STANDING; To finish is the part ShowHome::TO_FINISH, always
    drawn and empty where nothing is left, which Acknowledge and Send the link again redraw, and Appeal and
    Sign now, which open their pages in the modal, redraw when they close. Each part is drawn as its contents,
    so the part adds no gap to the column. A session of the calendar opens its panel in the modal, which runs no
    script of its own, so the page loads assets/formFits.js, which shows the ways to pay of the member's side
    only while "Another card" is chosen.
--}}
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyAmount')
@use('App\Http\Controllers\Portal\Agreements\AgreementReturn')
@use('App\Http\Controllers\Portal\Home\ShowHome')
@inject('slots', 'App\Support\Portal\PortalSlots')
@php
    $emailLinkRefused = $faults->refusalFor(ShowHome::EMAIL_LINK_FORM);
    $noShowRefused = $faults->refusalFor(ShowHome::NO_SHOW_FORM);
    $toFinish = $noShowWarning !== null || $noShowRefused !== null || $emailToConfirm !== null || $emailLinkRefused !== null || $secondFactorMissing || $agreementsDue !== [] || $agreementsRefused !== null;
@endphp
<x-layouts.portal title="Home">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Home" visually-hidden data-testid="pageTitle" />
    @if ($blockedUntil !== null)
        <x-alert tone="warning" data-testid="registrationBlocked">You can't register for classes until {{ $blockedUntil }}. The classes you're registered for are still yours.</x-alert>
    @endif
    @include('portal.home.standing')
    @include('announcements.card', ['announcements' => $announcements])

    <x-calendar :feed="$calendar" id="calendar" title="Upcoming" testid="calendar" views>
        <x-slot:first>
            @include('portal.home.utilities')
            <div id="homeToFinish" data-mh-part>
            @if ($toFinish)
                <x-card title="To finish" id="toFinishTitle" testid="toFinish" flush>
                    <ul class="list-group list-group-flush">
                        @if ($noShowWarning !== null || $noShowRefused !== null)
                            <li class="list-group-item" data-testid="noShowWarning">
                                @if ($noShowRefused !== null)
                                    <x-refusal :refusal="$noShowRefused" />
                                @endif
                                @if ($noShowWarning !== null)
                                    <p class="mb-2">You missed {{ $noShowWarning->session->name }} on {{ $noShowMissedOn }}. Missing another can block you from registering.</p>
                                    <form method="post" action="{{ route('portal.home.noShowAcknowledgment', ['registrationId' => $noShowWarning->registrationId]) }}" data-mh-target="{{ \App\Http\Controllers\Portal\Home\ShowHome::TO_FINISH }}">
                                        @csrf
                                        @method('PUT')
                                        <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Portal\Home\ShowHome::NO_SHOW_FORM, $noShowTag)" />
                                        <x-button small>Acknowledge</x-button>
                                    </form>
                                    @if ($noShowAppealOffered)
                                        <x-button small :href="route('portal.noShowAppeal.show', ['registrationId' => $noShowWarning->registrationId, \App\Http\Controllers\Portal\NoShows\NoShowAppealForm::FROM => \App\Http\Controllers\Portal\NoShows\NoShowAppealForm::FROM_HOME])" modal :target="\App\Http\Controllers\Portal\Home\ShowHome::TO_FINISH" testid="noShowAppeal" class="mt-2">Appeal</x-button>
                                    @elseif ($noShowAppealStatus !== null)
                                        <p class="mt-2 mb-0 text-secondary" data-testid="noShowAppealStatus">{{ $noShowAppealStatus }}</p>
                                    @endif
                                @endif
                            </li>
                        @endif
                        @if ($emailToConfirm !== null || $emailLinkRefused !== null)
                            <li class="list-group-item" data-testid="confirmEmail">
                                @if ($emailLinkRefused !== null)
                                    <x-refusal :refusal="$emailLinkRefused" />
                                @endif
                                @if ($emailToConfirm !== null)
                                    <p class="mb-2">Confirm your address for messages, {{ $emailToConfirm }}, with the link sent to it. Until then, messages to it leave out what you typed.</p>
                                    <form method="post" action="{{ route('portal.home.emailLink') }}" data-mh-target="{{ \App\Http\Controllers\Portal\Home\ShowHome::TO_FINISH }}">
                                        @csrf
                                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $emailLinkKey }}">
                                        <x-button small>Send the link again</x-button>
                                    </form>
                                @endif
                            </li>
                        @endif
                        @if ($secondFactorMissing)
                            <li class="list-group-item" data-testid="setUpSecondFactor">
                                <p class="mb-2">You have a role, and a role works only once you sign in with a second factor.</p>
                                <x-button small :href="route('portal.security.signIn')">Set up a second factor</x-button>
                            </li>
                        @endif
                        @if ($agreementsRefused !== null)
                            <li class="list-group-item" data-testid="agreementsRefused">
                                <x-refusal :refusal="$agreementsRefused" />
                            </li>
                        @endif
                        @foreach ($agreementsDue as $agreement)
                            <li class="list-group-item" data-testid="agreementDue">
                                <p class="mb-2">You have not signed the current version of {{ $agreement->title }}.</p>
                                <x-button small :href="route('portal.agreements.sign', ['documentId' => $agreement->documentId, 'versionNumber' => $agreement->currentVersionNumber, AgreementReturn::FROM => AgreementReturn::FROM_HOME])" modal :target="\App\Http\Controllers\Portal\Home\ShowHome::TO_FINISH" testid="agreementDueSign">Sign now</x-button>
                            </li>
                        @endforeach
                    </ul>
                </x-card>
            @endif
            </div>
            @foreach ($slots->firstCards() as $card)
                @include($card)
            @endforeach
        </x-slot:first>

        @if ($children !== [])
            <x-card title="Your children" id="childrenTitle" testid="children" flush>
                <div class="list-group list-group-flush">
                    @foreach ($children as $child)
                        <a class="list-group-item list-group-item-action" href="{{ route('portal.profile.child', ['personId' => $child->id]) }}">{{ $child->name }}<span class="visually-hidden">: their contact details</span></a>
                    @endforeach
                </div>
            </x-card>
        @endif

        @foreach ($slots->cards() as $card)
            @include($card)
        @endforeach
    </x-calendar>
</x-layouts.portal>
