{{--
    Changing one holding of a role (App\Http\Controllers\Admin\Roles\ShowChangeRoleGrant, PRM-5, PRM-6, PRM-7):
    $holding as the person's record answers it, $name the person's name, $personId, $limits the areas,
    programs and mailing lists it may be limited to (admin.roles.limitField), the holding's limit chosen, and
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
    <x-modal-page operation="changeRoleGrant" :title="'Change '.$holding->role->name" id="changeRoleGrant" testid="changeGivenRoleForm" save="Save" method="patch"
                  :back="route('admin.roles.person', ['personId' => $personId])"
                  :action="route('admin.roles.changeGiven', ['personId' => $personId, 'roleGrantId' => $holding->id])"
                  :refusal="$refused" :etag="$etag">
        <x-slot:line>For {{ $name }}</x-slot:line>
        <input type="hidden" name="{{ LimitChoice::SHOWN }}" value="{{ LimitChoice::valueOf($holding->limit) }}">
        <input type="hidden" name="endsAtShown" value="{{ $holding->endsAt?->format(DATE_ATOM) }}">
        @include('admin.roles.limitField', ['choices' => $limits, 'chosen' => is_string($limitChosen) ? $limitChosen : '', 'current' => $holding->limit, 'fieldId' => 'changeLimit', 'refused' => $refused])
        <x-field field="endsAt" id="changeEndsAt" label="Ends" type="datetime-local" width="medium" :value="is_string($endsChosen) ? $endsChosen : ''" :hint="'Leave empty for no end date. Times are in '.$moments->zone()->getName().'.'" :error="$refused?->fields['endsAt'] ?? null" />
        <p class="form-hint mb-0">You may be asked to confirm it is you.</p>
    </x-modal-page>
</x-layouts.admin>
