{{--
    Blocking an address or a range, a form's own page: the blocked addresses' page opens it in a modal, and it
    is a page of its own with script off. $refusal is the API's refusal of its last sending, drawn in the API's
    words with each field it names marked and what was typed put back; $zone is the organization's time zone, in
    which the end is typed; $idempotencyKey is the key the form sends, so a second press blocks once.
--}}
<x-layouts.admin title="Block an IP address" width="reading">
    <x-modal-page operation="blockAddress" title="Block an IP address" id="block" testid="blockForm" save="Block it"
                  :back="route('admin.limits.blocked')" :action="route('admin.limits.block')" :refusal="$refusal">
        <x-slot:line>It cannot reach the site until the block ends.</x-slot:line>
        <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <x-field id="blockRange" field="range" label="IP address or range" width="medium" :value="old('range', '')" required minlength="2" maxlength="49" spellcheck="false" class="font-monospace"
                 :error="$refusal?->fields['range'] ?? null" hint="One IP address, or a range written like 203.0.113.0/24." />
        <x-field id="blockReason" field="reason" label="Reason" :value="old('reason', '')" required maxlength="500" :error="$refusal?->fields['reason'] ?? null" />
        <x-field id="blockEndsAt" field="endsAt" label="Ends" type="datetime-local" width="medium" :value="old('endsAt', '')" :error="$refusal?->fields['endsAt'] ?? null"
                 :hint="'Leave it empty to block until an admin unblocks it. Times are in '.$zone.'.'" />
        <x-field id="blockConfirmOwnAddress" field="confirmOwnAddress" label="Block it even if it includes my own IP address" type="checkbox" :checked="old('confirmOwnAddress') === '1'" />
    </x-modal-page>
</x-layouts.admin>
