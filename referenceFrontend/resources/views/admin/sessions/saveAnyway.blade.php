{{--
    The button Book anyway, drawn beside the double booking's words only where the server answered the save
    `areaClash`: it sends the form again as it is, with the double booking allowed (EVT-25). $refusal is the
    form's refusal, or null; $formAction the address it sends to where that is not the form's, or null. It is a
    submit button with a name and a value, so it works with script off.
--}}
@if ($refusal !== null && $refusal->knownCode() === \App\ApiClient\RefusalCode::AreaClash)
    <x-button :name="\App\Http\Controllers\Admin\Sessions\SessionInput::DOUBLE_BOOKING" value="1" testid="saveAnyway" :formaction="$formAction ?? null">Book anyway</x-button>
@endif
