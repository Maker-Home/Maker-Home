{{--
    End an affiliation early (App\Http\Controllers\Admin\Affiliations\ShowEndAffiliation, MEM-23): $affiliation is the affiliation as the
    person's list gives it, $personId whose it is. Reason is required; the person is never shown it. It goes
    with the affiliation's version tag. It is a form's own page (<x-modal-page>): the person's page opens it in a
    modal, and it is a page of its own with script off.
--}}
@use('App\Http\Controllers\Admin\Affiliations\EndAffiliation')
@php
    $list = \App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request());
    $title = 'End '.$affiliation->affiliationType->name;
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page operation="endAffiliation" :title="$title" id="endAffiliation" testid="endAffiliationForm" save="End"
                  :back="route('admin.people.show', ['personId' => $personId, ...$list])"
                  :action="route('admin.people.affiliations.ended', ['personId' => $personId, 'affiliationId' => $affiliation->id, ...$list])"
                  :refusal="$faults->refusalFor(EndAffiliation::FORM)"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), EndAffiliation::FORM, $affiliation->etag)">
        <x-slot:line>From today the person no longer gets the lower price this affiliation gives.</x-slot:line>
        @foreach ($list as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        <x-field :form="EndAffiliation::FORM" :faults="$faults" field="reason" label="Reason" required hint="For the admins. The person is not shown it." autocomplete="off" maxlength="200" testid="endReason" />
    </x-modal-page>
</x-layouts.admin>
