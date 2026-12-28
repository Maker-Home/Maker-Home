{{--
    One system setting's page, which is its form, for an admin (OPS-16, SEC-4, ADM-1): under the record head
    with its stepping ($steps), Save drawn disabled with $saveWhyOff, and More with History, Make secret and
    Reset to default, each behind a confirm that carries the setting's version tag; then the form the head's
    Save sends, with $etag, its refusal ($faults) and $othersSaved, its whole value ($wholeValue) in a field
    shaped by the setting's declared type ($type, $rowsShape, $itemsShape, $pluginChoices,
    $destinationChoices, $current) and its entries to change ($entries), each group disabled with the kit's
    words where the person may not make its call ($setOpen, $patchOpen). A secret's field is always drawn
    empty, behind a masked placeholder where a value is saved, and what was typed into one is never put
    back; a plain field shows the setting's default as its placeholder. Every address that comes back to the page keeps
    the place it was opened from ($kept).
--}}
@use('App\ApiClient\SettingType')
@use('App\Http\Controllers\Admin\Settings\ChangeSetting')
@use('App\Http\Controllers\Admin\Settings\ShowSetting')
@use('App\Support\Admin\Lists\ListUrl')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Admin\SettingWords')
@use('App\Support\Kit\NoPermission')
@use('App\Support\Kit\SavedSecret')
@php
    $form = ChangeSetting::FORM;
    $refused = $faults->refusalFor($form);
    $name = trim(view('admin.settings.name', ['settingKey' => $settingKey])->render());
    $unitKey = \Illuminate\Support\Str::afterLast($settingKey, '.');
    $unit = match (true) {
        $type !== SettingType::Integer => null,
        str_ends_with($unitKey, 'Seconds') => 'In seconds.',
        str_ends_with($unitKey, 'Minutes') => 'In minutes.',
        str_ends_with($unitKey, 'Hours') => 'In hours.',
        str_ends_with($unitKey, 'Days') => 'In days.',
        str_ends_with($unitKey, 'Bytes') => 'In bytes: 1024 is 1 KB, 1048576 is 1 MB.',
        str_ends_with($unitKey, 'PerMinute') => 'How many a minute.',
        str_ends_with($unitKey, 'PerHour') => 'How many an hour.',
        str_ends_with($unitKey, 'PerDay') => 'How many a day.',
        default => null,
    };
    $valueError = $refused?->fields['value'] ?? null;
    $valueNow = $setting->secret ? '' : old('value', $current);
    $valueFill = $setting->secret ? 'new-password' : 'off';
    $secretMask = $setting->secret ? SavedSecret::placeholder($setting->hasValue) : null;
    $placeholder = match (true) {
        $setting->secret => $secretMask,
        is_string($setting->default) && $setting->default !== '', is_int($setting->default), is_float($setting->default) => (string) $setting->default,
        default => null,
    };
    $hint = SettingWords::hint($settingKey);
