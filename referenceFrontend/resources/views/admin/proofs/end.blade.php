{{--
    End a proof early (App\Http\Controllers\Admin\Proofs\ShowEndProof, MEM-23): $proof is the proof as the
    person's list gives it, $personId whose it is. Reason is required; the person is never shown it. It goes
    with the proof's version tag. It is a form's own page (<x-modal-page>): the person's page opens it in a
    modal, and it is a page of its own with script off.
--}}
@use('App\Http\Controllers\Admin\Proofs\EndProof')
@php
    $list = \App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request());
    $title = 'End '.$proof->proofType->name;
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" id="endProof" testid="endProofForm" save="End"
                  :back="route('admin.people.show', ['personId' => $personId, ...$list])"
                  :action="route('admin.people.proofs.ended', ['personId' => $personId, 'proofId' => $proof->id, ...$list])"
                  :refusal="$faults->refusalFor(EndProof::FORM)"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), EndProof::FORM, $proof->etag)">
        <x-slot:line>From today the person no longer gets the lower price this proof gives.</x-slot:line>
        @foreach ($list as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        <x-field :form="EndProof::FORM" :faults="$faults" field="reason" label="Reason" required hint="For the admins. The person is not shown it." autocomplete="off" maxlength="200" testid="endReason" />
    </x-modal-page>
</x-layouts.admin>
