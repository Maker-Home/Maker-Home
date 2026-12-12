{{--
    New profile field (App\Http\Controllers\Admin\ProfileFields\ShowCreateProfileField, MEM-13, D317), a new
    record's page that is its form: the record head (<x-record-head>, the part #profileFieldNewHead) with Back
    alone to Profile fields ($steps), Create where Save stands, and no More and no Discard; its button can be
    pressed from the start. Where the person may not make a field ($saveWhyOff) the fields and Create are drawn
    disabled with the kit's words. It is one section, Profile field, so the head draws no links: its name; its
    key, which is filled from the name as it is typed until the person types a key of their own
    (data-mh-key-from, public/assets/formFits.js); its type, Text at first; its choices, shown only while the
    type is Single choice or Multiple choice; who sees a person's value; and whether a member may show it in
    the website directory. The form (#profileFieldNewForm) is sent as a page (data-mh-page) to its own
    address, since its answer is the new field's page, and carries $idempotencyKey, the key its save sends, so
    a second press makes no second field. A refusal is drawn at the top of the form, and each field it names
    is marked, with what was typed kept.
--}}
@use('App\Http\Controllers\Admin\ProfileFields\CreateProfileField')
@use('App\Http\Controllers\Admin\ProfileFields\ShowCreateProfileField')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\ProfileFieldWords')
@php
    $form = CreateProfileField::FORM;
    $refusal = $faults->refusalFor($form);
@endphp
<x-layouts.admin :title="ShowCreateProfileField::TITLE">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="ShowCreateProfileField::TITLE" :steps="$steps" :form="ShowCreateProfileField::FORM_ID" save="Create" :save-why-off="$saveWhyOff" part="profileFieldNewHead" :changed="$faults->form === $form" />
    <div class="mh-record">
        <form id="{{ ShowCreateProfileField::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.profileFields.store') }}" data-mh-page data-testid="profileFieldForm">
            @csrf
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            @if ($refusal !== null)
                <div class="mh-record__refusal" data-testid="profileFieldRefused"><x-refusal :refusal="$refusal" /></div>
            @endif
            <fieldset @disabled($saveWhyOff !== null) class="mh-record__fields">
                <x-record-section id="profileFieldNewSection" title="Profile field" card testid="sectionProfileField">
                    @if ($saveWhyOff !== null)
                        <div class="form-hint mb-3" data-testid="profileFieldNoPermission">{{ $saveWhyOff }}</div>
                    @endif
                    <x-field :form="$form" :faults="$faults" field="name" label="Name" width="long" required autocomplete="off" maxlength="200" />
                    <x-field :form="$form" :faults="$faults" field="key" label="Key" width="medium" required maxlength="40" autocomplete="off" spellcheck="false" data-mh-key-from="name" testid="profileFieldKey"
                             :hint="ProfileFieldWords::KEY_HINT" />
                    <x-field :form="$form" :faults="$faults" field="type" label="Type" type="select" :options="ProfileFieldWords::TYPES" value="text" required testid="profileFieldType"
                             :hint="ProfileFieldWords::TYPE_HINT" />
                    @include('admin.profileFields.choices', ['form' => $form, 'choices' => [], 'hint' => ProfileFieldWords::CHOICES_HINT, 'shownWhen' => 'type:choice multipleChoice', 'typeChosen' => $faults->form === $form ? (string) old('type', 'text') : 'text'])
                    @include('admin.profileFields.visibility', ['form' => $form, 'visibility' => null, 'inDirectory' => false])
                </x-record-section>
            </fieldset>
        </form>
    </div>
</x-layouts.admin>
