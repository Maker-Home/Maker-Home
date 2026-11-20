{{--
    The form that changes a person's contact details and emergency contact
    (App\Http\Controllers\Portal\Profile\ShowProfileForm, ShowChildForm): a form's own page
    (<x-modal-page>), which the profile, or the child's page, opens in a modal over itself, and which is a
    page of its own with script off. $person is the record it starts from; $own is false for a child's
    details, kept by their guardian; $form is the form's name, $action where it is sent and $back the page
    it was opened from. A refusal of it comes back to this page in the API's words, with what was typed
    and each field at fault marked.
    It carries $etag, the version tag of the record it was drawn with (App\Support\Admin\RecordTags).
--}}
@php
    $title = $own ? 'Edit your details' : 'Edit their details';
@endphp
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page :title="$title" id="details" :testid="$form.'Form'" save="Save the details" method="patch"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)" :etag="$etag"
                  :line="$own ? null : 'For '.$person->displayName">
        @include('portal.profile.detailsFields')
    </x-modal-page>
</x-layouts.portal>
