{{--
    A double booking, as a form of a session shows it (docs/design.md EVT-25): where the server answered
    the save `areaClash`, its words, which name the other session and its time, as a warning at the area and
    the times. The form then offers Book anyway beside it (admin.events.saveAnyway). Nothing is drawn
    for any other answer.

    $refusal is the form's refusal (App\Support\Api\ShownRefusal), or null.
--}}
@if ($refusal !== null && $refusal->knownCode() === \App\ApiClient\RefusalCode::AreaClash)
    <x-alert tone="warning" icon="alert-triangle" title="Double booking" role="alert" data-testid="doubleBooking">
        <p class="mb-0">{{ $refusal->fields !== [] ? implode(' ', array_values($refusal->fields)) : $refusal->message }}</p>
    </x-alert>
@endif
