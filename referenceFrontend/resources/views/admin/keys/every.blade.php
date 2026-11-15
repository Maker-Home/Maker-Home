{{--
    The field that says how long a key may go unused before a warning, in seconds (the API's
    `expectedEverySeconds`), for making a key and changing one: `every` is its value, `refused` the refusal
    the last sending brought back, if any. Empty means a key that is not used regularly, so no warning
    comes.
--}}
<div class="mb-3">
    <label class="form-label" for="keyEvery">Warn if not used for (seconds)</label>
    <input type="number" min="60" max="31536000" step="1" inputmode="numeric" @class(['form-control', 'is-invalid' => $refused?->concerns('expectedEverySeconds')]) id="keyEvery" name="expectedEverySeconds" value="{{ $every }}" aria-describedby="keyEveryHint keyEveryError">
    <div class="form-hint" id="keyEveryHint">Between 60 seconds and one year (31536000). Leave empty if the key is not used regularly.</div>
    <x-admin.field-error field="expectedEverySeconds" id="keyEveryError" />
</div>
