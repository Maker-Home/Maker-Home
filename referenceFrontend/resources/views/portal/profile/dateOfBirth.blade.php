{{--
    The form on which a person gives their own date of birth, once (App\Http\Controllers\Portal\Profile\ShowDateOfBirthForm):
    a form's own page (<x-modal-page>), which the profile opens in a modal over itself, and which is a page of
    its own with script off. One field, no later than $today; under it, that the day can't be changed later,
    since the form is the confirm. $form is the form's name, $action where it is sent and $back the profile. A
    refusal of it comes back to this page in the API's words, with what was typed and the field marked. It
    carries $etag, the version tag of the record it was drawn with (App\Support\Admin\RecordTags).
--}}
@use('App\Http\Controllers\Portal\Profile\ShowDateOfBirthForm')
@use('App\Http\Controllers\Portal\Profile\SetDateOfBirth')
<x-layouts.portal :title="ShowDateOfBirthForm::TITLE" width="reading">
    <x-modal-page :title="ShowDateOfBirthForm::TITLE" id="dateOfBirth" :testid="$form.'Form'" save="Save" method="put"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)" :etag="$etag">
        @include('portal.shared.field', ['field' => SetDateOfBirth::FIELD, 'name' => SetDateOfBirth::FIELD, 'label' => 'Date of birth', 'type' => 'date', 'autocomplete' => 'bday', 'required' => true, 'max' => $today,
            'hint' => 'Check it before you save. You can\'t change it later. Only an admin can correct it.'])
    </x-modal-page>
</x-layouts.portal>
