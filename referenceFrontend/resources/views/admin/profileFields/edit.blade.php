{{--
    Changing a profile field (App\Http\Controllers\Admin\ProfileFields\ShowEditProfileField, MEM-13):
    $field is the field as the API's list answers it, which the form starts from. Its key is drawn disabled
    and never sent, since it does not change. The form carries the field's version tag. It is a form's own
    page (<x-modal-page>): the list opens it in a modal, and it is a page of its own with script off.
--}}
@use('App\ApiClient\ProfileFieldVisibility')
@use('App\Http\Controllers\Admin\ProfileFields\ChangeProfileField')
@use('App\Support\Admin\ProfileFieldWords')
@use('App\Support\Admin\RecordTags')
<x-layouts.admin :title="'Edit '.$field->name" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="'Edit '.$field->name" :id="ChangeProfileField::FORM" testid="profileFieldChangeForm" save="Save" method="patch"
                  :back="route('admin.profileFields.index')" :action="route('admin.profileFields.change', ['profileFieldKey' => $field->key])"
                  :refusal="$faults->refusalFor(ChangeProfileField::FORM)"
                  :etag="RecordTags::forForm(request(), ChangeProfileField::FORM, $field->etag)">
        @include('admin.shared.field', ['form' => ChangeProfileField::FORM, 'field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off', 'maxlength' => 200, 'value' => $field->name])
        @include('admin.shared.field', ['form' => ChangeProfileField::FORM, 'field' => 'key', 'name' => 'key', 'label' => 'Key', 'value' => $field->key, 'disabled' => true, 'hint' => ProfileFieldWords::KEY_FIXED, 'testid' => 'profileFieldKey'])
        @include('admin.profileFields.visibility', ['form' => ChangeProfileField::FORM, 'visibility' => $field->visibility instanceof ProfileFieldVisibility ? $field->visibility->value : $field->visibility, 'inDirectory' => $field->inWebsiteDirectory])
    </x-modal-page>
</x-layouts.admin>
