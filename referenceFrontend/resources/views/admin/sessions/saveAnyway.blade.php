{{--
    The button Book anyway (docs/design.md EVT-25): drawn beside the double booking's words only where the server answered the
    save `areaClash`, it sends the form again as it is, with the double booking allowed
    (App\Http\Controllers\Admin\Sessions\SessionInput::DOUBLE_BOOKING). It is a submit button with a name and
    a value, so it works with script off. `formaction`, where given, sends it to another address than the
    form's.

    $refusal is the form's refusal (App\Support\Api\ShownRefusal), or null; $formAction the address, or null.
--}}
@if ($refusal !== null && $refusal->knownCode() === \App\ApiClient\RefusalCode::AreaClash)
    <x-button :name="\App\Http\Controllers\Admin\Sessions\SessionInput::DOUBLE_BOOKING" value="1" testid="saveAnyway" :formaction="$formAction ?? null">Book anyway</x-button>
@endif
