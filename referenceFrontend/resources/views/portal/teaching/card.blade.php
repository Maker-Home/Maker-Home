{{--
    A class's roster on the member's side (App\Http\Controllers\Portal\Teaching\ShowTeachingCard,
    POR-12), read by the class's stage ($stage, App\Support\Portal\TeachingStage), for a phone first: one
    column, and from 62rem the top part in a column on the left with the roster on the right, so its buttons
    sit by the names (.mh-teach).

    The head (#cardHead): the title, one line of when and where ($whenWhere), under it the class's documents,
    the ones its program carries that the server gives and then the class's own links, as one line "Documents:
    {title}, {title}", each a link (portal.documents.carried), the class's note, and the chip of its stage
    ($stageWords): "Starts in 2 days", "Check-in open · starts in 25 min", "In progress · started 2:03",
    "Ended 4:02 · attendance due", "Attendance submitted". Its actions: the small "?" link of the tour where the
    card offers it, and Class options, "⋯" with the words from 62rem, which opens the class's sheet
    ($options, portal.teaching.options) in the kit's modal, a page of its own with script off; its presses
    redraw the card (ShowTeachingCard::FOOT).

    The summary (#cardFacts): "0 of 4 here" large, or "8 registered" before check-in opens, the guests, how
    many wait to sign in amber, how many completed, the person's own times muted, where the server gives
    message counts the line "3 messages, 1 unread" ($messages) with a dot while any is unread, which opens the
    class's threads (portal.teaching.threads) in the modal, and the pricing levels' counts
    (portal.teaching.levelCounts); once attendance is submitted, "Attendance submitted" in green with the counts
    in their place. The refusals of Start class, End class and Submit attendance stand over it.

    The bar (<x-action-bar>, #cardBar), fixed to the foot of the window below 62rem and a row of the left
    column from 62rem: Scan, which opens the scan panel's camera as the panel's own button does
    (data-mh-scan-opens, public/assets/portal/scan.js), drawn hidden for the script to show where the browser
    can open a camera; the stage's primary act ($primary, ShowTeachingCard::primary()): Start class, a PUT, End
    class behind the kit's "are you sure", or Submit attendance behind a box that counts what is about to be
    submitted (#submitCounts); and Walk-in, which sends the hidden form #walkInNewCode. Once attendance is
    submitted the bar holds nothing and is not drawn.

    Under the bar: the scan panel (#cardScan, portal.teaching.scanPanel), whose own button the bar's Scan stands
    for, with the answer to the last scan and its offers, in place of the notice; then the walk-in's code panel
    (<x-code-panel>, #walkInCodePanel, in #cardCodes) of the newest code, open with the address the code opens
    held for public/assets/portal/walkIn.js to draw as a QR code, or "Turn on scripts to show the code." with
    script off, and, hidden, "The code could not be drawn. Reload the page.", which the script shows where the
    encoder cannot load; paying; used, naming everyone on the roster by it (TeachingWalkIns::usedWords()); or
    ended; and the line that counts people paying. Its New code and Add another walk-in send #walkInNewCode and
    Close sends #walkInClose. Under it, while the class is not canceled and its attendance not submitted
    ($signing), the code panel of the code to sign (#signingPanel), with its own lines, open, signed or ended,
    drawn as the walk-in's is, saying the title of the document it asks, and, once one is signed, what is still
    left ($signing['words']); its New code sends the hidden form #signingNewCode and Close sends #signingClose.

    The roster (#cardRoster): a refusal of it ($rosterRefused) in its place, and otherwise its groups
    ($groups), in the stage's order, each <x-feature::sessions.roster> with a heading and its count, each person
    a row of the kit (<x-feature::sessions.roster.row>) with the badge of their messages, one button by the stage,
    and More. Under it, the person's own reimbursement requests on the class ($reimbursements, PAY-78,
    #cardReimbursements), where there are any: each one line, its amount (with what was approved where less),
    what it was for, its way and where it stands, the treasurer's reason under one that has one, and Withdraw
    behind the kit's "are you sure" beside one that waits.

    Every press acts in place (public/assets/parts.js). The card's parts, each drawn always, empty where it
    shows nothing, so a press can name it: the head (#cardHead), the place of a press too early (#cardEarly),
    the summary (#cardFacts), the bar (#cardBar), the scan panel (#cardScan), the walk-in's and the code to
    sign's forms and panels (#cardCodes), the roster (#cardRoster) and the reimbursement requests
    (#cardReimbursements). The parts of the top column are drawn as their contents, so its gaps stay as they
    were. Each press names the parts it redraws by a set of the controller: a row's press, More and its sheet,
    the badge, the summary's line of messages, Show code and the code to sign's buttons the roster's
    (ShowTeachingCard::ROSTER); a scan, the scan's Check in and the walk-in's buttons the roster's with the scan
    panel (SCAN); Start class and End class the head, the summary, the bar and the roster, whose order follows
    the stage (TIME); Class options and each act of its sheet the card (FOOT); Withdraw of a reimbursement
    request the requests (REIMBURSEMENTS); Submit attendance the card (WHOLE). A code panel that a press opens is
    scrolled into view and focused (data-mh-reveal). The codes, the summary and the roster are drawn as they
    were when the page was loaded, and the browser's reload shows them as they now are.

    A refusal of a press is drawn beside it, inside the part it redraws, in the server's words ($refused,
    ShowTeachingCard::refusals()): a row's in that row, Start class's, End class's and Submit's over the
    summary, a scan's in the scan's place, the walk-in's by its panel; Withdraw of a request, made from the
    class's sheet, and one that names no place of the card as a notice. What the last press did is the page's
    notice (<x-notices>), said from $faults. A check-in or Start class answered as too early ($early) draws the
    kit's confirm box with the server's words and one button (admin.events.earlyCheckIn) in #cardEarly.

    Where the person may not take the attendance ($permitted false, the class's own answer), each of those
    controls is drawn disabled with the kit's sentence (<x-permitted-action>), in place of being left out: Scan,
    Walk-in ($walkInWithheld, while the class is not canceled and its attendance not submitted), and each row's
    one button; Submit attendance by the class's own answer for submitting ($submit['permitted']), which is not
    always the one for taking; More still opens the sheet, whose acts are drawn disabled the same way. Once the
    attendance is submitted the rows are words for them ($editable false).

    public/assets/portal/scan.js keeps the camera open across a scan and any press that redraws the scan panel;
    walkIn.js draws each open code again once its part is redrawn. The scripts and the editor's assets the
    sheet's forms use, Links' and Edit the class's, are loaded by the card where the person may use them
    ($loads), since the modal runs no script of the page it shows.

    The practice class (docs/design.md EVT-48, POR-21) is drawn as any class, which the server answers it as,
    with $practice given: at the top a one-line banner that says so ($practice['banner']), with the tour's "?"
    button (<x-tour.start>) and Start over at its end, a form to $practice['startOver']; and the guided tour of
    the card ($practice['tour'], App\Support\Portal\TeachingCardTour, <x-tour>), to start by itself the first
    time, which first opens $practice['tourAddress'] to set the class for it and starts at once on the card
    that comes back ($practice['tourNow']). Each control a step lights names itself with
    `data-mh-tour-target`; Ask to move and Ask to cancel are lit on Class options, which holds them. Drawn with
    its attendance submitted ($practice['done']), the banner holds a mark, data-mh-practice-done, by which
    public/assets/portal/practice.js keeps that the person did the practice class. $practice is not given for a
    real class.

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
    $messages ??= null;
    $primary ??= null;
    $loads ??= ['links' => false, 'editor' => false];
    $rosterLines = array_map(static fn (array $row): \App\Support\Sessions\RosterLine => $row['line'], array_merge([], ...array_map(static fn (array $group): array => $group['rows'], $groups)));
@endphp
<x-layouts.portal :title="$session->title">
    <x-slot:scripts>
        @if ($scan !== null && $permitted)
            <script src="/assets/portal/scan.js?v={{ (int) filemtime(public_path('assets/portal/scan.js')) }}" defer></script>
        @endif
        @if ($loads['links'])
            <script src="/assets/orderRows.js?v={{ (int) filemtime(public_path('assets/orderRows.js')) }}" defer></script>
        @endif
        @if ($walkIn !== null || ($signing ?? null) !== null)
            <script src="/assets/portal/walkIn.js?v={{ (int) filemtime(public_path('assets/portal/walkIn.js')) }}" defer></script>
        @endif
        @if (($practice['done'] ?? false) === true)
            <script src="/assets/portal/practice.js?v={{ (int) filemtime(public_path('assets/portal/practice.js')) }}" defer></script>
        @endif
        @if ($loads['editor'])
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
    <x-page-header :title="$session->title" :back="$back" back-label="Teaching" part="cardHead">@if ($whenWhere !== '')<span data-testid="classWhen">{{ $whenWhere }}</span>@endif
        @if (($session->documents ?? []) !== [] || ($session->programLinks ?? []) !== [] || ($session->links ?? []) !== [])
            <span class="d-block">@include('portal.documents.carried', ['documents' => $session->documents ?? [], 'programLinks' => $session->programLinks ?? [], 'links' => $session->links ?? [], 'layout' => 'inline', 'testid' => 'classDocuments'])</span>
        @endif
        @if (($session->note ?? '') !== '')
            <span class="d-block" data-testid="sessionNoteShown">Note: {{ $session->note }}</span>
        @endif
        <span class="d-block"><span class="mh-teach__stage mh-teach__stage--{{ $stage->value }}" data-testid="classStage" data-mh-stage="{{ $stage->value }}">{{ $stageWords }}</span></span>
        <x-slot:actions>
            @if ($practice === null && $tourPage !== null)
                <x-tour.again :tour="TeachingCardTour::tour()" :href="$tourPage" />
            @endif
            <x-button :href="$options" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::FOOT" testid="classOptions" class="mh-teach__options" data-mh-tour-target="askForChange" :aria-label="ShowTeachingCard::CLASS_OPTIONS"><span aria-hidden="true">&#8943;</span><span class="mh-teach__options-words">{{ ShowTeachingCard::CLASS_OPTIONS }}</span></x-button>
        </x-slot:actions>
    </x-page-header>
    @if ($refused['page'] !== null)
        <x-refusal :refusal="$refused['page']" notice />
    @endif
    @if ($refused['foot'] !== null)
        <div data-testid="footRefused"><x-refusal :refusal="$refused['foot']" notice /></div>
    @endif
    <div id="cardEarly" data-mh-part>
        @if ($early !== null)
            @include('admin.sessions.earlyCheckIn', ['early' => $early])
        @endif
    </div>

    <div class="mh-teach">
        <div class="mh-teach__top">
            <div id="cardFacts" data-mh-part>
                @if ($refused['time'] !== null)
                    <div data-testid="timeRefused"><x-refusal :refusal="$refused['time']" /></div>
                @endif
                @if ($refused['submit'] !== null)
                    <div data-testid="submitRefused"><x-refusal :refusal="$refused['submit']" /></div>
                @endif
                @if ($summary['submitted'] !== null)
                    <div class="mh-teach__summary mh-teach__summary--done" role="status" data-testid="attendanceSubmitted">
                        <p class="mh-teach__done"><x-icon name="circle-check" /> Attendance submitted</p>
                        @if ($summary['submitted'] !== '' || $summary['times'] !== null)
                            <p class="mh-teach__counts" data-testid="submittedCounts">{{ trim($summary['submitted'].' '.($summary['times'] ?? '')) }}</p>
                        @endif
                    </div>
                @elseif ($summary['here'] !== null && $summary['of'] !== null)
                    <div class="mh-teach__summary" data-testid="classSummary" data-mh-tour-target="classSummary">
                        <p class="mh-teach__here">
                            @if ($stage === \App\Support\Portal\TeachingStage::Before)
                                <span class="mh-teach__count">{{ $summary['of'] }}</span> registered
                            @else
                                <span class="mh-teach__count">{{ $summary['here'] }}</span> of {{ $summary['of'] }} here
                            @endif
                        </p>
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
                        @if ($messages !== null)
                            <a class="mh-teach__messages" href="{{ $messages['href'] }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ROSTER }}" data-testid="summaryMessages">@if ($messages['unread'])<span class="mh-unread-dot" data-testid="summaryMessagesUnread"></span>@endif{{ $messages['words'] }}</a>
                        @endif
                        @include('portal.teaching.levelCounts', ['session' => $session, 'lines' => $rosterLines, 'class' => 'mh-teach__levels'])
                    </div>
                @endif
            </div>

            <x-action-bar :label="'Acts of '.$session->title" part="cardBar" testid="cardBar">
                @if ($scan !== null)
                    @if ($permitted)
                        <x-button type="button" icon="qrcode" testid="scanButton" data-mh-scan-opens aria-controls="scanView" aria-expanded="false" hidden>Scan</x-button>
                    @else
                        <x-permitted-action :when="false" label="Scan" testid="scanPanelButton" />
                    @endif
                @endif
                @if ($primary === 'start')
                    <form method="post" action="{{ $time['start'] }}" data-testid="startTimeEntry" data-mh-tour-target="startTimeEntry" data-mh-target="{{ \App\Http\Controllers\Portal\Teaching\ShowTeachingCard::TIME }}">
                        @csrf
                        @method('PUT')
                        <x-button variant="primary">Start class</x-button>
                    </form>
                @elseif ($primary === 'end')
                    <x-confirm-action id="endClassBox" testid="endTimeEntry" label="End class" title="End class?" confirm="End class" method="put" tone="primary"
                                      :action="$time['end']" :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::TIME" />
                @elseif ($primary === 'submit')
                    <div data-testid="submitAttendance" data-mh-tour-target="submitAttendance">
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
                @if ($walkIn !== null && $walkIn['make'] !== null)
                    <x-button testid="addWalkIn" form="{{ ShowTeachingCard::WALK_IN_FORM }}">Walk-in</x-button>
                @elseif ($walkInWithheld)
                    <x-permitted-action :when="$permitted" label="Walk-in" testid="addWalkIn" />
                @endif
            </x-action-bar>

            <div id="cardScan" data-mh-part>
                @if ($refused['scan'] !== null)
                    <div data-testid="scanRefused"><x-refusal :refusal="$refused['scan']" /></div>
                @endif
                @if ($scan !== null && $permitted)
                    @include('portal.teaching.scanPanel', ['scan' => $scan])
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
                    @foreach ($groups as $group)
                        <x-feature::sessions.roster :heading="$group['heading']" :count="count($group['rows'])" :testid="$group['testid']">
                            @foreach ($group['rows'] as $row)
                                <x-feature::sessions.roster.row :id="'rosterRow-'.$row['line']->registrationId" :name="$row['line']->name" :guests="$row['line']->guests" :signed="$row['line']->signed"
                                              :checked-in-at="$row['line']->checkedInAt" :completed="$row['line']->completed" :not-completed="$row['line']->notCompletedAt !== null" :not-completed-before="$row['line']->notCompletedBefore !== null" :messages="$row['line']->messageCount ?? 0" :no-show="$row['line']->noShow"
                                              :late="$row['line']->late" :left-early="$row['line']->leftEarly" :photo="$row['photo']" :editable="$editable"
                                              :check-in="$row['checkIn']" :key="$row['key']" :arrived="$row['line']->arrived" :check-in-variant="$row['checkInVariant']"
                                              :completion="$row['completion']" :completion-form="$row['completionForm']" :earned="$row['earned']" :completion-variant="$row['completionVariant']"
                                              :completion-tag="\App\Support\Admin\RecordTags::forForm(request(), \App\Services\Sessions\RosterActions::form('completion', $row['line']->registrationId), $row['line']->registrationTag)"
                                              :guests-present="$row['line']->guestsPresent" :more="$row['more']" :messages-href="$row['messagesHref']" :unread="$row['unread']"
                                              :signing="$row['signing'] ?? null" :sent="$row['sent'] ?? null" :permitted="$permitted"
                                              :refusal="$refused['rows'][$row['line']->registrationId] ?? null"
                                              :onboard="$row['onboard'] ?? null" :onboarded="$row['onboarded'] ?? false" :waiting-line="$row['line']->waitingLine()" :level="($session->severalPricingLevels ?? false) ? $row['line']->level : null" />
                            @endforeach
                        </x-feature::sessions.roster>
                    @endforeach
                @endif
            </div>

            <div id="cardReimbursements" data-mh-part>
                @if ($reimbursements['requests'] !== [] || $reimbursements['refused'] !== null || $refused['reimbursements'] !== null)
                    <div class="mh-teach__foot" data-testid="cardReimbursements">
                        <h2 class="h4 mb-2">Reimbursements</h2>
                        @if ($refused['reimbursements'] !== null)
                            <div data-testid="reimbursementsRefused"><x-refusal :refusal="$refused['reimbursements']" /></div>
                        @endif
                        @if ($reimbursements['refused'] !== null)
                            <x-refusal :refusal="$reimbursements['refused']" />
                        @elseif ($reimbursements['requests'] !== [])
                            <ul class="list-unstyled mb-0" data-testid="reimbursementRequests">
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
                    </div>
                @endif
            </div>
        </div>
    </div>
    @if ($practice !== null)
        <x-tour :tour="$practice['tour']" auto :prepare="$practice['tourAddress']" :now="$practice['tourNow']" />
    @endif
</x-layouts.portal>
