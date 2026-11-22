{{--
    The form that changes a person's contact details and emergency contact
    (App\Http\Controllers\Portal\Profile\ShowProfileForm, ShowChildForm): a form's own page
    (<x-modal-page>), which the profile, or the child's page, opens in a modal over itself, and which is a
    page of its own with script off. $person is the record it starts from; $own is false for a child's
    details, kept by their guardian; $form is the form's name, $action where it is sent and $back the page
    it was opened from. A refusal of it comes back to this page in the API's words, with what was typed
    and each field at fault marked.
    One's own form also holds the photo, under the details (portal.profile.photoFields), and is sent as a
    file; it loads public/assets/camera.js, which takes a picture with the device's camera. Where the
    details were saved and the photo refused ($photoNotSaved), it says so above the fields, and the
    refusal is drawn beside the photo, not above the form.
    It carries $etag, the version tag of the record it was drawn with (App\Support\Admin\RecordTags).
--}}
@use('App\Http\Controllers\Portal\Profile\UpdateProfile')
@php
    $title = $own ? 'Edit your details' : 'Edit their details';
    $refusal = $faults->refusalFor($form);
    $photoOnly = $own && $photoNotSaved;
@endphp
<x-layouts.portal :title="$title" width="reading">
    @if ($own)
        <x-slot:scripts>
            <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
        </x-slot:scripts>
    @endif
    <x-modal-page :title="$title" id="details" :testid="$form.'Form'" save="Save the details" method="patch" :files="$own"
                  :back="$back" :action="$action" :refusal="$photoOnly ? null : $refusal" :etag="$etag"
                  :line="$own ? null : 'For '.$person->displayName">
        @if ($photoOnly)
            <div class="alert alert-info" role="status" data-testid="photoNotSaved">{{ UpdateProfile::PHOTO_NOT_SAVED_WORDS }}</div>
        @endif
        @include('portal.profile.detailsFields')
        @if ($own)
            @include('portal.profile.photoFields')
        @endif
    </x-modal-page>
</x-layouts.portal>
