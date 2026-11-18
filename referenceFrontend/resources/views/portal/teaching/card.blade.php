{{--
    A class's roster on the member's side (App\Http\Controllers\Portal\Teaching\ShowTeachingCard,
    POR-12), made for a phone: the title, the class's facts ($facts), the meetings as a choice by date
    ($meetings, for a class of several), then the roster ($rows), each a row of the kit (<x-roster.row>)
    whose forms post to this page's routes, and under it Submit attendance behind a box that counts what
    is about to be submitted ($submit). A refusal of a mark is drawn at the top, in the server's words; a
    refusal of the roster ($rosterRefused) is drawn in its place, and where it asks the second factor again
    it leads to it. Where the person may no longer take attendance ($editable false) each row draws its
    marks in words and no button.
--}}
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.portal :title="$event->title">
    <x-page-header :title="$event->title" :back="$back" back-label="Teaching" />
    @include('admin.shared.done')
    @if ($faults->form !== null && $faults->refusal !== null)
        <div class="mb-3" data-testid="markRefused"><x-refusal :refusal="$faults->refusal" /></div>
    @endif

    @if ($facts !== [])
        <x-facts class="mb-3" testid="classFacts">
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
                              :completion-form="$row['completionForm']" :earned="$row['earned']" />
            @endforeach
        </x-roster>
    @endif

    @if ($submit !== null)
        <div class="mt-4" data-testid="submitAttendance">
            <x-confirm-action id="submitAttendanceBox" label="Submit attendance" title="Submit attendance?" confirm="Submit attendance" tone="primary"
                              :action="$submit['action']" testid="submitBox">
                <x-slot:fields>
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $submit['key'] }}">
                </x-slot:fields>
                <p class="mb-0" data-testid="submitCounts">{{ $submit['words'] }}</p>
            </x-confirm-action>
        </div>
    @endif
</x-layouts.portal>
