{{--
    Withdraw a violation, a form's own page: the reason, required, for the admins (VIO-8). $violation is the
    violation as read, $title the form's title, with its type and day, $idempotencyKey the key the form sends,
    and $carried the page it was opened from, which the form carries and $back leads to. It goes with the
    violation's version tag; the violation's page and the person's Violations tab open it in a modal, and it is
    a page of its own with script off. Withdraw is drawn disabled where the person may not withdraw violations.
--}}
@use('App\Http\Controllers\Admin\Violations\WithdrawViolation')
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page operation="withdrawViolation" :title="$title" id="withdrawViolation" testid="withdrawViolationForm" save="Withdraw"
                  :back="$back" :action="route('admin.violations.withdrawn', ['violationId' => $violation->id, ...$carried])"
                  :refusal="$faults->refusalFor(WithdrawViolation::FORM)"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), WithdrawViolation::FORM, $violation->etag)">
        <x-slot:line>It counts for nothing from now and stays on the record as withdrawn. It cannot be undone. Where its type tells the person, they are told it is withdrawn.</x-slot:line>
        @foreach ($carried as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <x-field :form="WithdrawViolation::FORM" :faults="$faults" field="reason" label="Reason" type="textarea" required maxlength="2000" hint="For the admins, such as Recorded on the wrong person." testid="withdrawReason" />
    </x-modal-page>
</x-layouts.admin>
