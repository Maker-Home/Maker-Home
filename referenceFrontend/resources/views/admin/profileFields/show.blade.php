{{--
    One profile field, a page that is its form under its head, with Delete in More (MEM-13, ADM-1).
    $steps is the way back and the stepping, $saveWhyOff why Save is drawn disabled, $etag its version tag,
    $fieldsOpen whether the fields are open, and $kept the page it was opened from, which every address of the
    page keeps and the form carries as a hidden field. The name, who sees a value, the website directory's tick
    and the choices are sent as drawn, so a form sent unchanged sends nothing; Choices stands on a field of a
    choice type alone, with the words that a choice taken away stays on whoever picked it; the classes of
    Visible to that more people see than the field's own are drawn disabled with why while people have a value;
    the key, the type and how many people have a value are text. Delete says how many values it removes and that
    the key can't be used again, carries the field's name and its version tag, and is sent as a page of its own,
    since it goes on to where the page was opened from or to the list; it is drawn disabled with the kit's
    sentence for a person who may not make its call. After a refusal what was typed is put back and each field
    the API names is marked.
--}}
@use('App\Http\Controllers\Admin\ProfileFields\ChangeProfileField')
@use('App\Http\Controllers\Admin\ProfileFields\RetireProfileField')
@use('App\Http\Controllers\Admin\ProfileFields\ShowProfileField')
@use('App\Support\Admin\Lists\ListUrl')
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
                <x-confirm-action item id="retireProfileField" testid="retireProfileField" label="Delete" :title="'Delete '.$field->name.'?'" confirm="Delete" method="delete" page
                                  :action="route('admin.profileFields.retire', ['profileFieldKey' => $field->key, ...$kept])"
                                  :etag="RecordTags::forForm(request(), RetireProfileField::FORM, $field->etag)">
                    <x-slot:fields>
                        <input type="hidden" name="name" value="{{ $field->name }}">
                        @isset($kept[ListUrl::FIELD])<input type="hidden" name="{{ ListUrl::FIELD }}" value="{{ $kept[ListUrl::FIELD] }}">@endisset
                    </x-slot:fields>
                    <p>{{ ProfileFieldWords::valuesDeleted($field->valueCount) }}</p>
                    <p class="mb-0">The key <code>{{ $field->key }}</code> can't be used again. Programs that let instructors edit this field no longer list it.</p>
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
                @isset($kept[ListUrl::FIELD])
                    <input type="hidden" name="{{ ListUrl::FIELD }}" value="{{ $kept[ListUrl::FIELD] }}">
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
