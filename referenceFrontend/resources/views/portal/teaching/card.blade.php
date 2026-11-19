{{--
    A class's roster on the member's side (App\Http\Controllers\Portal\Teaching\ShowTeachingCard,
    POR-12), made for a phone: the title, the class's facts ($facts), the meetings as a choice by date
    ($meetings, for a class of several), then the roster ($rows), each a row of the kit (<x-roster.row>)
    whose forms post to this page's routes, and under it Submit attendance behind a box that counts what
    is about to be submitted ($submit). A refusal of a mark is drawn at the top, in the server's words; a
    refusal of the roster ($rosterRefused) is drawn in its place, and where it asks the second factor again
    it leads to it. A check-in or Start class answered as too early ($early) draws in its place the kit's
    confirm box with the server's words and one button (admin.events.earlyCheckIn). Where the person may no longer take attendance ($editable false) each row draws its
    marks in words and no button.

    Above the scan panel, where the class's time entries give one for the person at the meeting ($time),
    a line about their own time there: what is recorded, Start class until it is pressed, and End class
    behind the kit's "are you sure" once started where attendance cannot be submitted yet; each a form, so
    it works with script off. The list gives entries only for a timed class. Submit attendance ($submit) is
    drawn only where attendance can be submitted now, and for a timed class reads Submit attendance and
    end class ($submit['label']), with no End class beside it.

    Above the roster, where the person may take attendance and the roster was read ($scan), the scan
    panel (portal.teaching.scanPanel) with the answer to the last scan, Check in under a scan too early,
    and the script that reads a code with the camera and sends it, public/assets/portal/scan.js. From the page a scan comes back to, the
    script takes the panel's answer line, the class's facts (#cardFacts), the roster (#cardRoster) and
    the count of Submit attendance (#submitCounts), each by its id.

    While a request to move or cancel the class waits for an admin ($pending), a notice above the roster
    says so, with the reason and the day it was asked where they could be read, and Withdraw behind the
    kit's "are you sure". Under the roster ($ask) the two buttons, each opening its form in the modal:
    Move and Cancel class where the change would be made at once, drawn even while a request waits, and
    otherwise Ask to move and Ask to cancel, drawn only while none waits.

    The event walk-in ($walkIn, EVT-40), while attendance is not submitted: beside Scan a code, where the
    person may make a code, Add a walk-in, and again under a scan answered that the person is not
    registered; each sends the hidden form #walkInNewCode, as the code panel's New code and Add another
    walk-in do, and its Close sends #walkInClose. Under the scan panel, the kit's code panel
    (<x-code-panel>) of the newest code the person made, open with the address the code opens held for
    public/assets/portal/walkIn.js to draw as a QR code, or "Turn on scripts to show the code." with
    script off, and, hidden, "The code could not be drawn. Reload the page.", which the script shows in its
    place where the encoder cannot load; paying; used; or ended. Above the roster, while people are paying, the line that counts
    them. While a code is open or a person pays, the script reads the card again and takes the panel,
    that line, the forms, the roster, the facts and the count of Submit attendance in place, by their ids.

    Where the rows lead to Check ID or Photo ($camera), the page loads public/assets/camera.js, which takes
    the orientation photo with the device's camera when that form opens in the modal here.

    The practice class (App\Http\Controllers\Portal\Teaching\Practice\ShowPracticeCard, POR-21) is drawn
    by this view with made-up values and $practice given: at the top a banner that says so
    ($practice['banner']), with Start over, a form to $practice['startOver']; the scan panel shown, with no
    camera; and neither public/assets/portal/scan.js nor camera.js loaded. $practice is not given for a real class.
--}}
@use('App\Http\Controllers\Portal\Teaching\ShowTeachingCard')
@use('App\Services\Portal\TeachingWalkIns')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Portal\PortalShell')
@php
    $practice ??= null;
@endphp
<x-layouts.portal :title="$event->title">
    <x-slot:scripts>
        @if ($camera && $practice === null)
            <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
        @endif
        @if ($scan !== null && $practice === null)
            <script src="/assets/portal/scan.js?v={{ (int) filemtime(public_path('assets/portal/scan.js')) }}" defer></script>
        @endif
        @if ($walkIn !== null)
            <script src="/assets/portal/walkIn.js?v={{ (int) filemtime(public_path('assets/portal/walkIn.js')) }}" defer></script>
        @endif
    </x-slot:scripts>
    <x-page-header :title="$event->title" :back="$back" back-label="Teaching" />
    @if ($practice !== null)
        <div class="alert alert-info d-flex flex-wrap align-items-center gap-2" role="status" data-testid="practiceBanner">
            <p class="mb-0 flex-grow-1">{{ $practice['banner'] }}</p>
            <form method="post" action="{{ $practice['startOver'] }}" data-testid="practiceStartOver">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn mh-btn--soft">Start over</button>
            </form>
        </div>
    @endif
    @include('admin.shared.done')
    @if ($early !== null)
        @include('admin.events.earlyCheckIn', ['early' => $early])
    @elseif ($faults->form !== null && $faults->refusal !== null)
        <div class="mb-3" id="markRefused" data-testid="markRefused"><x-refusal :refusal="$faults->refusal" /></div>
    @endif

    <div id="cardFacts">
        @if ($facts !== [])
            <x-facts class="mb-3" testid="classFacts">
                @foreach ($facts as $fact)
                    <x-facts.fact :label="$fact['label']" :value="$fact['value']" />
                @endforeach
            </x-facts>
        @endif
    </div>

    @if ($meetings !== [])
        <x-chips class="mb-3" label="Meetings" :chips="$meetings" data-testid="meetingChoice" />
    @endif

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

    @if ($time !== null)
        <div class="d-flex flex-wrap align-items-center gap-2 mb-3" data-testid="teachingTime">
            @if ($time['words'] !== null)
                <p class="mb-0" data-testid="teachingTimeWords">{{ $time['words'] }}</p>
            @endif
            @if ($time['start'] !== null)
                <form method="post" action="{{ $time['start'] }}" data-testid="startClass">
                    @csrf
                    @method('PUT')
                    <button type="submit" class="btn btn-primary">Start class</button>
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
        <div class="row g-2">
            <div class="col">
                @include('portal.teaching.scanPanel', ['scan' => $scan, 'practice' => $practice !== null])
            </div>
            @if (($walkIn['make'] ?? null) !== null)
                <div class="col-auto mb-3">
                    <button type="submit" form="{{ ShowTeachingCard::WALK_IN_FORM }}" class="btn mh-btn--soft" data-testid="addWalkIn">Add a walk-in</button>
                </div>
            @endif
        </div>
    @endif

    @if ($walkIn !== null)
        <div id="walkInPanel" data-mh-walk-in data-mh-walk-in-live="{{ $walkIn['live'] ? 'true' : 'false' }}"
             data-mh-walk-in-encoder="/{{ PortalShell::ENCODER }}?v={{ (int) filemtime(public_path(PortalShell::ENCODER)) }}">
            @if ($walkIn['panel'] !== null)
                <x-code-panel class="mb-3" :state="$walkIn['panel']['state']" :name="$walkIn['panel']['name']" :new-code-form="ShowTeachingCard::WALK_IN_FORM"
                              close-form="walkInClose" :let-in-form="ShowTeachingCard::WALK_IN_FORM">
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
                <p class="alert alert-warning mb-3" role="status" data-testid="walkInPaying"><x-icon name="hourglass" /> {{ TeachingWalkIns::payingLine($walkIn['paying']) }}</p>
            @endif
        </div>
    @endif

    <div id="cardRoster">
        @if ($rosterRefused !== null)
            <div data-testid="rosterRefused"><x-refusal :refusal="$rosterRefused" /></div>
        @elseif ($rows === [])
            <x-empty icon="user" testid="nobodyRegistered">No one is registered.</x-empty>
        @else
            <x-roster label="Registered">
                @foreach ($rows as $row)
                    <x-roster.row :name="$row['line']->name" :guests="$row['line']->guests" :waiver-signed="$row['line']->waiverSigned"
                                  :checked-in-at="$row['line']->checkedInAt" :completed="$row['line']->completed" :no-show="$row['line']->noShow"
                                  :late="$row['line']->late" :left-early="$row['line']->leftEarly" :photo="$row['photo']" :editable="$editable"
                                  :check-in="$row['checkIn']" :check-in-change="$row['checkInChange']" :no-show-action="$row['noShow']"
                                  :completion="$row['completion']" :key="$row['key']" :arrived="$row['line']->arrived"
                                  :completion-form="$row['completionForm']" :earned="$row['earned']"
                                  :guests-present="$row['line']->guestsPresent" :guests-change="$row['guestsChange']"
                                  :identity-checked="$row['line']->identityChecked" :identity-check="$row['identityCheck']"
                                  :orientation-photo="$row['orientationPhoto']" />
                @endforeach
            </x-roster>
        @endif
    </div>

    @if ($submit !== null)
        <div class="mt-4" data-testid="submitAttendance">
            <x-confirm-action id="submitAttendanceBox" :label="$submit['label']" :title="$submit['label'].'?'" :confirm="$submit['label']" tone="primary"
                              :action="$submit['action']" testid="submitBox">
                <x-slot:fields>
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $submit['key'] }}">
                </x-slot:fields>
                <p class="mb-0" id="submitCounts" data-testid="submitCounts">{{ $submit['words'] }}@if ($submit['paying'] !== null)<br><span data-testid="submitPaying">{{ $submit['paying'] }}</span>@endif</p>
            </x-confirm-action>
        </div>
    @endif

    @if ($ask !== null)
        <div class="d-flex flex-wrap gap-2 mt-4" data-testid="askForChange">
            <a class="btn mh-btn--soft" href="{{ $ask['move'] }}" data-mh-modal data-testid="askToMove">{{ $ask['moveWords'] }}</a>
            <a class="btn mh-btn--soft" href="{{ $ask['cancel'] }}" data-mh-modal data-testid="askToCancel">{{ $ask['cancelWords'] }}</a>
        </div>
    @endif
</x-layouts.portal>
