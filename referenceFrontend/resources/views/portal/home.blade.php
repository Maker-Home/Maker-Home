{{--
    The member's home (App\Http\Controllers\Portal\Home\ShowHome): the person's name, then the calendar at
    the centre with the cards beside it on a wide screen, the membership and what is left to finish at the
    top of the side column. On a phone, under 62rem, the greeting is followed by the badge tile, what is
    left to finish, the calendar and the rest. There the membership card is hidden by the stylesheet and
    stays in the markup for the portal's script; it is still shown while it offers Become a member, Join
    again or Keep membership, which nothing else on the home offers. The badge tile leads to the badge
    page and is drawn only once that page exists, that is once the route `portal.badge` is defined. Each
    card shows what one operation answered, or the API's refusal in its own words; a card with nothing to
    tell says so in a plain sentence, or is not drawn where the plan says it is not.

    The Announcements card ($announcements, announcements.card) stands at the top, over the calendar, and
    is not drawn where there is none.

    The cards a person works from stand first with the membership and what is left to finish: the Admin
    card, and the first cards later packages add (App\Support\Portal\PortalSlots::firstCards), as Utilities
    and Teaching are. They are above the calendar on a phone and at the top of the side column on a wide
    screen. The other cards stand below the calendar on a phone and under the month on a wide screen.

    The calendar is what the server lists for the person ($calendar, App\Support\Calendar\CalendarShown),
    with its three views.

    The membership card carries the name and the sentence for the portal's own script, which keeps them on
    the phone for the offline page, with the moment they were read (POR-3); it carries them only when both
    were read. $paidThrough is the last day paid for, and $endsOn the day it ends where it has one, in words.
    $neverMember is whether no membership ever covered them, so the card offers to become a member, and
    $lapsedOrEnded whether theirs lapsed or ended, so it offers to join again, as themselves
    (App\Http\Controllers\Public\Join\ShowPlans). $membershipNotEnded leads, as Manage membership, to Billing, where the
    membership's card is, for one that has not ended, and $toKeep is a membership canceled that the card offers to keep. $emailToConfirm is the address for messages
    while it is not confirmed; $secondFactorMissing whether the person holds a role with no second factor;
    $agreementsDue the agreements they are not current in, each with the way to its signing page, which comes
    back to the home. $balance is null where there is nothing owed,
    overdue or in credit. $waiting is null for a person with no role, or how many of the queues given to them hold something,
    for the Admin card. $blockedUntil is the day a block from registering for missed classes ends, in words,
    while one holds; the warning under the greeting says it on a phone and wide alike. $noShowWarning is the
    warning for a missed class not yet acknowledged, first in To finish, and $noShowMissedOn the day its class
    ended, in words; beside Acknowledge, Appeal where $noShowAppealOffered, which opens the appeal's form in
    the modal (EVT-22), or the appeal's status in words ($noShowAppealStatus) once one is on file.

    Every press acts in place (public/assets/parts.js). The membership's card is the part
    ShowHome::STANDING, which Keep membership redraws; To finish is the part ShowHome::TO_FINISH, always
    drawn and empty where nothing is left, which Acknowledge and Send the link again redraw, and Appeal and
    Sign now, which open their pages in the modal, redraw when they close. Each part is drawn as its contents,
    so the column's gaps are as before. An event of the calendar opens its panel in the modal, which runs no
    script of its own, so the page loads assets/formFits.js, which shows the ways to pay of the member's side
    only while "Another card" is chosen.
--}}
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyAmount')
@use('App\Http\Controllers\Portal\Agreements\AgreementReturn')
@use('App\Http\Controllers\Portal\Home\ShowHome')
@use('App\Http\Controllers\Portal\Membership\ReactivateMembership')
@use('App\Http\Controllers\Portal\Payments\ShowPayments')
@inject('slots', 'App\Support\Portal\PortalSlots')
@php
    $emailLinkRefused = $faults->refusalFor(ShowHome::EMAIL_LINK_FORM);
    $noShowRefused = $faults->refusalFor(ShowHome::NO_SHOW_FORM);
    $toFinish = $noShowWarning !== null || $noShowRefused !== null || $emailToConfirm !== null || $emailLinkRefused !== null || $secondFactorMissing || $agreementsDue !== [] || $agreementsRefused !== null;
    $offersMembership = $neverMember || $lapsedOrEnded || $toKeep !== null;
    $badgePage = \Illuminate\Support\Facades\Route::has('portal.badge');
