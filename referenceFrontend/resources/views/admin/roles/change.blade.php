{{--
    Changing one holding of a role (App\Http\Controllers\Admin\Roles\ShowChangeGivenRole, PRM-5, PRM-6, PRM-7):
    $holding as the person's record answers it, $name the person's name, $personId, $limits the areas,
    courses and mailing lists it may be limited to (admin.roles.limitField), the holding's limit chosen, and
    $etag, the holding's version tag the form was drawn with (App\Support\Admin\RecordTags). It sends the end
    and the limit it showed beside the fields, so what is left as it was is kept. It is a form's own page
    (<x-modal-page>): the person's roles open it in a modal, and it is a page of its own with script off. A
    refusal comes back here, drawn in the server's words with what was typed.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@use('App\Support\Admin\Roles\LimitChoice')
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
    $limitChosen = old(LimitChoice::FIELD, LimitChoice::valueOf($holding->limit));
    $endsChosen = old('endsAt', $moments->forField($holding->endsAt));
@endphp
<x-layouts.admin :title="'Change '.$holding->role->name" width="reading">
    <x-modal-page :title="'Change '.$holding->role->name" id="changeGivenRole" testid="changeGivenRoleForm" save="Save" method="patch"
                  :back="route('admin.roles.person', ['personId' => $personId])"
                  :action="route('admin.roles.changeGiven', ['personId' => $personId, 'givenRoleId' => $holding->id])"
                  :refusal="$refused" :etag="$etag">
        <x-slot:line>For {{ $name }}</x-slot:line>
        <input type="hidden" name="{{ LimitChoice::SHOWN }}" value="{{ LimitChoice::valueOf($holding->limit) }}">
        <input type="hidden" name="endsAtShown" value="{{ $holding->endsAt?->format(DATE_ATOM) }}">
        @include('admin.roles.limitField', ['choices' => $limits, 'chosen' => is_string($limitChosen) ? $limitChosen : '', 'current' => $holding->limit, 'fieldId' => 'changeLimit', 'refused' => $refused])
        <div class="mb-3">
            <label class="form-label" for="changeEndsAt">Ends</label>
            <input type="datetime-local" @class(['form-control', 'is-invalid' => $refused?->concerns('endsAt')]) id="changeEndsAt" name="endsAt" value="{{ is_string($endsChosen) ? $endsChosen : '' }}" aria-describedby="changeEndsAtHint changeEndsAtError">
            <div class="form-hint" id="changeEndsAtHint">Leave empty for no end date. Times are in {{ $moments->zone()->getName() }}.</div>
            <x-admin.field-error field="endsAt" id="changeEndsAtError" />
        </div>
        <p class="form-hint mb-0">You may be asked to confirm it is you.</p>
    </x-modal-page>
</x-layouts.admin>
