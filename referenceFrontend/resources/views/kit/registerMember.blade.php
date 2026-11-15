{{--
    The member's side of the registration panel as a signed-in member sees it, with sample words
    (kit/registerParts.blade.php): Register, as whom, the member's price, a saved card or another as plain
    choices, the agreement still to sign as a tick, and one button whose words carry the amount. It waits
    for the operations of events, so the button sends nothing. $panel starts the ids, so the page may draw
    it twice.
--}}
<x-register.side :id="$panel.'Title'" title="Register" line="As Sample Person" price="$160" price-note="member price" level="4">
    <div role="group" aria-labelledby="{{ $panel }}Title">
        <x-choices :name="$panel.'Card'" :id="$panel.'Card'" label="Pay with" class="mb-3"
                   :choices="['saved' => 'Card ending 4242', 'another' => 'Another card']" value="saved" />
        <label class="form-check mb-3">
            <input class="form-check-input" type="checkbox" name="waiver" value="1">
            <span class="form-check-label">I have read and I sign the liability waiver</span>
        </label>
        <button type="button" class="btn btn-primary w-100" data-testid="{{ $panel }}Register">Register and pay $160</button>
    </div>
</x-register.side>
