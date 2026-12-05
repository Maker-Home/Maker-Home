{{--
    The field that says how long a key may go unused before a warning, in seconds (the API's
    `heartbeatIntervalSeconds`), for making a key and changing one: `every` is its value, `refused` the refusal
    the last sending brought back, if any. Empty means a key that is not used regularly, so no warning
    comes.
--}}
<x-field id="keyEvery" field="heartbeatIntervalSeconds" label="Warn if not used for (seconds)" type="number" width="short" :value="$every" min="30" max="31536000" step="1" inputmode="numeric"
         :error="$refused?->fields['heartbeatIntervalSeconds'] ?? null" hint="Between 30 seconds and one year (31536000). Leave empty if the key is not used regularly." />
