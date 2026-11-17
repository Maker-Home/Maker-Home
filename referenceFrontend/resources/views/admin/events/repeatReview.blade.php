{{--
    The step between the repeat form and the repeats (App\Http\Controllers\Admin\Events\ReviewRepeat,
    EVT-15): how many events will be made, how they repeat and in what state each starts, said before the
    press, with what was chosen carried on in hidden fields and the idempotency key that makes a second
    press make one set. No day is worked out here: the server places each repeat. $repeat is what was
    chosen (App\ApiClient\RepeatEventRequest); $managed the event as readManagedEvent answered it and
    $event its calendar part. In a modal it is drawn in place of the repeat form.
--}}
@use('App\ApiClient\Omitted')
@use('App\Support\Admin\Events\EventWords')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $weeks = $repeat->weeks instanceof Omitted ? null : $repeat->weeks;
    $made = $repeat->times === 1 ? 'one more event' : $repeat->times.' more events';
@endphp
<x-layouts.admin title="Repeat the event" width="reading">
    <x-modal-page title="Repeat the event" id="repeatReview" testid="repeatReview" :save="$repeat->times === 1 ? 'Create 1 event' : 'Create '.$repeat->times.' events'"
                  :back="route('admin.events.repeat', ['eventId' => $event->id])"
                  :action="route('admin.events.makeRepeats', ['eventId' => $event->id])">
        <x-slot:line>{{ $event->title }}</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="pattern" value="{{ $repeat->pattern->value }}">
        @if ($weeks !== null)
            <input type="hidden" name="weeks" value="{{ $weeks }}">
        @endif
        <input type="hidden" name="times" value="{{ $repeat->times }}">
        <p class="fs-3 mb-2" data-testid="repeatCount">This creates {{ $made }}, {{ EventWords::patternDoes($repeat->pattern, $weeks) }}, after this one.</p>
        <p class="mb-2">Each is an event of its own, at the same time of day where the organization is, with this one's facts and location. Each starts as this one stands now: {{ strtolower(EventWords::state($managed->state)) }}.</p>
        <p class="text-secondary mb-0">If another event has booked the room at any of their times, none is created, and you are told which event booked it.</p>
    </x-modal-page>
</x-layouts.admin>