@endphp
<x-layouts.admin :title="$name">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
        @if ($rowsShape !== null && $rowsShape->columns === null)
            <script src="/assets/orderRows.js?v={{ (int) filemtime(public_path('assets/orderRows.js')) }}" defer></script>
        @endif
        @if ($wholeValue && ! $setting->secret && $type === SettingType::Text && SettingWords::markdown($settingKey))
            @include('admin.documents.editorAssets')
        @endif
    </x-slot:scripts>
    <x-record-head :title="$name" :steps="$steps" part="settingHead" :form="ShowSetting::FORM_ID" :save-why-off="$saveWhyOff"
                   :discard="route('admin.settings.show', ['settingKey' => $settingKey, ...$kept])" :redraw="ShowSetting::DETAILS" :changed="$faults->form === $form">
        <x-slot:actions>
            <x-dropdown.item :href="route('admin.audit', ['settingKey' => $settingKey])" testid="settingHistory">History</x-dropdown.item>
            @if ($wholeValue && ! $setting->secret && $type === SettingType::Text)
                <x-permitted-action item operation="setSetting" label="Make secret" testid="secretConfirm">
                    <x-confirm-action item id="secretConfirm" testid="secretConfirm" label="Make secret" :title="'Make '.$name.' a secret?'" confirm="Make secret" tone="primary" keep-label="Go back"
                                      :action="route('admin.settings.secret', ['settingKey' => $settingKey, ...$kept])" :target="\App\Http\Controllers\Admin\Settings\ShowSetting::DETAILS"
                                      :etag="RecordTags::forForm(request(), null, $setting->etag)">
                        <x-slot:fields>@isset($kept[ListUrl::FIELD])<input type="hidden" name="{{ ListUrl::FIELD }}" value="{{ $kept[ListUrl::FIELD] }}">@endisset</x-slot:fields>
                        <x-field id="secretValue" field="value" label="Value" :type="SettingWords::severalLines($settingKey) ? 'textarea' : 'text'" :value="$current" autocomplete="off" spellcheck="false" />
                        <p>The value above is saved and never shown again, here or anywhere else. You may be asked to confirm it is you.</p>
                        <p class="mb-0">You can't undo this. Every later value is hidden too, until the setting is reset to its default.</p>
                    </x-confirm-action>
                </x-permitted-action>
            @endif
            @if ($setting->hasValue && ! $setting->keyed)
                <x-permitted-action item operation="clearSetting" label="Reset to default" testid="unsetConfirm">
                    <x-confirm-action item id="unset" testid="unsetConfirm" label="Reset to default" :title="'Reset '.$name.' to its default?'" confirm="Reset to default" method="delete"
                                      :action="route('admin.settings.clear', ['settingKey' => $settingKey, ...$kept])" :target="\App\Http\Controllers\Admin\Settings\ShowSetting::DETAILS"
                                      :etag="RecordTags::forForm(request(), null, $setting->etag)">
                        <x-slot:fields>@isset($kept[ListUrl::FIELD])<input type="hidden" name="{{ ListUrl::FIELD }}" value="{{ $kept[ListUrl::FIELD] }}">@endisset</x-slot:fields>
                        <dl class="row" data-testid="unsetValues">
                            <dt class="col-sm-4">Now</dt>
                            <dd class="col-sm-8">@include('admin.settings.value', ['setting' => $setting])</dd>
                            <dt class="col-sm-4">The default</dt>
                            <dd class="col-sm-8">@include('admin.settings.default', ['setting' => $setting])</dd>
                        </dl>
                        <p class="mb-0">The current value is removed and the setting uses its default.{{ $setting->secret ? ' After that it stays hidden only if this setting is always hidden.' : '' }} You may be asked to confirm it is you.</p>
                    </x-confirm-action>
                </x-permitted-action>
            @endif
        </x-slot:actions>
    </x-record-head>
    <div class="mh-record">
        <div id="settingValue" data-mh-part>
            <form id="{{ ShowSetting::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.settings.change', ['settingKey' => $settingKey, ...$kept]) }}"
                  data-mh-target="{{ \App\Http\Controllers\Admin\Settings\ShowSetting::DETAILS }}" data-testid="settingForm" novalidate>
                @csrf
                @method('PATCH')
                <x-record-tag :etag="$etag" />
                @isset($kept[ListUrl::FIELD])
                    <input type="hidden" name="{{ ListUrl::FIELD }}" value="{{ $kept[ListUrl::FIELD] }}">
                @endisset
                @if ($refused !== null)
                    <div class="mh-record__refusal" data-testid="settingRefused"><x-refusal :refusal="$refused" /></div>
                @endif
                @if ($othersSaved)
                    <x-alert tone="info" data-testid="othersSaved">{{ $othersSaved }}</x-alert>
                @endif
                <x-record-section id="settingSection" title="Value" card testid="sectionSetting">
                    @if ($hint !== null)
                        <p class="text-secondary" data-testid="settingHint">{{ $hint }}</p>
                    @endif
                    @if ($transport !== null)
                        <p class="text-secondary" data-testid="settingTransport">{{ $transport }}</p>
                    @endif
                    <dl class="row" data-testid="settingNow">
                        <dt class="col-sm-4">Now</dt>
                        <dd class="col-sm-8">@include('admin.settings.value', ['setting' => $setting, 'shownAs' => $shownAs])</dd>
                        <dt class="col-sm-4">The default</dt>
                        <dd class="col-sm-8" data-testid="settingDefault">@include('admin.settings.default', ['setting' => $setting])</dd>
                        <dt class="col-sm-4">Changed</dt>
                        <dd class="col-sm-8 mb-0" data-testid="settingInUse">{{ $setting->hasValue ? 'Yes, changed from the default' : 'No, the default is used' }}</dd>
                    </dl>
                    @if ($wholeValue)
                        <fieldset @disabled(! $setOpen) class="mb-3" data-testid="settingSet">
                            @if (! $setOpen)
                                <div class="form-hint mb-3" id="setNoPermission" data-testid="setNoPermission">{{ NoPermission::WORDS }}</div>
                            @endif
                            <input type="hidden" name="type" value="{{ $type->value }}">
                            @if ($itemsShape !== null)
                                <input type="hidden" name="{{ ChangeSetting::ITEM_TYPE }}" value="{{ $itemsShape->type->value }}">
                            @endif
                            @if ($setting->secret)
                                <input type="hidden" name="wasSecret" value="1">
                            @else
                                <input type="hidden" name="{{ ChangeSetting::DRAWN_VALUE }}" value="{{ $current }}">
                            @endif
                            @if ($type === SettingType::Boolean)
                                <div class="mb-3">
                                    <x-choices name="value" id="value" label="New value" :choices="['true' => 'On', 'false' => 'Off']" :value="old('value', $current) === 'true' ? 'true' : 'false'" />
                                    @if ($valueError !== null)
                                        <div class="invalid-feedback d-block" id="valueError">{{ $valueError }}</div>
                                    @endif
                                </div>
                            @elseif ($rowsShape !== null)
                                @php
                                    $rowsTyped = $faults->form === $form ? old(\App\Support\Admin\SettingRows::FIELD) : null;
                                    $rowsDrawn = is_array($rowsTyped) ? $rowsShape->rowsSent($rowsTyped) : $rowsShape->rowsOf($setting->value);
                                @endphp
                                <div class="mb-3" data-testid="settingRows">
                                    <p class="form-label mb-1">The whole value</p>
                                    @if ($valueError !== null)
                                        <div class="invalid-feedback d-block mb-2" id="valueError" data-testid="settingRowsRefused">{{ $valueError }}</div>
                                    @endif
                                    @if ($rowsShape->columns === null)
                                        <x-repeater :name="\App\Support\Admin\SettingRows::FIELD" :thing="$rowsShape->thing" :rows="$rowsDrawn" :blank="$rowsShape->blank()" row="admin.settings.row"
                                                    :with="['shape' => $rowsShape]" testid="settingRow" :most="$rowsShape->most" :most-words="$rowsShape->mostWords" ordered
                                                    :disabled="$setOpen ? null : 'setNoPermission'" />
                                    @else
                                        <x-repeater :name="\App\Support\Admin\SettingRows::FIELD" :thing="$rowsShape->thing" :rows="$rowsDrawn" :blank="$rowsShape->blank()" row="admin.settings.tableRow"
                                                    :with="['shape' => $rowsShape]" testid="settingRow" :most="$rowsShape->most" :most-words="$rowsShape->mostWords" :columns="$rowsShape->columns"
                                                    :disabled="$setOpen ? null : 'setNoPermission'" />
                                    @endif
                                    <div class="form-hint">Save replaces the whole value with these rows, in this order. A row left empty is left out.</div>
                                </div>
                            @elseif ($itemsShape !== null)
                                @php
                                    $itemsTyped = $faults->form === $form ? old(\App\Support\Admin\SettingItems::FIELD) : null;
                                    $itemsDrawn = is_array($itemsTyped) ? $itemsShape->rowsSent($itemsTyped) : $itemsShape->rowsOf($setting->value);
                                @endphp
                                <div class="mb-3" data-testid="settingItems">
                                    <p class="form-label mb-1">The whole value</p>
                                    @if ($valueError !== null)
                                        <div class="invalid-feedback d-block mb-2" id="valueError" data-testid="settingItemsRefused">{{ $valueError }}</div>
                                    @endif
                                    <x-repeater :name="\App\Support\Admin\SettingItems::FIELD" thing="value" :rows="$itemsDrawn" :blank="$itemsShape->blank()" row="admin.settings.itemRow"
                                                :with="['items' => $itemsShape]" testid="settingItem" :columns="['Value' => 'text']"
                                                :disabled="$setOpen ? null : 'setNoPermission'" />
                                    <div class="form-hint">Save replaces the whole value with these values, in this order. A row left empty is left out.</div>
                                </div>
                            @elseif ($type === SettingType::Structured)
                                <x-field id="value" field="value" label="The whole value" type="textarea" rows="8" :value="$valueNow" :error="$valueError" :required="! $setting->secret" :placeholder="$secretMask"
                                         hint='Write the whole value in JSON, such as {"name": "value"} or ["one", "two"]. It replaces the current value.' class="font-monospace" spellcheck="false" :autocomplete="$valueFill" />
                            @elseif ($type === SettingType::Text && ! $setting->secret && ($pluginChoices ?? $destinationChoices) !== null)
                                <x-field id="value" field="value" :label="$pluginChoices !== null ? 'Plugin' : 'Destination'" type="select" width="long" :options="$pluginChoices ?? $destinationChoices"
                                         :value="$valueNow" :error="$valueError" testid="settingChoice" />
                            @elseif ($type === SettingType::Text && ! $setting->secret && SettingWords::markdown($settingKey))
                                <x-field id="value" field="value" label="New value" type="textarea" rows="8" :value="$valueNow" :error="$valueError" required
                                         hint="Headings, lists, emphasis and links are drawn as written in the editor." data-mh-document-editor data-mh-document-files="[]" testid="settingMarkdown" />
                            @elseif ($type === SettingType::Text && SettingWords::severalLines($settingKey))
                                <x-field id="value" field="value" label="New value" type="textarea" rows="6" :value="$valueNow" :error="$valueError" :required="! $setting->secret" :placeholder="$secretMask"
                                         hint="Plain text. Each line you write is shown as its own line." :autocomplete="$valueFill" />
                            @else
                                <x-field id="value" field="value" label="New value" :type="$type === SettingType::Integer ? 'number' : 'text'" :width="$type === SettingType::Integer ? 'short' : 'full'" :value="$valueNow" :error="$valueError" :required="! $setting->secret"
                                         :hint="$unit" :step="$type === SettingType::Integer ? '1' : null" :autocomplete="$valueFill" :placeholder="$placeholder" spellcheck="false" />
                            @endif
                            @if ($setting->secret)
                                <p class="form-hint" data-testid="secretHint">{{ SavedSecret::hint($setting->hasValue) }}</p>
                                @if ($setting->hasValue && $type === SettingType::Text)
                                    <x-field id="clear" field="clear" label="Clear the value and save it as empty" type="checkbox" />
                                @endif
                            @endif
                        </fieldset>
                    @endif
                    @if ($setting->keyed)
                        <p class="form-hint" data-testid="keyedHint">This setting is changed one entry at a time. It cannot be replaced or reset as a whole. To remove an entry, set it to null.</p>
                    @endif
                    @if ($entries)
                        <fieldset @disabled(! $patchOpen) class="mb-3" data-testid="settingPatch">
                            @if (! $patchOpen)
                                <div class="form-hint mb-3" data-testid="patchNoPermission">{{ NoPermission::WORDS }}</div>
                            @endif
                            <x-field id="patch" field="patch" label="Entries to change" type="textarea" rows="6" :value="old('patch', '')" :error="$refused?->fields['patch'] ?? null"
                                     hint='Write only the entries to change, in JSON, such as {"name": "value"}. An entry set to null is removed. The rest stays as it is. Saved after the whole value.' class="font-monospace" spellcheck="false" />
                        </fieldset>
                    @endif
                    <p class="form-hint" data-testid="settingReauthentication">You may be asked to confirm it is you.</p>
                    <dl class="row mb-0" data-testid="settingFacts">
                        <dt class="col-sm-4">Last updated</dt>
                        <dd class="col-sm-8"><x-moment :at="$setting->updatedAt" /></dd>
                        <dt class="col-sm-4">Type of value</dt>
                        <dd class="col-sm-8" data-testid="settingType">{{ match ($type) { SettingType::Text => 'Text', SettingType::Integer => 'A whole number', SettingType::Boolean => 'On or off', SettingType::Structured => 'A list, or a set of named values' } }}</dd>
                        <dt class="col-sm-4">Key</dt>
                        <dd class="col-sm-8 mb-0"><code data-testid="settingKey">{{ $settingKey }}</code></dd>
                    </dl>
                </x-record-section>
            </form>
        </div>
    </div>
</x-layouts.admin>
