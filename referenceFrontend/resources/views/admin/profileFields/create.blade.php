{{--
    A new profile field (App\Http\Controllers\Admin\ProfileFields\ShowCreateProfileField, MEM-13): its
    name, its key, which is filled from the name as it is typed until the person types a key of their own
    (data-mh-key-from, public/assets/formFits.js), its type, Text at first, its choices, shown only while
    the type is Single choice or Multiple choice, who sees a person's value, and whether a member may show
    it in the website directory. $idempotencyKey is the key the form sends, so a second press makes no
    second field. It is a form's own page (<x-modal-page>): the list opens it in a modal, and it is a page
    of its own with script off.
--}}
@use('App\Http\Controllers\Admin\ProfileFields\CreateProfileField')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\ProfileFieldWords')
<x-layouts.admin title="New field" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page title="New field" :id="CreateProfileField::FORM" testid="profileFieldForm" save="Create field"
                  :back="route('admin.profileFields.index')" :action="route('admin.profileFields.store')"
                  :refusal="$faults->refusalFor(CreateProfileField::FORM)">
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <x-field :form="CreateProfileField::FORM" :faults="$faults" field="name" label="Name" required autocomplete="off" maxlength="200" />
        <x-field :form="CreateProfileField::FORM" :faults="$faults" field="key" label="Key" required maxlength="40" autocomplete="off" spellcheck="false" data-mh-key-from="name" testid="profileFieldKey"
                 :hint="ProfileFieldWords::KEY_HINT" />
        <x-field :form="CreateProfileField::FORM" :faults="$faults" field="type" label="Type" type="select" :options="ProfileFieldWords::TYPES" value="text" required testid="profileFieldType"
                 :hint="ProfileFieldWords::TYPE_HINT" />
        @include('admin.profileFields.choices', ['form' => CreateProfileField::FORM, 'choices' => [], 'hint' => ProfileFieldWords::CHOICES_HINT, 'shownWhen' => 'type:choice multipleChoice'])
        @include('admin.profileFields.visibility', ['form' => CreateProfileField::FORM, 'visibility' => null, 'inDirectory' => false])
    </x-modal-page>
</x-layouts.admin>
