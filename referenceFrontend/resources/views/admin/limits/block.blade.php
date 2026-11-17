{{--
    Blocking an address or a range (App\Http\Controllers\Admin\Limits\ShowBlockAddress, sent to
    App\Http\Controllers\Admin\Limits\BlockAddress). It is a form's own page (<x-modal-page>): the blocked
    addresses' page opens it in a modal, and it is a page of its own with script off. $refusal is the
    API's refusal of its last sending, drawn in the API's words with each field it names marked and what
    was typed put back; $zone is the organization's time zone, in which the end is typed.
--}}
<x-layouts.admin title="Block an IP address" width="reading">
    <x-modal-page title="Block an IP address" id="block" testid="blockForm" save="Block it"
                  :back="route('admin.limits.blocked')" :action="route('admin.limits.block')" :refusal="$refusal">
        <x-slot:line>It cannot reach the site until the block ends.</x-slot:line>
        <div class="mb-3">
            <label class="form-label required" for="blockRange">IP address or range</label>
            <input type="text" @class(['form-control', 'font-monospace', 'is-invalid' => $refusal?->concerns('range')]) id="blockRange" name="range" value="{{ old('range', '') }}" required minlength="2" maxlength="49" spellcheck="false" aria-describedby="blockRangeHint blockRangeError">
            <div class="form-hint" id="blockRangeHint">One IP address, or a range written like 203.0.113.0/24.</div>
            <x-admin.field-error field="range" id="blockRangeError" />
        </div>
        <div class="mb-3">
            <label class="form-label required" for="blockReason">Reason</label>
            <input type="text" @class(['form-control', 'is-invalid' => $refusal?->concerns('reason')]) id="blockReason" name="reason" value="{{ old('reason', '') }}" required maxlength="500" aria-describedby="blockReasonError">
            <x-admin.field-error field="reason" id="blockReasonError" />
        </div>
        <div class="mb-3">
            <label class="form-label" for="blockEndsAt">Ends</label>
            <input type="datetime-local" @class(['form-control', 'is-invalid' => $refusal?->concerns('endsAt')]) id="blockEndsAt" name="endsAt" value="{{ old('endsAt', '') }}" aria-describedby="blockEndsAtHint blockEndsAtError">
            <div class="form-hint" id="blockEndsAtHint">Leave it empty to block until an admin unblocks it. Times are in {{ $zone }}.</div>
            <x-admin.field-error field="endsAt" id="blockEndsAtError" />
        </div>
        <label class="form-check mb-0">
            <input class="form-check-input" type="checkbox" name="confirmOwnAddress" value="1" @checked(old('confirmOwnAddress') === '1')>
            <span class="form-check-label">Block it even if it includes my own IP address</span>
        </label>
    </x-modal-page>
</x-layouts.admin>
