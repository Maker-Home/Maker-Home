{{--
    One profile field, a page that is its form (App\Http\Controllers\Admin\ProfileFields\ShowProfileField,
    MEM-13, ADM-1, D317). Under its head (<x-record-head>, the part #profileFieldHead), which stays in view: the
    way back and stepping ($steps), its name; Save, which sends the form, with Discard and "Unsaved changes",
    drawn disabled with $saveWhyOff where the person may not change fields (changeProfileField); and More, which
    holds Delete, an "are you sure" box that says how many values it removes and that the key can't be used
    again, carries the field's name for the sentence that says it was deleted and its version tag as it was
    read, and is sent as a page of its own (page), since it goes on to where the page was opened from, or to
    the list of fields; it is drawn disabled with the kit's sentence for a person who may not make its call.
    Every address of the page that comes back to it keeps where it was opened from ($kept).

    The part #profileFieldDetails holds the form (#profileFieldForm, PATCH to the page's own address, acting in
    place), with $etag, its refusal, the place it was opened from as a hidden field, and in hidden fields the
    name, who sees a value, the website directory's tick and the choices as drawn, so a form sent unchanged
    sends nothing. It is one section, so the head draws no links: Name; Choices, for a field of a choice type
    alone, with the words that a choice taken away stays on whoever picked it; Visible to, whose classes that
    more people see than the field's own are drawn disabled with the words that say why while people have a
    value (admin.profileFields.visibility); and the website directory's tick; all open where $fieldsOpen. Its
    key and its type are text, since they can't be changed, and so is how many people have a value, where the
    API counted them. After a refusal what was typed is put back and each field the API names is marked.
--}}
@use('App\Http\Controllers\Admin\ProfileFields\ChangeProfileField')
@use('App\Http\Controllers\Admin\ProfileFields\RetireProfileField')
@use('App\Http\Controllers\Admin\ProfileFields\ShowProfileField')
@use('App\Support\Admin\Lists\ListAddress')
@use('App\Support\Admin\ProfileFieldInput')
@use('App\Support\Admin\ProfileFieldWords')
@use('App\Support\Admin\RecordTags')
@php
    $form = ChangeProfileField::FORM;
    $refused = $faults->refusalFor($form);
    $visibility = ChangeProfileField::visibilityValue($field->visibility);
    $withChoices = in_array(ProfileFieldInput::typeOf($field->type), ProfileFieldInput::WITH_CHOICES, true);
@endphp
<x-layouts.admin :title="$field->name">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$field->name" :steps="$steps" part="profileFieldHead" :form="ShowProfileField::FORM_ID" :save-why-off="$saveWhyOff"
                   :discard="route('admin.profileFields.show', ['profileFieldKey' => $field->key, ...$kept])" :redraw="ShowProfileField::DETAILS" :changed="$faults->form === $form">
        <x-slot:actions>
            <x-permitted-action item operation="retireProfileField" label="Delete" testid="retireProfileField">
                <x-confirm-action item id="retireProfileField" testid="retireProfileField" label="Delete" :title="'Delete '.$field->name.'?'" confirm="Delete the field" method="delete" page
                                  :action="route('admin.profileFields.retire', ['profileFieldKey' => $field->key, ...$kept])"
                                  :etag="RecordTags::forForm(request(), RetireProfileField::FORM, $field->etag)">
                    <x-slot:fields>
                        <input type="hidden" name="name" value="{{ $field->name }}">
                        @isset($kept[ListAddress::FIELD])<input type="hidden" name="{{ ListAddress::FIELD }}" value="{{ $kept[ListAddress::FIELD] }}">@endisset
                    </x-slot:fields>
                    <p>{{ ProfileFieldWords::valuesDeleted($field->valueCount) }}</p>
                    <p class="mb-0">The key <code>{{ $field->key }}</code> can't be used again. Courses that let instructors edit this field no longer list it.</p>
                </x-confirm-action>
            </x-permitted-action>
        </x-slot:actions>
    </x-record-head>
    <div class="mh-record">
        <div id="profileFieldDetails" data-mh-part>
            <form id="{{ ShowProfileField::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.profileFields.change', ['profileFieldKey' => $field->key, ...$kept]) }}"
                  data-mh-target="{{ \App\Http\Controllers\Admin\ProfileFields\ShowProfileField::DETAILS }}" data-testid="profileFieldForm">
                @csrf
                @method('PATCH')
                <x-record-tag :etag="$etag" />
                @isset($kept[ListAddress::FIELD])
                    <input type="hidden" name="{{ ListAddress::FIELD }}" value="{{ $kept[ListAddress::FIELD] }}">
                @endisset
                <input type="hidden" name="{{ ChangeProfileField::DRAWN_NAME }}" value="{{ $field->name }}">
                <input type="hidden" name="{{ ChangeProfileField::DRAWN_VISIBILITY }}" value="{{ $visibility }}">
                <input type="hidden" name="{{ ChangeProfileField::DRAWN_IN_DIRECTORY }}" value="{{ $field->inWebsiteDirectory ? '1' : '0' }}">
                @if ($withChoices)
                    <input type="hidden" name="{{ ChangeProfileField::DRAWN_CHOICES }}" value="{{ implode("\n", $field->choices ?? []) }}">
                @endif
                @if ($refused !== null)
                    <div class="mh-record__refusal" data-testid="profileFieldRefused"><x-refusal :refusal="$refused" /></div>
                @endif
                <x-record-section id="profileFieldSection" title="Profile field" card testid="sectionProfileField">
                    <fieldset @disabled(! $fieldsOpen) data-testid="profileFieldFields">
                        @if ($saveWhyOff !== null)
                            <div class="form-hint mb-3" data-testid="profileFieldNoPermission">{{ $saveWhyOff }}</div>
                        @endif
                        <x-field :form="$form" :faults="$faults" field="name" label="Name" width="long" :value="$field->name" required autocomplete="off" maxlength="200" />
                        @if ($withChoices)
                            @include('admin.profileFields.choices', ['form' => $form, 'choices' => $field->choices ?? [], 'hint' => ProfileFieldWords::CHOICES_KEPT])
                        @endif
                        @include('admin.profileFields.visibility', ['form' => $form, 'visibility' => $visibility, 'inDirectory' => $field->inWebsiteDirectory, 'valueCount' => $field->valueCount ?? 0])
                    </fieldset>
                    <dl class="row mb-0" data-testid="profileFieldFacts">
                        <dt class="col-5">Key</dt>
                        <dd class="col-7"><code data-testid="profileFieldKey">{{ $field->key }}</code><div class="form-hint">{{ ProfileFieldWords::KEY_FIXED }}</div></dd>
                        <dt class="col-5">Type</dt>
                        <dd class="col-7"><span data-testid="profileFieldType">{{ ProfileFieldWords::type($field) }}</span><div class="form-hint">{{ ProfileFieldWords::KEY_FIXED }}</div></dd>
                        @if ($field->valueCount !== null)
                            <dt class="col-5">Values</dt>
                            <dd class="col-7" data-testid="profileFieldValues">{{ ProfileFieldWords::values($field) }}</dd>
                        @endif
                    </dl>
                </x-record-section>
            </form>
        </div>
    </div>
</x-layouts.admin>
