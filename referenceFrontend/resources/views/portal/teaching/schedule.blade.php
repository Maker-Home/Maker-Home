{{--
    The form an instructor schedules a class with (App\Http\Controllers\Portal\Teaching\ShowScheduleSession,
    EVT-11, POR-12), a page of its own made for a phone (<x-modal-page>): Program, a choice among the
    programs the person teaches ($programs), the one chosen ($program) first; Date; Start time; End time,
    drawn where the program chosen states no length, and otherwise the end worked out from its length and
    shown ($ends); Areas, each with the part it is held for (admin.events.areas, EVT-25), chosen
    among $areas; and Schedule. With no program, it says so and asks nothing.

    A double booking is the admin's warning at the area and the time (admin.events.doubleBooking), with
    Schedule anyway beside Schedule, which sends the same with the double booking allowed; it is a submit
    button with a name and a value, so it works with script off. Every other refusal is drawn at the top in
    the server's words and at each field it names, with what was typed kept. $idempotencyKey is the key the
    form sends, so a second press makes no second class.
--}}
@use('App\ApiClient\RefusalCode')
@use('App\Http\Controllers\Portal\Teaching\ScheduleSession')
@use('App\Http\Controllers\Portal\Teaching\ShowScheduleSession')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $refusal = $faults->refusalFor($form);
    $doubleBooked = $refusal?->knownCode() === RefusalCode::AreaClash;
    $programFault = $faults->fieldFor($form, 'programId');
@endphp
<x-layouts.portal :title="ShowScheduleSession::TITLE" width="reading">
    @if ($programs === [])
        <x-page-header :title="ShowScheduleSession::TITLE" :back="$back" back-label="Teaching" />
        <x-card title="Programs" id="schedulePrograms" testid="schedulePrograms">
            <x-empty icon="calendar-event" testid="noProgramToSchedule">No programs to teach</x-empty>
        </x-card>
    @else
        <x-modal-page :title="ShowScheduleSession::TITLE" id="scheduleClass" testid="scheduleClassForm" save="Schedule"
                      :back="$back" :action="$action" :refusal="$doubleBooked ? null : $refusal">
            <x-slot:actions>
                @if ($doubleBooked)
                    <x-button :name="ScheduleSession::DOUBLE_BOOKING" value="1" testid="scheduleAnyway">Schedule anyway</x-button>
                @endif
            </x-slot:actions>
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            <x-field field="programId" :id="$form.'-programId'" label="Program" type="select" :value="$program?->id" :error="$programFault"
                     :options="collect($programs)->mapWithKeys(static fn ($offered): array => [$offered->id => $offered->name])->all()" />
            <x-field-row>
                <x-field :form="$form" :faults="$faults" field="date" label="Date" type="date" width="short" required />
                <x-field :form="$form" :faults="$faults" field="startTime" label="Start time" type="time" width="short" required api-field="startsAt" />
                @if ($program?->lengthSeconds === null)
                    <x-field :form="$form" :faults="$faults" field="endTime" label="End time" type="time" width="short" required api-field="endsAt" />
                @else
                    <div class="mb-3" data-testid="endShown">
                        <span class="form-label">End time</span>
                        <p class="form-control-plaintext mb-0">{{ $ends }}</p>
                    </div>
                @endif
            </x-field-row>
            @include('admin.sessions.areas', ['form' => $form, 'faults' => $faults, 'prefix' => 'areas', 'rows' => \App\Support\Admin\Sessions\AreaRows::typed($faults->form === $form && is_array(old('areas')) ? old('areas') : []), 'areaChoices' => \App\Support\Admin\Sessions\AreaRows::choices($areas)])
            @include('admin.sessions.doubleBooking', ['refusal' => $refusal])
        </x-modal-page>
    @endif
</x-layouts.portal>
