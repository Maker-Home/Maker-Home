{{--
    The button Save anyway (docs/design.md EVT-25): drawn beside Save only where the server answered the
    save `areaClash`, it sends the form again as it is, with the double booking allowed
    (App\Http\Controllers\Admin\Events\EventInput::DOUBLE_BOOKING). It is a submit button with a name and
    a value, so it works with script off. `formaction`, where given, sends it to another address than the
    form's.

    $refusal is the form's refusal (App\Support\Api\ShownRefusal), or null; $formAction the address, or null.
--}}
@if ($refusal !== null && $refusal->knownCode() === \App\ApiClient\RefusalCode::AreaClash)
    <button type="submit" class="btn btn-warning" name="{{ \App\Http\Controllers\Admin\Events\EventInput::DOUBLE_BOOKING }}" value="1"@if (($formAction ?? null) !== null) formaction="{{ $formAction }}"@endif data-testid="saveAnyway">Save anyway</button>
@endif