@endphp
<x-layouts.portal title="Home">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <div class="mh-page-header">
        <div class="mh-page-header__text">
            <h1 class="page-title" data-testid="greeting">{{ $person !== null ? 'Hello, '.$person->displayName : 'Your portal' }}</h1>
        </div>
    </div>
    @if ($blockedUntil !== null)
        <div class="alert alert-warning" role="status" data-testid="registrationBlocked">You can't register for classes until {{ $blockedUntil }}. The classes you're registered for are still yours.</div>
    @endif
    @include('admin.shared.done')
    @include('announcements.card', ['announcements' => $announcements])

    <x-calendar :feed="$calendar" id="calendar" title="Upcoming" testid="calendar" views>
        <x-slot:first>
            @if ($badgePage)
                <x-badge-tile :href="route('portal.badge')" />
            @endif
            <div id="homeStanding" data-mh-part>
            @if ($recordRefused !== null)
                <x-refusal :refusal="$recordRefused" />
            @else
                <section @class(['card', 'mh-card', 'mh-wide-only' => ! $offersMembership]) aria-labelledby="standingTitle" data-testid="standing"
                         @if ($standing !== null) data-mh-keep data-name="{{ $person?->displayName }}" data-standing="{{ $standing }}" @endif>
                    <div class="card-header"><h2 class="card-title" id="standingTitle">Your membership</h2></div>
                    <div class="card-body">
                        <p @class(['mb-0' => $planName === null]) data-testid="standingWords">{{ $standing }}</p>
                        @if ($planName !== null)
                            <p @class(['text-secondary', 'mb-0' => $paidThrough === null && $endsOn === null, 'mb-1' => $paidThrough !== null || $endsOn !== null])>Plan: {{ $planName }}</p>
                            @if ($endsOn !== null)
                                <p class="mb-0 text-secondary" data-testid="endsOn">Ends on {{ $endsOn }}</p>
                            @elseif ($paidThrough !== null)
                                <p class="mb-0 text-secondary" data-testid="paidThrough">Paid through {{ $paidThrough }}</p>
                            @endif
                        @endif
                        @if ($faults->refusalFor(ShowPayments::MEMBERSHIP_FORM) !== null)
                            <div class="mt-3"><x-refusal :refusal="$faults->refusalFor(ShowPayments::MEMBERSHIP_FORM)" /></div>
                        @endif
                        @if ($neverMember)
                            <a class="btn btn-primary mt-3" href="{{ route('join') }}" data-testid="standingJoin">Become a member</a>
                        @elseif ($lapsedOrEnded)
                            <a class="btn btn-primary mt-3" href="{{ route('join') }}" data-testid="standingJoin">Join again</a>
                        @endif
                        @if ($toKeep !== null || $membershipNotEnded)
                            <div class="d-flex flex-wrap gap-2 mt-3">
                                @if ($toKeep !== null)
                                    <form method="post" action="{{ route('portal.membership.keep', ['membershipId' => $toKeep->id]) }}" data-testid="standingKeep" data-mh-target="{{ \App\Http\Controllers\Portal\Home\ShowHome::STANDING }}">
                                        @csrf
                                        <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Portal\Payments\ShowPayments::MEMBERSHIP_FORM, $toKeep->etag)" />
                                        @method('DELETE')
                                        <input type="hidden" name="{{ ReactivateMembership::FROM_FIELD }}" value="{{ ReactivateMembership::FROM_HOME }}">
                                        <button type="submit" class="btn btn-primary">Keep membership</button>
                                    </form>
                                @endif
                                @if ($membershipNotEnded)
                                    <a class="btn btn-outline-primary" href="{{ route('portal.payments') }}" data-testid="standingManage">Manage membership</a>
                                @endif
                            </div>
                        @endif
                    </div>
                </section>
            @endif
            </div>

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
                                    <p class="mb-2">You missed {{ $noShowWarning->eventTitle }} on {{ $noShowMissedOn }}. Missing another can block you from registering.</p>
                                    <form method="post" action="{{ route('portal.home.noShowAcknowledgment', ['eventRegistrationId' => $noShowWarning->registrationId]) }}" data-mh-target="{{ \App\Http\Controllers\Portal\Home\ShowHome::TO_FINISH }}">
                                        @csrf
                                        @method('PUT')
                                        <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Portal\Home\ShowHome::NO_SHOW_FORM, $noShowTag)" />
                                        <button type="submit" class="btn btn-sm btn-outline-primary">Acknowledge</button>
                                    </form>
                                    @if ($noShowAppealOffered)
                                        <a class="btn btn-sm btn-outline-secondary mt-2" href="{{ route('portal.noShowAppeal.show', ['eventRegistrationId' => $noShowWarning->registrationId, \App\Http\Controllers\Portal\NoShows\NoShowAppealForm::FROM => \App\Http\Controllers\Portal\NoShows\NoShowAppealForm::FROM_HOME]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Home\ShowHome::TO_FINISH }}" data-testid="noShowAppeal">Appeal</a>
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
                                        <button type="submit" class="btn btn-sm btn-outline-primary">Send the link again</button>
                                    </form>
                                @endif
                            </li>
                        @endif
                        @if ($secondFactorMissing)
                            <li class="list-group-item" data-testid="setUpSecondFactor">
                                <p class="mb-2">You have a role, and a role works only once you sign in with a second factor.</p>
                                <a class="btn btn-sm btn-outline-primary" href="{{ route('portal.secondFactors') }}">Set up a second factor</a>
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
                                <a class="btn btn-sm btn-outline-primary" href="{{ route('portal.agreements.sign', ['documentId' => $agreement->documentId, 'versionNumber' => $agreement->currentVersionNumber, AgreementReturn::FROM => AgreementReturn::FROM_HOME]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Home\ShowHome::TO_FINISH }}" data-testid="agreementDueSign">Sign now</a>
                            </li>
                        @endforeach
                    </ul>
                </x-card>
            @endif
            </div>
            @if ($waiting !== null)
                <x-card title="Admin" id="adminTitle" testid="adminCard" :href="route('admin.home')" more="Admin home">
                    @if ($waitingRefused !== null)
                        <x-refusal :refusal="$waitingRefused" />
                    @else
                        <p class="mb-0" data-testid="adminNeeds">{{ $waiting === 0 ? 'Nothing needs attention' : ($waiting === 1 ? '1 thing needs attention' : $waiting.' things need attention') }}</p>
                    @endif
                </x-card>
            @endif
            @foreach ($slots->firstCards() as $card)
                @include($card)
            @endforeach
        </x-slot:first>

        @if ($balance !== null)
            <x-card title="What you owe" id="balanceTitle" testid="balance" :href="route('portal.payments')" more="Billing">
                <dl class="row mb-0">
                    <dt class="col-7">You owe</dt>
                    <dd class="col-5 text-end" data-testid="owed">{{ MoneyAmount::shown($balance->owed->amount, $balance->owed->currency) }}</dd>
                    <dt class="col-7">Of that, overdue</dt>
                    <dd class="col-5 text-end" data-testid="overdue">{{ MoneyAmount::shown($balance->overdue->amount, $balance->overdue->currency) }}</dd>
                    <dt class="col-7">In credit</dt>
                    <dd class="col-5 text-end mb-0" data-testid="inCredit">{{ MoneyAmount::shown($balance->inCredit->amount, $balance->inCredit->currency) }}</dd>
                </dl>
            </x-card>
        @endif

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
