{{--
    Ask to move (App\Http\Controllers\Portal\Teaching\ShowAskToMove, EVT-11, POR-12), a page of its own
    made for a phone (<x-modal-page>): the class's date, start time and end time ($times), filled with what
    stands and kept as typed after a refusal. Where the program's length is known ($endShown not null) the
    end is shown, worked out from the start, and is not a field; then its Areas ($areas,
    admin.events.areas, EVT-25), each with the part it is held for, filled with what stands and
    chosen among $areaChoices, drawn where it offers any; Reason; and Send request. Where the move would be made at once ($atOnce) the page is Move this class
    ($title) and its button Move ($save), and the form carries RequestChange::AT_ONCE. A double booking
    is the warning Schedule a class draws (admin.events.doubleBooking), with Move anyway beside the
    form's button, which sends the same with the double booking allowed; it is a submit button with a
    name and a value, so it works with script off. Any other refusal is drawn at the top in the server's
    words and at each field it names. $idempotencyKey is the key the form sends, so a second press asks once.
--}}
@use('App\ApiClient\SessionChangeRequestType')
@use('App\ApiClient\RefusalCode')
@use('App\Http\Controllers\Portal\Teaching\RequestChange')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $refusal = $faults->refusalFor($form);
    $doubleBooked = $refusal?->knownCode() === RefusalCode::AreaClash;
@endphp
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page :title="$title" id="askToMove" testid="askToMoveForm" :save="$save"
                  :back="$back" :action="$action" :refusal="$doubleBooked ? null : $refusal">
        <x-slot:line>{{ $session->title }}</x-slot:line>
        <x-slot:actions>
            @if ($doubleBooked)
                <x-button :name="RequestChange::DOUBLE_BOOKING" value="1" testid="moveAnyway">Move anyway</x-button>
            @endif
        </x-slot:actions>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="type" value="{{ SessionChangeRequestType::Move->value }}">
        @if ($atOnce)
            <input type="hidden" name="{{ RequestChange::AT_ONCE }}" value="1">
        @endif
        <x-field-row>
            <x-field :form="$form" :faults="$faults" field="date" label="Date" type="date" width="short" :value="$times['date']" required />
            <x-field :form="$form" :faults="$faults" field="startTime" label="Start time" type="time" width="short" :value="$times['startTime']" required api-field="startsAt" />
            @if ($endShown === null)
                <x-field :form="$form" :faults="$faults" field="endTime" label="End time" type="time" width="short" :value="$times['endTime']" required api-field="endsAt" />
            @else
                <div class="mb-3" data-testid="endShown">
                    <span class="form-label">End time</span>
                    <p class="form-control-plaintext mb-0">{{ $endShown }}</p>
                </div>
            @endif
        </x-field-row>
        @if ($areaChoices !== [])
            @include('admin.sessions.areas', ['form' => $form, 'faults' => $faults, 'prefix' => 'areas', 'rows' => $areas, 'areaChoices' => $areaChoices])
        @endif
        <x-field :form="$form" :faults="$faults" field="reason" label="Reason" type="textarea" required />
        @include('admin.sessions.doubleBooking', ['refusal' => $refusal])
    </x-modal-page>
</x-layouts.portal>
