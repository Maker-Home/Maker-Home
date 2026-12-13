{{--
    A class's roster on the member's side (App\Http\Controllers\Portal\Teaching\ShowTeachingCard,
    POR-12), in the order an instructor works, for a phone first: one column, and from 62rem the top part
    in a column on the left with the roster on the right, so its buttons sit by the names (.mh-teach).

    The top: the title, one line of when and where ($whenWhere), under it the class's documents, the ones
    its course carries that the server gives and then the class's own links, as one line "Documents:
    {title}, {title}", each a link (portal.documents.carried), the meetings as a choice by date
    ($meetings, for a class of several), and the summary ($summary, #cardFacts): "0 of 4 here" large,
    the guests, how many wait to sign in amber, how many completed, the person's own times muted;
    once attendance is submitted, "Attendance submitted" in green with the counts in their place. Above
    it, the sentence that something was done; a check-in or Start class answered as too early ($early)
    draws there the kit's confirm box with the server's words and one button (admin.events.earlyCheckIn).

    Under the summary: Start class ($time['start'], a timed class
    until it is pressed) as the main button, End class ($time['end']) behind the kit's "are you sure",
    then the scan panel (portal.teaching.scanPanel), full width, with the answer to the last scan and its
    offers, then Add a walk-in ($walkIn['make']), soft and full width, except while a code is open or a
    person pays with it, when the code panel stands in its place; it sends the hidden form
    #walkInNewCode, as the code panel's New code and Add another walk-in do, and Close sends #walkInClose;
    then the kit's code panel (<x-code-panel>, #walkInCodePanel) of the newest code, open with the address the code opens held
    for public/assets/portal/walkIn.js to draw as a QR code, or "Turn on scripts to show the code." with
    script off, and, hidden, "The code could not be drawn. Reload the page.", which the script shows where
    the encoder cannot load; paying; used, naming everyone on the roster by it (TeachingWalkIns::usedWords()); or ended; and the line that counts people paying. Under it,
    while the class is not canceled and its attendance not submitted ($signing), the code panel of the
    code to sign (#signingPanel), with its own lines, open, signed or ended, drawn as the walk-in's is,
    saying the title of the document it asks, and, once
    one is signed, what is still left ($signing['words']); its New code sends the hidden form #signingNewCode and Close sends #signingClose.

    The roster (#cardRoster): a refusal of it ($rosterRefused) in its place, and otherwise its groups
    ($groups), each <x-feature::events.roster> with a heading and its count, each person a row of the kit
    (<x-feature::events.roster.row>) with one button and More; a person waiting to sign has Show code to sign, one for each
    document where more than one is left, "Show code to sign {title}", each asking its document, and the
    line of where their newest link went. The waiting group is "Waiting to sign", and each waiting row
    says what is left, from the server's `toSign`; a person who arrived with nothing left is under Not
    here yet, with Check in. Under it, Submit attendance ($submit) as the main button
    behind a box that counts what is about to be submitted (#submitCounts). Under it the card of the
    check-in tablets (hardware.tablet.card, #checkInTablets), whose presses redraw it alone. At the very foot, under a rule
    and quiet: the notice of a request that waits ($pending) with its reason, the day it was asked and
    Withdraw, the two buttons ($ask), each opening its form in the modal, Message the class
    ($message, portal.teaching.messageAct) and Links ($linksAct, portal.teaching.linksAct), before Edit the
    course. Under the foot, on a real class, the person's own reimbursement requests ($reimbursements, PAY-78,
    #cardReimbursements): each one line, its amount (with what was approved where less), what it was for, its way and
    where it stands, the treasurer's reason under one that has one, and Withdraw behind the kit's "are you
    sure" beside one that waits; then Ask for a reimbursement, opening its form in the modal
    (portal.reimbursements.ask, the form Billing opens, with the class named), drawn disabled with the kit's sentence for a person who may not ask.

    Every press acts in place (public/assets/parts.js). The card's parts, each drawn always, empty where it
    shows nothing, so a press can name it: the place of a press too early (#cardEarly); the summary
    (#cardFacts); Start class and End class (#cardTime); the scan panel (#cardScan); the walk-in's and
    the code to sign's forms and panels (#cardCodes); the roster (#cardRoster); Submit attendance
    (#cardSubmit); the foot (#cardFoot). The parts of the top column are drawn as their contents, so its
    gaps stay as they were. Each press names the parts it redraws by a set of the controller: a row's
    press, More and its sheet, Show code to sign and the code to sign's buttons the roster's
    (ShowTeachingCard::ROSTER); a scan, the scan's Check in and the walk-in's buttons the roster's with
    the scan panel (SCAN); Start class and End class the top (TIME); Withdraw and Ask to move and Ask to
    cancel the foot (FOOT), Withdraw of a reimbursement request and Ask for a reimbursement the asks
    (REIMBURSEMENTS), Links the head and the foot (LINKS), but Move and Cancel class, made at once ($ask['atOnce']), whose saved form
    leads to the page drawn whole; Submit attendance all of them (WHOLE). A meeting chosen redraws them
    all, with the header (#cardHead), whose line says when the meeting is, and the choice (#meetingChips),
    at the meeting's own address. End class, Submit attendance and
    Withdraw are behind the kit's "are you sure", answered in the dialog. A code panel that a press opens
    is scrolled into view and focused (data-mh-reveal). The codes, the summary and the roster are drawn as
    they were when the page was loaded, and the browser's reload shows them as they now are. A meeting's chip
    is a link to another page.

    A refusal of a press is drawn beside it, inside the part it redraws, in the server's words ($refused,
    ShowTeachingCard::refusals()): a row's in that row, Start class's and End class's over them, a scan's
    in the scan's place, the walk-in's by its panel, Submit's over its button, Withdraw's in the foot;
    one that names no place of the card as a notice. What the last press did is the page's notice
    (<x-notices>), said from $faults.

    Where the person may not take the attendance ($permitted false, the class's own answer), each of
    those controls is drawn disabled with the kit's sentence (<x-permitted-action>), in place of being
    left out: Scan a code, Add a walk-in ($walkInWithheld, while the class is not canceled and its
    attendance not submitted), and each row's one button; Submit attendance by the class's own answer for
    submitting ($submit['permitted']), which is not always the one for taking; More still opens the sheet,
    whose acts are drawn disabled the same way. Once the attendance is submitted the rows are words for
    them ($editable false).

    public/assets/portal/scan.js keeps the camera open across a scan and any press that redraws the scan
    panel; walkIn.js draws each open code again once its part is redrawn.

    The practice class (docs/design.md EVT-48, POR-21) is drawn as any class, which the server answers it as,
    with $practice given: at the top a one-line banner that says so ($practice['banner']), with the tour's "?"
    button (<x-tour.start>) and Start over at its end, a form to $practice['startOver']; and the guided tour of
    the card ($practice['tour'], App\Support\Portal\TeachingCardTour, <x-tour>), to start by itself the first
    time, which first opens $practice['tourAddress'] to set the class for it and starts at once on the card
    that comes back ($practice['tourNow']). Each control a step lights names itself with
    `data-mh-tour-target`. Drawn with its attendance submitted ($practice['done']), the banner holds a mark,
    data-mh-practice-done, by which public/assets/portal/practice.js keeps that the person did the practice
    class. $practice is not given for a real class.

    A real class's card draws nothing of the tour but, at the top, the notice that offers it on the practice
    class (<x-tour.offer>), shown once in a browser, and in the head the small "?" link
    (<x-tour.again>), shown once the offer has ended; both lead to the practice class set for the tour
    ($tourPage), and load public/assets/tour.js alone, never the library. Both are drawn only where the
    class's roster type offers the tour and the server lists a practice class ($tourPage not null), which is
    written for the standard roster.

    The screen of the class's roster type gives each row what it draws beyond the card's own
    (ShowTeachingCard, App\Support\Portal\RosterScreen): on an Onboarding class, "Onboarded" in the line
    ($row['onboarded']) and, for a person here, Onboard or Open ($row['onboard']); and it words Submit's box.
--}}
@use('App\Enums\CodePanelState')
@use('App\Http\Controllers\Portal\Teaching\ShowTeachingCard')
@use('App\Services\Portal\TeachingSignatureRequests')
@use('App\Services\Portal\TeachingWalkIns')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\InstructorPay\ReimbursementWords')
<x-notices.from :faults="$faults" />
@use('App\Support\Portal\PortalShell')
@use('App\Support\Portal\TeachingCardTour')
@php
    $practice ??= null;
    $signing ??= null;
    $permitted ??= true;
    $walkInWithheld ??= false;
    $refused ??= ShowTeachingCard::refusals(new \App\Support\Admin\FormFaults, false);
    $tourPage ??= null;
    $tablets ??= null;
    $editCourse ??= null;
    $message ??= null;
    $linksAct ??= null;
@endphp
<x-layouts.portal :title="$event->title">
    <x-slot:scripts>
        @if ($scan !== null && $permitted)
            <script src="/assets/portal/scan.js?v={{ (int) filemtime(public_path('assets/portal/scan.js')) }}" defer></script>
        @endif
        @if (($linksAct['allowed'] ?? false) === true)
            <script src="/assets/orderRows.js?v={{ (int) filemtime(public_path('assets/orderRows.js')) }}" defer></script>
        @endif
        @if ($walkIn !== null || ($signing ?? null) !== null)
            <script src="/assets/portal/walkIn.js?v={{ (int) filemtime(public_path('assets/portal/walkIn.js')) }}" defer></script>
        @endif
        @if (($practice['done'] ?? false) === true)
            <script src="/assets/portal/practice.js?v={{ (int) filemtime(public_path('assets/portal/practice.js')) }}" defer></script>
        @endif
        @if (($editCourse['allowed'] ?? false) === true)
            @include('admin.documents.editorAssets')
        @endif
    </x-slot:scripts>
    @if ($practice !== null)
        <x-alert tone="info" class="mh-teach__banner" data-testid="practiceBanner">
            <p class="mb-0">{{ $practice['banner'] }}</p>
            @if ($practice['done'])
                <span hidden data-testid="practiceDone" data-mh-practice-done></span>
            @endif
            <div class="d-flex flex-wrap gap-2">
                <x-tour.start class="btn-sm" />
                <form method="post" action="{{ $practice['startOver'] }}" data-testid="practiceStartOver" data-mh-page>
                    @csrf
                    <x-button variant="soft" small>Start over</x-button>
                </form>
            </div>
        </x-alert>
    @elseif ($tourPage !== null)
        <x-tour.offer :tour="TeachingCardTour::tour()" :href="$tourPage" class="mb-3">{{ TeachingCardTour::OFFER }}</x-tour.offer>
    @endif
    <x-page-header :title="$event->title" :back="$back" back-label="Classes" part="cardHead">@if ($whenWhere !== '')<span data-testid="classWhen">{{ $whenWhere }}</span>@endif
        @if (($event->documents ?? []) !== [] || ($event->links ?? []) !== [])
            <span class="d-block">@include('portal.documents.carried', ['documents' => $event->documents ?? [], 'links' => $event->links ?? [], 'layout' => 'inline', 'testid' => 'classDocuments'])</span>
        @endif
        @if ($practice === null && $tourPage !== null)
            <x-slot:actions><x-tour.again :tour="TeachingCardTour::tour()" :href="$tourPage" /></x-slot:actions>
        @endif
    </x-page-header>
    @if ($refused['page'] !== null)
        <x-refusal :refusal="$refused['page']" notice />
    @endif
    <div id="cardEarly" data-mh-part>
        @if ($early !== null)
            @include('admin.events.earlyCheckIn', ['early' => $early])
        @endif
    </div>

    <div class="mh-teach">
        <div class="mh-teach__top">
            @if ($meetings !== [])
                <x-chips id="meetingChips" data-mh-part label="Meetings" :chips="$meetings" target="cardHead meetingChips {{ \App\Http\Controllers\Portal\Teaching\ShowTeachingCard::WHOLE }}" data-testid="meetingChoice" />
            @endif

            <div id="cardFacts" data-mh-part>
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
                                <span class="mh-teach__waiting" data-testid="summaryWaiting"><x-icon name="alert-triangle" /> {{ $summary['waiting'] }} waiting to sign</span>
                            @endif
                            @if ($summary['times'] !== null)
                                <span class="mh-teach__times" data-testid="teachingTimeWords">{{ $summary['times'] }}</span>
                            @endif
                        </p>
                    </div>
                @endif
            </div>

            <div id="cardTime" data-mh-part>
                @if ($refused['time'] !== null)
                    <div data-testid="timeRefused"><x-refusal :refusal="$refused['time']" /></div>
                @endif
                @if ($time !== null && ($time['start'] !== null || $time['end'] !== null))
                    <div class="mh-teach__time" data-testid="teachingTime">
                        @if ($time['start'] !== null)
                            <form method="post" action="{{ $time['start'] }}" data-testid="startClass" data-mh-tour-target="startClass" data-mh-target="{{ \App\Http\Controllers\Portal\Teaching\ShowTeachingCard::TIME }}">
                                @csrf
                                @method('PUT')
                                <x-button variant="primary" class="w-100">Start class</x-button>
                            </form>
                        @endif
                        @if ($time['end'] !== null)
                            <x-confirm-action id="endClassBox" testid="endClass" label="End class" title="End class?" confirm="End class" method="put" tone="primary"
                                              :action="$time['end']" :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::TIME" />
                        @endif
                    </div>
                @endif
            </div>

            <div id="cardScan" data-mh-part>
                @if ($refused['scan'] !== null)
                    <div data-testid="scanRefused"><x-refusal :refusal="$refused['scan']" /></div>
                @endif
                @if ($scan !== null)
                    <x-permitted-action :when="$permitted" label="Scan a code" testid="scanPanelButton" class="w-100 mb-3">
                        @include('portal.teaching.scanPanel', ['scan' => $scan])
                    </x-permitted-action>
                @endif
            </div>

            <div id="cardCodes" data-mh-part>
                @if ($refused['walkIn'] !== null)
                    <div data-testid="walkInRefused"><x-refusal :refusal="$refused['walkIn']" /></div>
                @endif
                @if ($walkIn !== null)
                    <div id="walkInForms" hidden>
                        @if ($walkIn['make'] !== null)
                            <form method="post" action="{{ $walkIn['make']['action'] }}" id="{{ ShowTeachingCard::WALK_IN_FORM }}" data-mh-target="{{ \App\Http\Controllers\Portal\Teaching\ShowTeachingCard::SCAN }}">
                                @csrf
                                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $walkIn['make']['key'] }}">
                            </form>
                        @endif
                        <form method="post" action="{{ $walkIn['close'] }}" id="walkInClose" data-mh-target="{{ \App\Http\Controllers\Portal\Teaching\ShowTeachingCard::SCAN }}">
                            @csrf
                            @method('DELETE')
                        </form>
                    </div>
                    <div id="walkInPanel" data-mh-walk-in
                         data-mh-walk-in-encoder="/{{ PortalShell::ENCODER }}?v={{ (int) filemtime(public_path(PortalShell::ENCODER)) }}">
                        @if ($walkIn['make'] !== null && ! in_array($walkIn['panel']['state'] ?? null, [CodePanelState::Open, CodePanelState::Paying], true))
                            <x-button variant="soft" testid="addWalkIn" class="w-100" form="{{ ShowTeachingCard::WALK_IN_FORM }}">Add a walk-in</x-button>
                        @endif
                        @if ($walkIn['panel'] !== null)
                            <x-code-panel :state="$walkIn['panel']['state']" :used="TeachingWalkIns::usedWords($walkIn['panel']['names'])" :new-code-form="ShowTeachingCard::WALK_IN_FORM"
                                          close-form="walkInClose" :let-in-form="ShowTeachingCard::WALK_IN_FORM" data-mh-tour-target="walkInCode"
                                          id="walkInCodePanel" :data-mh-reveal="$walkIn['panel']['state'] === CodePanelState::Open">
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
                            <x-alert tone="warning" class="mb-0" data-testid="walkInPaying"><x-icon name="hourglass" /> {{ TeachingWalkIns::payingLine($walkIn['paying']) }}</x-alert>
                        @endif
                    </div>
                @elseif ($walkInWithheld)
                    <x-permitted-action :when="$permitted" label="Add a walk-in" testid="addWalkIn" class="w-100" />
                @endif

                @if ($signing !== null)
                    @include('portal.teaching.signingPanel', ['signing' => $signing, 'words' => $signing['words'] ?? null])
                @endif
            </div>
        </div>

        <div class="mh-teach__roster">
            <div id="cardRoster" data-mh-part>
                @if ($rosterRefused !== null)
                    <div data-testid="rosterRefused"><x-refusal :refusal="$rosterRefused" /></div>
                @elseif ($groups === [] && $summary['submitted'] === null)
                    <x-empty icon="user" testid="nobodyRegistered">No one is registered.</x-empty>
                @else
                    @include('portal.teaching.levelCounts', ['event' => $event, 'lines' => array_map(static fn (array $row): \App\Support\Events\RosterLine => $row['line'], array_merge([], ...array_map(static fn (array $group): array => $group['rows'], $groups)))])
                    @foreach ($groups as $group)
                        <x-feature::events.roster :heading="$group['heading']" :count="count($group['rows'])" :testid="$group['testid']">
                            @foreach ($group['rows'] as $row)
                                <x-feature::events.roster.row :id="'rosterRow-'.$row['line']->registrationId" :name="$row['line']->name" :guests="$row['line']->guests" :signed="$row['line']->signed"
                                              :checked-in-at="$row['line']->checkedInAt" :completed="$row['line']->completed" :not-completed="$row['line']->notCompletedAt !== null" :not-completed-before="$row['line']->notCompletedBefore !== null" :messages="$row['line']->messageCount ?? 0" :no-show="$row['line']->noShow"
                                              :late="$row['line']->late" :left-early="$row['line']->leftEarly" :photo="$row['photo']" :editable="$editable"
                                              :check-in="$row['checkIn']" :key="$row['key']" :arrived="$row['line']->arrived"
                                              :completion="$row['completion']" :completion-form="$row['completionForm']" :earned="$row['earned']"
                                              :completion-tag="\App\Support\Admin\RecordTags::forForm(request(), \App\Services\Events\RosterActions::form('completion', $row['line']->registrationId), $row['line']->registrationTag)"
                                              :guests-present="$row['line']->guestsPresent" :more="$row['more']"
                                              :signing="$row['signing'] ?? null" :sent="$row['sent'] ?? null" :permitted="$permitted"
                                              :refusal="$refused['rows'][$row['line']->registrationId] ?? null"
                                              :onboard="$row['onboard'] ?? null" :onboarded="$row['onboarded'] ?? false" :waiting-line="$row['line']->waitingLine()" :level="($event->severalPricingLevels ?? false) ? $row['line']->level : null" />
                            @endforeach
                        </x-feature::events.roster>
                    @endforeach
                @endif
            </div>

            <div id="cardSubmit" data-mh-part>
                @if ($submit !== null)
                    <div class="mh-teach__submit" data-testid="submitAttendance" data-mh-tour-target="submitAttendance">
                        @if ($refused['submit'] !== null)
                            <div data-testid="submitRefused"><x-refusal :refusal="$refused['submit']" /></div>
                        @endif
                        <x-permitted-action :when="$submit['permitted']" :label="$submit['label']" testid="submitBox">
                            <x-confirm-action id="submitAttendanceBox" :label="$submit['label']" :title="$submit['label'].'?'" :confirm="$submit['label']" tone="primary"
                                              :action="$submit['action']" testid="submitBox" :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::WHOLE" :etag="$submit['etag'] ?? ''">
                                <x-slot:fields>
                                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $submit['key'] }}">
                                </x-slot:fields>
                                <p class="mb-0" id="submitCounts" data-testid="submitCounts">{{ $submit['words'] }}@if ($submit['paying'] !== null)<br><span data-testid="submitPaying">{{ $submit['paying'] }}</span>@endif</p>
                            </x-confirm-action>
                        </x-permitted-action>
                    </div>
                @endif
            </div>

            @if ($tablets !== null)
                @include('hardware.tablet.card', ['tablets' => $tablets])
            @endif

            <div id="cardFoot" data-mh-part>
                @if ($pending !== null || $ask !== null || $refused['foot'] !== null || $message !== null || $linksAct !== null || $editCourse !== null)
                    <div class="mh-teach__foot" data-testid="classActs">
                        @if ($refused['foot'] !== null)
                            <div data-testid="footRefused"><x-refusal :refusal="$refused['foot']" /></div>
                        @endif
                        @if ($pending !== null)
                            <x-alert tone="info" data-testid="changeRequestPending">
                                <p class="mb-1 fw-medium">{{ $pending['words'] }}</p>
                                @if ($pending['reason'] !== null)
                                    <p class="mb-1" data-testid="changeRequestReason">{{ $pending['reason'] }}</p>
                                @endif
                                @if ($pending['asked'] !== null)
                                    <p class="mb-2 text-secondary" data-testid="changeRequestAsked">Asked {{ $pending['asked'] }}</p>
                                @endif
                                <x-confirm-action id="withdrawChangeRequest" testid="withdrawBox" label="Withdraw" title="Withdraw this request?" confirm="Withdraw" method="delete"
                                                  :action="$pending['withdraw']" small :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::FOOT"
                                                  :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Portal\Teaching\WithdrawChangeRequest::FORM, $pending['etag'] ?? null)" />
                            </x-alert>
                        @endif
                        @if ($ask !== null)
                            <div class="mh-teach__asks" data-testid="askForChange" data-mh-tour-target="askForChange">
                                @if ($ask['atOnce'])
                                    <x-button small :href="$ask['move']" modal testid="askToMove" data-mh-page>{{ $ask['moveWords'] }}</x-button>
                                    <x-button small :href="$ask['cancel']" modal testid="askToCancel" data-mh-page>{{ $ask['cancelWords'] }}</x-button>
                                @else
                                    <x-button small :href="$ask['move']" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::FOOT" testid="askToMove">{{ $ask['moveWords'] }}</x-button>
                                    <x-button small :href="$ask['cancel']" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::FOOT" testid="askToCancel">{{ $ask['cancelWords'] }}</x-button>
                                @endif
                            </div>
                        @endif
                        @include('portal.teaching.messageAct')
                        @include('portal.teaching.linksAct')
                        @include('portal.teaching.editCourseAct')
                    </div>
                @endif
            </div>

            @if (($reimbursements ?? null) !== null)
                <div id="cardReimbursements" data-mh-part class="mh-teach__foot" data-testid="cardReimbursements">
                    <h2 class="h4 mb-2">Reimbursements</h2>
                    @if ($refused['reimbursements'] !== null)
                        <div data-testid="reimbursementsRefused"><x-refusal :refusal="$refused['reimbursements']" /></div>
                    @endif
                    @if ($reimbursements['refused'] !== null)
                        <x-refusal :refusal="$reimbursements['refused']" />
                    @elseif ($reimbursements['requests'] !== [])
                        <ul class="list-unstyled mb-2" data-testid="reimbursementRequests">
                            @foreach ($reimbursements['requests'] as $one)
                                @php($asked = $one['request'])
                                <li class="d-flex flex-wrap align-items-center gap-2 py-1 border-bottom" data-testid="reimbursementRequest">
                                    <span class="fw-medium" data-testid="reimbursementAmount">{{ ReimbursementWords::amount($asked) }}</span>
                                    <span class="flex-grow-1">{{ $asked->description }}</span>
                                    <span class="text-secondary small" data-testid="reimbursementMethod">{{ ReimbursementWords::method($asked) }}</span>
                                    <x-status :tone="ReimbursementWords::tone($asked)" data-testid="reimbursementState">{{ ReimbursementWords::state($asked) }}</x-status>
                                    @if ($asked->reason !== null)
                                        <span class="w-100 text-secondary small" data-testid="reimbursementReason">{{ $asked->reason }}</span>
                                    @endif
                                    @if ($one['withdraw'] !== null)
                                        <x-confirm-action :id="'withdrawReimbursement-'.$asked->id" testid="withdrawReimbursement" label="Withdraw" title="Withdraw this request?" confirm="Withdraw" method="delete"
                                                          :action="$one['withdraw']" small :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::REIMBURSEMENTS" :etag="$one['etag']" />
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <x-permitted-action operation="createReimbursementRequest" :relationships="$reimbursements['relationships']" :label="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ASK_FOR_REIMBURSEMENT" testid="askReimbursement" small>
                        <x-button small :href="$reimbursements['ask']" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::REIMBURSEMENTS" testid="askReimbursement">{{ \App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ASK_FOR_REIMBURSEMENT }}</x-button>
                    </x-permitted-action>
                </div>
            @endif
        </div>
    </div>
    @if ($practice !== null)
        <x-tour :tour="$practice['tour']" auto :prepare="$practice['tourAddress']" :now="$practice['tourNow']" />
    @endif
</x-layouts.portal>
