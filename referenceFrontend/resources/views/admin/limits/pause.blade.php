{{--
    Pausing public checkout (App\Http\Controllers\Admin\Limits\ShowPausePublicCheckout, sent to
    App\Http\Controllers\Admin\Limits\PausePublicCheckout). It is a form's own page (<x-modal-page>): the
    public checkout page opens it in a modal, and it is a page of its own with script off. $refusal is
    the API's refusal of its last sending, drawn in the API's words with the reason marked where the API
    names it and what was typed put back. It carries $etag, the version tag of how checkout stands as read
    (App\Support\Admin\RecordTags).
--}}
<x-layouts.admin title="Pause checkout" width="reading">
    <x-modal-page title="Pause checkout" id="pause" testid="pauseForm" save="Pause checkout" method="put"
                  :back="route('admin.limits.checkout')" :action="route('admin.limits.pause')" :refusal="$refusal" :etag="$etag">
        <x-slot:line>Nobody can pay on the public pages until an admin resumes it. Members paying their own invoices while signed in still can.</x-slot:line>
        <div class="mb-0">
            <label class="form-label required" for="pauseReason">Reason</label>
            <input type="text" @class(['form-control', 'is-invalid' => $refusal?->concerns('reason')]) id="pauseReason" name="reason" value="{{ old('reason', '') }}" required maxlength="500" aria-describedby="pauseReasonHint pauseReasonError">
            <div class="form-hint" id="pauseReasonHint">Only admins see it.</div>
            <x-admin.field-error field="reason" id="pauseReasonError" />
        </div>
    </x-modal-page>
</x-layouts.admin>
