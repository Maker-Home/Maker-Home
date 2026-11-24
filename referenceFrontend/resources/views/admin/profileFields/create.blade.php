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
        @include('admin.shared.field', ['form' => CreateProfileField::FORM, 'field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off', 'maxlength' => 200])
        @php
            $keyId = CreateProfileField::FORM.'-key';
            $keyFault = $faults->fieldFor(CreateProfileField::FORM, 'key');
            $keyTyped = $faults->form === CreateProfileField::FORM ? old('key', '') : '';
        @endphp
        <div class="mb-3">
            <label class="form-label required" for="{{ $keyId }}">Key</label>
            <input type="text" @class(['form-control', 'is-invalid' => $keyFault !== null]) id="{{ $keyId }}" name="key" value="{{ is_string($keyTyped) ? $keyTyped : '' }}"
                   maxlength="40" autocomplete="off" spellcheck="false" required data-mh-key-from="name" data-testid="profileFieldKey"
                   @if ($keyFault !== null) aria-invalid="true" @endif aria-describedby="{{ $keyId }}-hint{{ $keyFault !== null ? ' '.$keyId.'-error' : '' }}">
            <div class="form-hint" id="{{ $keyId }}-hint">{{ ProfileFieldWords::KEY_HINT }}</div>
            @if ($keyFault !== null)
                <div class="invalid-feedback" id="{{ $keyId }}-error">{{ $keyFault }}</div>
            @endif
        </div>
        @php
            $typeId = CreateProfileField::FORM.'-type';
            $typeFault = $faults->fieldFor(CreateProfileField::FORM, 'type');
            $typeChosen = $faults->form === CreateProfileField::FORM ? old('type', 'text') : 'text';
        @endphp
        <div class="mb-3">
            <label class="form-label required" for="{{ $typeId }}">Type</label>
            <select @class(['form-select', 'is-invalid' => $typeFault !== null]) id="{{ $typeId }}" name="type" data-testid="profileFieldType"
                    @if ($typeFault !== null) aria-invalid="true" @endif aria-describedby="{{ $typeId }}-hint{{ $typeFault !== null ? ' '.$typeId.'-error' : '' }}">
                @foreach (ProfileFieldWords::TYPES as $typeValue => $typeWords)
                    <option value="{{ $typeValue }}" @selected($typeValue === $typeChosen)>{{ $typeWords }}</option>
                @endforeach
            </select>
            <div class="form-hint" id="{{ $typeId }}-hint">{{ ProfileFieldWords::TYPE_HINT }}</div>
            @if ($typeFault !== null)
                <div class="invalid-feedback" id="{{ $typeId }}-error">{{ $typeFault }}</div>
            @endif
        </div>
        @include('admin.profileFields.choices', ['form' => CreateProfileField::FORM, 'choices' => [], 'hint' => ProfileFieldWords::CHOICES_HINT, 'shownWhen' => 'type:choice multipleChoice'])
        @include('admin.profileFields.visibility', ['form' => CreateProfileField::FORM, 'visibility' => null, 'inDirectory' => false])
    </x-modal-page>
</x-layouts.admin>
