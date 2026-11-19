{{--
    A class's roster on the member's side (App\Http\Controllers\Portal\Teaching\ShowTeachingCard,
    POR-12), in the order an instructor works, for a phone first: one column, and from 62rem the top part
    in a column on the left with the roster on the right, so its buttons sit by the names (.mh-teach).

    The top: the title, one line of when and where ($whenWhere), the meetings as a choice by date
    ($meetings, for a class of several), and the summary ($summary, #cardFacts): "0 of 4 here" large,
    the guests, how many wait on the waiver in amber, how many completed, the person's own times muted;
    once attendance is submitted, "Attendance submitted" in green with the counts in their place. A
    refusal of a mark is drawn above it, in the server's words, and the sentence that something was done;
    a check-in or Start class answered as too early ($early) draws there the kit's confirm box with the
    server's words and one button (admin.events.earlyCheckIn).

    Under the summary: Start class ($time['start'], a timed class
    until it is pressed) as the main button, End class ($time['end']) behind the kit's "are you sure",
    then the scan panel (portal.teaching.scanPanel), full width, with the answer to the last scan and its
    offers, then Add a walk-in ($walkIn['make']), soft and full width, except while a code is open or a
    person pays with it, when the code panel stands in its place; it sends the hidden form
    #walkInNewCode, as the code panel's New code and Add another walk-in do, and Close sends #walkInClose;
    then the kit's code panel (<x-code-panel>) of the newest code, open with the address the code opens held
    for public/assets/portal/walkIn.js to draw as a QR code, or "Turn on scripts to show the code." with
    script off, and, hidden, "The code could not be drawn. Reload the page.", which the script shows where
    the encoder cannot load; paying; used; or ended; and the line that counts people paying. Under it,
    while the class is not canceled and its attendance not submitted ($signing), the code panel of the
    code to sign the waiver (#signingPanel), with its own lines, open, signed or ended, drawn as the
    walk-in's is; its New code sends the hidden form #signingNewCode and Close sends #signingClose.

    The roster (#cardRoster): a refusal of it ($rosterRefused) in its place, and otherwise its groups
    ($groups), each <x-roster> with a heading and its count, each person a row of the kit
    (<x-roster.row>) with one button and More; a person waiting on the waiver has Show code to sign and
    the line of where their newest link went. Under it, Submit attendance ($submit) as the main button
    behind a box that counts what is about to be submitted (#submitCounts). At the very foot, under a rule
    and quiet: the notice of a request that waits ($pending) with its reason, the day it was asked and
    Withdraw, and the two buttons ($ask), each opening its form in the modal.

    Where the person may not take the attendance ($permitted false, the class's own answer), each of
    those controls is drawn disabled with the kit's sentence (<x-permitted-action>), in place of being
    left out: Scan a code, Add a walk-in ($walkInWithheld, while the class is not canceled and its
    attendance not submitted), Submit attendance, and each row's one button; More still opens the sheet,
    whose acts are drawn disabled the same way. Once the attendance is submitted the rows are words for
    them ($editable false).

    From the page a scan comes back to, public/assets/portal/scan.js takes the panel's answer line, the
    summary (#cardFacts), the roster (#cardRoster) and the count of Submit attendance (#submitCounts), each
    by its id; walkIn.js takes those and the walk-in's and the code to sign's parts by theirs.

    The practice class (App\Http\Controllers\Portal\Teaching\Practice\ShowPracticeCard, POR-21) is drawn
    by this view with made-up values and $practice given: at the top a one-line banner that says so
    ($practice['banner']), with Take the tour (<x-tour.start>) and Start over at its end, a form to
    $practice['startOver']; the scan panel shown, with no camera; public/assets/portal/scan.js not loaded;
    and the guided tour of the card ($practice['tour'], App\Support\Portal\TeachingCardTour, <x-tour>),
    to start by itself the first time, which first opens $practice['tourAddress'] to set the class for it
    and starts at once on the card that comes back ($practice['tourNow']). Each control a step lights names
    itself with `data-mh-tour-target`. $practice is not given for a real class.

    A real class's card draws nothing of the tour but, at the top, the notice that offers it on the practice
    class (<x-tour.offer>), shown once in a browser, and in the head the small link Take the tour
    (<x-tour.again>), shown once the offer has ended; both lead to the practice class set for the tour, and
    load public/assets/tour.js alone, never the library.
--}}
@use('App\Enums\CodePanelState')
@use('App\Http\Controllers\Portal\Teaching\ShowTeachingCard')
@use('App\Services\Portal\TeachingSignatureRequests')
@use('App\Services\Portal\TeachingWalkIns')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Portal\PortalShell')
@use('App\Support\Portal\TeachingCardTour')
@php
    $practice ??= null;
    $signing ??= null;
    $permitted ??= true;
    $walkInWithheld ??= false;
@endphp
<x-layouts.portal :title="$event->title">
    <x-slot:scripts>
        @if ($scan !== null && $permitted && $practice === null)
            <script src="/assets/portal/scan.js?v={{ (int) filemtime(public_path('assets/portal/scan.js')) }}" defer></script>
        @endif
        @if ($walkIn !== null || ($signing ?? null) !== null)
            <script src="/assets/portal/walkIn.js?v={{ (int) filemtime(public_path('assets/portal/walkIn.js')) }}" defer></script>
        @endif
    </x-slot:scripts>
    @if ($practice !== null)
        <div class="alert alert-info mh-teach__banner" role="status" data-testid="practiceBanner">
            <p class="mb-0">{{ $practice['banner'] }}</p>
            <div class="d-flex flex-wrap gap-2">
                <x-tour.start class="btn-sm" />
                <form method="post" action="{{ $practice['startOver'] }}" data-testid="practiceStartOver">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-sm mh-btn--soft">Start over</button>
                </form>
            </div>
        </div>
    @else
        <x-tour.offer :tour="TeachingCardTour::tour()" :href="route('portal.teaching.practice.tour')" class="mb-3">{{ TeachingCardTour::OFFER }}</x-tour.offer>
    @endif
    <x-page-header :title="$event->title" :back="$back" back-label="Teaching">@if ($whenWhere !== '')<span data-testid="classWhen">{{ $whenWhere }}</span>@endif
        @if ($practice === null)
            <x-slot:actions><x-tour.again :tour="TeachingCardTour::tour()" :href="route('portal.teaching.practice.tour')" /></x-slot:actions>
        @endif
    </x-page-header>
    @include('admin.shared.done')
    @if ($early !== null)
        @include('admin.events.earlyCheckIn', ['early' => $early])
    @elseif ($faults->form !== null && $faults->refusal !== null)
        <div class="mb-3" id="markRefused" data-testid="markRefused"><x-refusal :refusal="$faults->refusal" /></div>
    @endif

    <div class="mh-teach">
        <div class="mh-teach__top">
            @if ($meetings !== [])
                <x-chips label="Meetings" :chips="$meetings" data-testid="meetingChoice" />
            @endif

            <div id="cardFacts">
                @if ($summary['submitted'] !== null)
                    <div class="mh-teach__summary mh-teach__summary--done" role="status" data-testid="attendanceSubmitted">
                        <p class="mh-teach__done"><x-icon name="circle-check" /> Attendance submitted</p>
                        @if ($summary['submitted'] !== '' || $summary['times'] !== null)
                            <p class="mh-teach__counts" data-testid="submittedCounts">{{ trim($summary['submitted'].' '.($summary['times'] ?? '')) }}</p>
                        @endif
                    </div>
                @elseif ($summary['here'] !== null && $summary['of'] !== null)
                    <div class="mh-teach__summary" data-testid="classSummary" data-mh-tour-target="classSummary">
                        <p class="mh-teach__here"><span class="mh-teach__count">{{ $summary['here'] }}</span> of {{ $summary['of'] }} here</p>
                        <p class="mh-teach__counts">
                            @if ($summary['guests'] !== null)
                                <span data-testid="summaryGuests">{{ $summary['guests'] }}</span>
                            @endif
                            @if ($summary['completed'] > 0)
                                <span data-testid="summaryCompleted">{{ $summary['completed'] }} completed</span>
                            @endif
                            @if ($summary['waiting'] > 0)
                                <span class="mh-teach__waiting" data-testid="summaryWaiting"><x-icon name="alert-triangle" /> {{ $summary['waiting'] }} waiting on the waiver</span>
                            @endif
                            @if ($summary['times'] !== null)
                                <span class="mh-teach__times" data-testid="teachingTimeWords">{{ $summary['times'] }}</span>
                            @endif
                        </p>
                    </div>
                @endif
            </div>

            @if ($time !== null && ($time['start'] !== null || $time['end'] !== null))
                <div class="mh-teach__time" data-testid="teachingTime">
                    @if ($time['start'] !== null)
                        <form method="post" action="{{ $time['start'] }}" data-testid="startClass" data-mh-tour-target="startClass">
                            @csrf
                            @method('PUT')
                            <button type="submit" class="btn btn-primary w-100">Start class</button>
                        </form>
                    @endif
                    @if ($time['end'] !== null)
                        <x-confirm-action id="endClassBox" testid="endClass" label="End class" title="End class?" confirm="End class" method="put" tone="primary"
                                          :action="$time['end']" />
                    @endif
                </div>
            @endif

            @if ($walkIn !== null)
                <div id="walkInForms" hidden>
                    @if ($walkIn['make'] !== null)
                        <form method="post" action="{{ $walkIn['make']['action'] }}" id="{{ ShowTeachingCard::WALK_IN_FORM }}">
                            @csrf
                            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $walkIn['make']['key'] }}">
                        </form>
                    @endif
                    <form method="post" action="{{ $walkIn['close'] }}" id="walkInClose">
                        @csrf
                        @method('DELETE')
                    </form>
                </div>
            @endif

            @if ($scan !== null)
                <x-permitted-action :when="$permitted" label="Scan a code" testid="scanPanelButton" class="w-100 mb-3">
                    @include('portal.teaching.scanPanel', ['scan' => $scan, 'practice' => $practice !== null])
                </x-permitted-action>
            @endif

            @if ($walkIn !== null)
                <div id="walkInPanel" data-mh-walk-in data-mh-walk-in-live="{{ $walkIn['live'] ? 'true' : 'false' }}"
                     data-mh-walk-in-encoder="/{{ PortalShell::ENCODER }}?v={{ (int) filemtime(public_path(PortalShell::ENCODER)) }}">
                    @if ($walkIn['make'] !== null && ! in_array($walkIn['panel']['state'] ?? null, [CodePanelState::Open, CodePanelState::Paying], true))
                        <button type="submit" form="{{ ShowTeachingCard::WALK_IN_FORM }}" class="btn mh-btn--soft w-100" data-testid="addWalkIn">Add a walk-in</button>
                    @endif
                    @if ($walkIn['panel'] !== null)
                        <x-code-panel :state="$walkIn['panel']['state']" :name="$walkIn['panel']['name']" :new-code-form="ShowTeachingCard::WALK_IN_FORM"
                                      close-form="walkInClose" :let-in-form="ShowTeachingCard::WALK_IN_FORM" data-mh-tour-target="walkInCode">
                            @if ($walkIn['panel']['address'] !== null)
                                <span data-mh-walk-in-code="{{ $walkIn['panel']['address'] }}"></span>
                                <span data-mh-walk-in-failed data-testid="walkInCodeFailed" hidden>The code could not be drawn. Reload the page.</span>
                                <noscript>Turn on scripts to show the code.</noscript>
                            @endif
                        </x-code-panel>
                    @endif
                </div>
                <div id="walkInPaying">
                    @if (TeachingWalkIns::payingLine($walkIn['paying']) !== null)
                        <p class="alert alert-warning mb-0" role="status" data-testid="walkInPaying"><x-icon name="hourglass" /> {{ TeachingWalkIns::payingLine($walkIn['paying']) }}</p>
                    @endif
                </div>
            @elseif ($walkInWithheld)
                <x-permitted-action :when="$permitted" label="Add a walk-in" testid="addWalkIn" class="w-100" />
            @endif

            @if ($signing !== null)
                @include('portal.teaching.signingPanel', ['signing' => $signing])
            @endif
        </div>

        <div class="mh-teach__roster">
            <div id="cardRoster">
                @if ($rosterRefused !== null)
                    <div data-testid="rosterRefused"><x-refusal :refusal="$rosterRefused" /></div>
                @elseif ($groups === [] && $summary['submitted'] === null)
                    <x-empty icon="user" testid="nobodyRegistered">No one is registered.</x-empty>
                @else
                    @foreach ($groups as $group)
                        <x-roster :heading="$group['heading']" :count="count($group['rows'])" :testid="$group['testid']">
                            @foreach ($group['rows'] as $row)
                                <x-roster.row :name="$row['line']->name" :guests="$row['line']->guests" :waiver-signed="$row['line']->waiverSigned"
                                              :checked-in-at="$row['line']->checkedInAt" :completed="$row['line']->completed" :no-show="$row['line']->noShow"
                                              :late="$row['line']->late" :left-early="$row['line']->leftEarly" :photo="$row['photo']" :editable="$editable"
                                              :check-in="$row['checkIn']" :key="$row['key']" :arrived="$row['line']->arrived"
                                              :completion="$row['completion']" :completion-form="$row['completionForm']" :earned="$row['earned']"
                                              :guests-present="$row['line']->guestsPresent" :more="$row['more']"
                                              :signing="$row['signing'] ?? null" :sent="$row['sent'] ?? null" :permitted="$permitted" />
                            @endforeach
                        </x-roster>
                    @endforeach
                @endif
            </div>

            @if ($submit !== null)
                <div class="mh-teach__submit" data-testid="submitAttendance" data-mh-tour-target="submitAttendance">
                    <x-permitted-action :when="$permitted" :label="$submit['label']" testid="submitBox">
                        <x-confirm-action id="submitAttendanceBox" :label="$submit['label']" :title="$submit['label'].'?'" :confirm="$submit['label']" tone="primary"
                                          :action="$submit['action']" testid="submitBox">
                            <x-slot:fields>
                                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $submit['key'] }}">
                            </x-slot:fields>
                            <p class="mb-0" id="submitCounts" data-testid="submitCounts">{{ $submit['words'] }}@if ($submit['paying'] !== null)<br><span data-testid="submitPaying">{{ $submit['paying'] }}</span>@endif</p>
                        </x-confirm-action>
                    </x-permitted-action>
                </div>
            @endif

            @if ($pending !== null || $ask !== null)
                <div class="mh-teach__foot" data-testid="classActs">
                    @if ($pending !== null)
                        <div class="alert alert-info" role="status" data-testid="changeRequestPending">
                            <p class="mb-1 fw-medium">{{ $pending['words'] }}</p>
                            @if ($pending['reason'] !== null)
                                <p class="mb-1" data-testid="changeRequestReason">{{ $pending['reason'] }}</p>
                            @endif
                            @if ($pending['asked'] !== null)
                                <p class="mb-2 text-secondary" data-testid="changeRequestAsked">Asked {{ $pending['asked'] }}</p>
                            @endif
                            <x-confirm-action id="withdrawChangeRequest" testid="withdrawBox" label="Withdraw" title="Withdraw this request?" confirm="Withdraw" method="delete"
                                              :action="$pending['withdraw']" small />
                        </div>
                    @endif
                    @if ($ask !== null)
                        <div class="mh-teach__asks" data-testid="askForChange" data-mh-tour-target="askForChange">
                            <a class="btn btn-sm btn-outline-secondary" href="{{ $ask['move'] }}" data-mh-modal data-testid="askToMove">{{ $ask['moveWords'] }}</a>
                            <a class="btn btn-sm btn-outline-secondary" href="{{ $ask['cancel'] }}" data-mh-modal data-testid="askToCancel">{{ $ask['cancelWords'] }}</a>
                        </div>
                    @endif
                </div>
            @endif
        </div>
    </div>
    @if ($practice !== null)
        <x-tour :tour="$practice['tour']" auto :prepare="$practice['tourAddress']" :now="$practice['tourNow']" />
    @endif
</x-layouts.portal>
