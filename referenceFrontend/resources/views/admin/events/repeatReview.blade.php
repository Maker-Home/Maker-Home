{{--
    The step between the repeat form and the repeats (App\Http\Controllers\Admin\Events\ReviewRepeat,
    EVT-15): how many events will be made, how they repeat and in what state each starts, said before the
    press, with what was chosen carried on in hidden fields and the idempotency key that makes a second
    press make one set. No day is worked out here: the server places each repeat. $repeat is what was
    chosen, as the recurrence it is sent as (App\ApiClient\RepeatEventRequest); $event the event as
    readEvent answered it.
    In a modal it is drawn in place of the repeat form.
--}}
@use('App\Support\Admin\Events\EventWords')
@use('App\Support\Admin\Events\RepeatChoice')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $recurrence = $repeat->recurrence;
    $pattern = RepeatChoice::of($recurrence);
    $weeks = $pattern === RepeatChoice::EveryWeeks && is_int($recurrence->interval) ? $recurrence->interval : null;
    $times = is_int($recurrence->count) ? $recurrence->count - 1 : 0;
    $made = $times === 1 ? 'one more event' : $times.' more events';
@endphp
<x-layouts.admin title="Repeat the event" width="reading">
    <x-modal-page title="Repeat the event" id="repeatReview" testid="repeatReview" :save="$times === 1 ? 'Create 1 event' : 'Create '.$times.' events'"
                  :back="route('admin.events.repeat', ['eventId' => $event->id])"
                  :action="route('admin.events.makeRepeats', ['eventId' => $event->id])">
        <x-slot:line>{{ $event->title }}</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="pattern" value="{{ $pattern->value }}">
        @if ($weeks !== null)
            <input type="hidden" name="weeks" value="{{ $weeks }}">
        @endif
        <input type="hidden" name="times" value="{{ $times }}">
        <p class="fs-3 mb-2" data-testid="repeatCount">This creates {{ $made }}, {{ EventWords::patternDoes($pattern, $weeks) }}, after this one.</p>
        <p class="mb-2">Each is an event of its own, at the same time of day, with this one's facts and location. Each starts as this one stands now: {{ strtolower(EventWords::state($event->state)) }}.</p>
        <p class="text-secondary mb-0">If another event has booked the area at any of their times, you are told which, and none is created unless you press Save anyway.</p>
    </x-modal-page>
</x-layouts.admin>
