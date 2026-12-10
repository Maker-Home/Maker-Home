{{--
    An event's roster on the admin's side (App\Http\Controllers\Admin\Events\ShowAttendance, EVT-9,
    EVT-10): the event's title with the way back to its page, under it the line that says which roster
    type the class's instructors use where it is not the standard roster ($rosterLine, null for none),
    and the class's documents as one line, "Documents: {title}, {title}", each a link
    (portal.documents.carried), its facts ($facts), the meetings as a choice
    by date ($meetings, for an event of several), then the roster ($rows), each a row of the kit
    (<x-feature::events.roster.row>) with its one button and More, the person's sheet, whose forms post to this page's
    routes, and under it Submit attendance behind a box
    that counts what is about to be submitted ($submit), drawn disabled where the server says the admin
    may not submit the attendance (the server's maySubmitAttendance, which answers for the class's instructor as for a role). Once attendance is submitted ($submitted) the
    page says so with the moment. Each row draws its button and More for everyone, and where the admin may
    not take the attendance, or may no longer change it once submitted ($permitted false), the button is
    drawn disabled with the kit's sentence and the sheet's acts the same way. A check-in answered as too early ($early) draws the kit's
    confirm box with the server's words and one button (admin.events.earlyCheckIn); a refusal of the
    roster ($rosterRefused) is drawn in its place. Last, the Class time card
    (admin/events/classTime.blade.php), where the admin may read the times and the list gives entries, as it
    does only for a timed class ($classTime not null); for one Submit reads as $submit['label'] says.
    While the event is not canceled and its attendance not submitted ($signing), a person waiting to sign
    has Show code to sign on their row, one for each document where more than one is left, and Email the
    link on their sheet, each row saying what is left (RosterLine::waitingLine()), and the code panel of the
    code to sign (portal.teaching.signingPanel) stands above the roster, with
    public/assets/portal/walkIn.js, which draws the code.

    Every press acts in place (public/assets/parts.js), by the parts the teaching card draws and names
    (App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ROSTER), which this page draws too, each
    always, empty where it shows nothing: the place of a check-in too early (#cardEarly), the line that
    attendance is submitted and the facts (#cardFacts), the code to sign (#cardCodes), the roster
    (#cardRoster) and Submit attendance (#cardSubmit); Submit's confirm redraws them all
    (ShowAttendance::WHOLE), and a meeting chosen redraws them with the choice (#meetingChips), at the
    meeting's own address. The code and the roster are drawn as they were when the page was loaded, and
    the browser's reload shows who has signed since. A refusal of a press is drawn beside it, in the server's words ($refused,
    ShowTeachingCard::refusals()): a row's in that row, Submit's over its button; one that names no place
    of the page as a notice.
--}}
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.admin :title="$event->title">
    <x-slot:scripts>
        @if ($signing !== null)
            <script src="/assets/portal/walkIn.js?v={{ (int) filemtime(public_path('assets/portal/walkIn.js')) }}" defer></script>
        @endif
    </x-slot:scripts>
    <x-page-header :title="$event->title" :back="$back" back-label="Event">{{ $rosterLine ?? '' }}
        @if (($event->documents ?? []) !== [])
            <span class="d-block">@include('portal.documents.carried', ['documents' => $event->documents, 'layout' => 'inline', 'testid' => 'classDocuments'])</span>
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
    <div id="cardFacts" data-mh-part>
        @if ($submitted !== null)
            <p class="mb-3" data-testid="attendanceSubmitted">Attendance submitted <x-moment :at="$submitted" /></p>
        @endif

        @if ($facts !== [])
            <x-facts class="mb-3" testid="eventFacts">
                @foreach ($facts as $fact)
                    <x-facts.fact :label="$fact['label']" :value="$fact['value']" />
                @endforeach
            </x-facts>
        @endif
    </div>

    @if ($meetings !== [])
        <x-chips id="meetingChips" data-mh-part class="mb-3" label="Meetings" :chips="$meetings" target="meetingChips {{ \App\Http\Controllers\Admin\Events\ShowAttendance::WHOLE }}" data-testid="meetingChoice" />
    @endif

    <div id="cardCodes" data-mh-part>
        @if ($signing !== null)
            @include('portal.teaching.signingPanel', ['signing' => $signing, 'class' => 'mb-3', 'words' => $signing['words'] ?? null])
        @endif
    </div>

    <div id="cardRoster" data-mh-part>
    @if ($rosterRefused !== null)
        <div data-testid="rosterRefused"><x-refusal :refusal="$rosterRefused" /></div>
    @elseif ($rows === [])
        <x-empty icon="user" testid="nobodyRegistered">No one is registered.</x-empty>
    @else
        @include('portal.teaching.levelCounts', ['event' => $event, 'lines' => array_map(static fn (array $row): \App\Support\Events\RosterLine => $row['line'], $rows)])
        <x-feature::events.roster label="Registered">
            @foreach ($rows as $row)
                <x-feature::events.roster.row :id="'rosterRow-'.$row['line']->registrationId" :name="$row['line']->name" :guests="$row['line']->guests" :signed="$row['line']->signed"
                              :checked-in-at="$row['line']->checkedInAt" :completed="$row['line']->completed" :not-completed="$row['line']->notCompletedAt !== null" :not-completed-before="$row['line']->notCompletedBefore !== null" :messages="$row['line']->messageCount ?? 0" :no-show="$row['line']->noShow"
                              :late="$row['line']->late" :left-early="$row['line']->leftEarly" :photo="$row['photo']" :permitted="$permitted"
                              :check-in="$row['checkIn']" :key="$row['key']" :arrived="$row['line']->arrived"
                              :completion="$row['completion']" :completion-form="$row['completionForm']" :earned="$row['earned']"
                              :completion-tag="\App\Support\Admin\RecordTags::forForm(request(), \App\Services\Events\RosterActions::form('completion', $row['line']->registrationId), $row['line']->registrationTag)"
                              :guests-present="$row['line']->guestsPresent" :more="$row['more']"
                              :signing="$row['signing']" :sent="$row['sent']" :refusal="$refused['rows'][$row['line']->registrationId] ?? null"
                              :waiting-line="$row['line']->waitingLine()" :level="($event->severalPricingLevels ?? false) ? $row['line']->level : null" />
            @endforeach
        </x-feature::events.roster>
    @endif
    </div>

    <div id="cardSubmit" data-mh-part>
        @if ($submit !== null)
            <div class="mt-4" data-testid="submitAttendance">
                @if ($refused['submit'] !== null)
                    <div data-testid="submitRefused"><x-refusal :refusal="$refused['submit']" /></div>
                @endif
                <x-permitted-action :when="$event->maySubmitAttendance === true" :label="$submit['label']" testid="submitBox">
                    <x-confirm-action id="submitAttendanceBox" :label="$submit['label']" :title="$submit['label'].'?'" :confirm="$submit['label']" tone="primary"
                                      :action="$submit['action']" testid="submitBox" :target="\App\Http\Controllers\Admin\Events\ShowAttendance::WHOLE" :etag="$submit['etag'] ?? ''">
                        <x-slot:fields>
                            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $submit['key'] }}">
                        </x-slot:fields>
                        <p class="mb-0" data-testid="submitCounts">{{ $submit['words'] }}@if ($submit['paying'] !== null)<br><span data-testid="submitPaying">{{ $submit['paying'] }}</span>@endif</p>
                    </x-confirm-action>
                </x-permitted-action>
            </div>
        @endif
    </div>

    @if ($classTime !== null)
        @include('admin.events.classTime')
    @endif
</x-layouts.admin>
