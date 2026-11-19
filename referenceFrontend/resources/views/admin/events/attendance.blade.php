{{--
    An event's roster on the admin's side (App\Http\Controllers\Admin\Events\ShowAttendance, EVT-9,
    EVT-10): the event's title with the way back to its page, its facts ($facts), the meetings as a choice
    by date ($meetings, for an event of several), then the roster ($rows), each a row of the kit
    (<x-roster.row>) with its one button and More, the person's sheet, whose forms post to this page's
    routes, and under it Submit attendance behind a box
    that counts what is about to be submitted ($submit), drawn disabled where the server says the admin
    may not take the attendance ($submitPermitted false). Once attendance is submitted ($submitted) the
    page says so with the moment, and the rows draw their marks in words and no button where the admin may
    no longer change them ($editable false). A refusal of a mark is drawn at the top, in the server's
    words; a check-in answered as too early ($early) draws in its place the kit's confirm box with the
    server's words and one button (admin.events.earlyCheckIn); a refusal of the roster ($rosterRefused) is
    drawn in its place. Last, the Class time card
    (admin/events/classTime.blade.php), where the admin may read the times and the list gives entries, as it
    does only for a timed class ($classTime not null); for one Submit reads as $submit['label'] says.
    Check ID and Photo are on the person's sheet, each a page of its own, which loads the camera's script.
    While the event is not canceled and its attendance not submitted ($signing), a person waiting on the
    waiver has Show code to sign on their row and Email the link on their sheet, and the code panel of the
    code to sign (portal.teaching.signingPanel) stands above the roster, with
    public/assets/portal/walkIn.js, which draws the code and takes the panel and the roster (#cardRoster)
    in place while the code or a link is open.
--}}
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.admin :title="$event->title">
    <x-slot:scripts>
        @if ($signing !== null)
            <script src="/assets/portal/walkIn.js?v={{ (int) filemtime(public_path('assets/portal/walkIn.js')) }}" defer></script>
        @endif
    </x-slot:scripts>
    <x-page-header :title="$event->title" :back="$back" back-label="Event" />
    @include('admin.shared.done')
    @if ($early !== null)
        @include('admin.events.earlyCheckIn', ['early' => $early])
    @elseif ($faults->form !== null && $faults->refusal !== null)
        <div class="mb-3" id="markRefused" data-testid="markRefused"><x-refusal :refusal="$faults->refusal" /></div>
    @endif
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

    @if ($meetings !== [])
        <x-chips class="mb-3" label="Meetings" :chips="$meetings" data-testid="meetingChoice" />
    @endif

    @if ($signing !== null)
        @include('portal.teaching.signingPanel', ['signing' => $signing, 'class' => 'mb-3'])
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
                              :check-in="$row['checkIn']" :key="$row['key']" :arrived="$row['line']->arrived"
                              :completion="$row['completion']" :completion-form="$row['completionForm']" :earned="$row['earned']"
                              :guests-present="$row['line']->guestsPresent" :more="$row['more']"
                              :signing="$row['signing']" :sent="$row['sent']" />
            @endforeach
        </x-roster>
    @endif
    </div>

    @if ($submit !== null)
        <div class="mt-4" data-testid="submitAttendance">
            <x-permitted-action :when="$submitPermitted" :label="$submit['label']" testid="submitBox">
                <x-confirm-action id="submitAttendanceBox" :label="$submit['label']" :title="$submit['label'].'?'" :confirm="$submit['label']" tone="primary"
                                  :action="$submit['action']" testid="submitBox">
                    <x-slot:fields>
                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $submit['key'] }}">
                    </x-slot:fields>
                    <p class="mb-0" data-testid="submitCounts">{{ $submit['words'] }}@if ($submit['paying'] !== null)<br><span data-testid="submitPaying">{{ $submit['paying'] }}</span>@endif</p>
                </x-confirm-action>
            </x-permitted-action>
        </div>
    @endif

    @if ($classTime !== null)
        @include('admin.events.classTime')
    @endif
</x-layouts.admin>
