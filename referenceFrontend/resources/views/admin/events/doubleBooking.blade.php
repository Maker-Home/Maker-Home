{{--
    A double booking, as a form of an event shows it (docs/design.md EVT-25): where the server answered
    the save `areaClash`, its words, which name the other event and its time, as a warning at the area and
    the times. The form then offers Save anyway beside Save (admin.events.saveAnyway). Nothing is drawn
    for any other answer.

    $refusal is the form's refusal (App\Support\Api\ShownRefusal), or null.
--}}
@if ($refusal !== null && $refusal->knownCode() === \App\ApiClient\RefusalCode::AreaClash)
    <div class="alert alert-warning" role="alert" data-testid="doubleBooking">
        <div class="d-flex">
            <div class="me-2">
                <x-icon name="alert-triangle" />
            </div>
            <div>
                <h2 class="alert-title h4">Double booking</h2>
                <p class="mb-0">{{ $refusal->fields !== [] ? implode(' ', array_values($refusal->fields)) : $refusal->message }}</p>
            </div>
        </div>
    </div>
@endif
