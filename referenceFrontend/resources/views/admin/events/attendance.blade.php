{{--
    An event's roster on the admin's side (App\Http\Controllers\Admin\Events\ShowAttendance, EVT-9,
    EVT-10): the event's title with the way back to its page, its facts ($facts), the meetings as a choice
    by date ($meetings, for an event of several), then the roster ($rows), each a row of the kit
    (<x-roster.row>) whose forms post to this page's routes, and under it Submit attendance behind a box
    that counts what is about to be submitted ($submit). Once attendance is submitted ($submitted) the
    page says so with the moment, and the rows draw their marks in words and no button where the admin may
    no longer change them ($editable false). A refusal of a mark is drawn at the top, in the server's
    words; a check-in answered as too early ($early) draws in its place the kit's confirm box with the
    server's words and one button (admin.events.earlyCheckIn); a refusal of the roster ($rosterRefused) is
    drawn in its place. Last, the Class time card
    (admin/events/classTime.blade.php), where the admin may read the times and the list gives entries, as it
    does only for a timed class ($classTime not null); for one Submit reads as $submit['label'] says.
    Where the rows lead to Check ID or Photo ($camera), the page loads public/assets/camera.js, which takes
    the orientation photo with the device's camera when that form opens in the modal here.
--}}
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.admin :title="$event->title">
    @if ($camera)
        <x-slot:scripts>
            <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
        </x-slot:scripts>
    @endif
    <x-page-header :title="$event->title" :back="$back" back-label="Event" />
    @include('admin.shared.done')
    @if ($early !== null)
        @include('admin.events.earlyCheckIn', ['early' => $early])
    @elseif ($faults->form !== null && $faults->refusal !== null)
        <div class="mb-3" data-testid="markRefused"><x-refusal :refusal="$faults->refusal" /></div>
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

    @if ($submit !== null)
        <div class="mt-4" data-testid="submitAttendance">
            <x-confirm-action id="submitAttendanceBox" :label="$submit['label']" :title="$submit['label'].'?'" :confirm="$submit['label']" tone="primary"
                              :action="$submit['action']" testid="submitBox">
                <x-slot:fields>
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $submit['key'] }}">
                </x-slot:fields>
                <p class="mb-0" data-testid="submitCounts">{{ $submit['words'] }}@if ($submit['paying'] !== null)<br><span data-testid="submitPaying">{{ $submit['paying'] }}</span>@endif</p>
            </x-confirm-action>
        </div>
    @endif

    @if ($classTime !== null)
        @include('admin.events.classTime')
    @endif
</x-layouts.admin>
