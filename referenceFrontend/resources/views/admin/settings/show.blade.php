{{--
    One system setting (App\Http\Controllers\Admin\Settings\ShowSetting). The page leads with its name in
    words and the line under it where it has one, at a reading width, with History and Reset to default as its actions, then the form that changes it: the value now
    and the default beside the field, the field shaped by the setting's declared type (a whole number with
    its unit, On or Off as two plain choices, a list or a set of named values as JSON, text of several lines
    where App\Support\Admin\SettingWords says the setting holds several), and for text, saving
    it as a hidden value behind an "are you sure". A set of named values can also be changed one entry at a
    time. Under it, closed until opened, Details: when it last changed, and the key, under Technical
    details. A hidden value's field left empty keeps the value, and clearing hidden text is its own tick. A
    setting kept by key is changed only one entry at a time, whatever its value holds, a hidden one
    included: it is offered no whole value, no hiding and no reset, each of which the API refuses. The API
    may ask the person to confirm it is them when a form is sent, and they come back here once they have.
    A field the API finds at fault is marked. Reset to default, Save as a secret and each form's submit are
    drawn disabled with the kit's sentence for a person who may not make its call, and the form that sets
    the value is drawn inside a disabled fieldset where $maySet says they may not set it, the form of
    entries where $mayChange says they may not change it. Each form, the box that saves
    it as a secret and Reset to default act in place: each redraws the head, the card and the details
    (ShowSetting::PARTS). Each carries the setting's version tag as the page read it
    (App\Support\Admin\RecordTags), outside the fieldset, so a form drawn disabled still names it.

    The box that asks before a value is saved hidden is drawn as <x-confirm-action> draws one, by hand,
    because its button sends the value typed into the form around it (`form="settingSet"`), where the
    component would write a form of its own.
--}}
@php
    use App\ApiClient\SettingType;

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
    $valueFault = $refusal?->concerns('value') ?? false;
    $etag = $setting === null ? null : \App\Support\Admin\RecordTags::forForm(request(), null, $setting->etag);
@endphp
<x-layouts.admin :title="$name" width="reading">
    <div id="settingHead" data-mh-part>
        <x-page-header :title="$name" :back="route('admin.settings')" back-label="Settings">
            @if ($setting !== null)
                <x-slot:actions>
                    <a class="btn btn-outline-secondary" href="{{ route('admin.audit', ['settingKey' => $settingKey]) }}" data-testid="settingHistory">History</a>
                    @if ($setting->isSet && ! $setting->keyed)
                        <x-permitted-action operation="clearSetting" label="Reset to default" testid="unsetConfirm">
                            <x-confirm-action id="unset" testid="unsetConfirm" label="Reset to default" :title="'Reset '.$name.' to its default?'"
                                              confirm="Reset to default" :action="route('admin.settings.unset', ['settingKey' => $settingKey])" :target="\App\Http\Controllers\Admin\Settings\ShowSetting::PARTS" :etag="$etag">
                                <dl class="row" data-testid="unsetValues">
                                    <dt class="col-sm-4">Now</dt>
                                    <dd class="col-sm-8">@include('admin.settings.value', ['setting' => $setting])</dd>
                                    <dt class="col-sm-4">The default</dt>
                                    <dd class="col-sm-8">@include('admin.settings.default', ['setting' => $setting])</dd>
                                </dl>
                                <p class="mb-0">The current value is removed and the setting uses its default.{{ $setting->secret ? ' After that it stays hidden only if this setting is always hidden.' : '' }}</p>
                            </x-confirm-action>
                        </x-permitted-action>
                    @endif
                </x-slot:actions>
            @endif
            {{ \App\Support\Admin\SettingWords::hint($settingKey) }}
        </x-page-header>
    </div>
    <x-admin-notices :done="$done" />
    @if ($setting === null)
        <x-refusal :refusal="$readRefusal" />
    @else
        <x-card title="Edit" id="changeTitle" part="settingChange" testid="settingChange">
            <dl class="row" data-testid="settingNow">
                <dt class="col-sm-4">Now</dt>
                <dd class="col-sm-8">@include('admin.settings.value', ['setting' => $setting])</dd>
                <dt class="col-sm-4">The default</dt>
                <dd class="col-sm-8" data-testid="settingDefault">@include('admin.settings.default', ['setting' => $setting])</dd>
                <dt class="col-sm-4">Changed</dt>
                <dd class="col-sm-8 mb-0" data-testid="settingInUse">{{ $setting->isSet ? 'Yes, changed from the default' : 'No, the default is used' }}</dd>
            </dl>
            @if ($refusal !== null)
                <x-refusal :refusal="$refusal" />
            @endif
            @if (! $setting->keyed)
                <form method="post" action="{{ route('admin.settings.set', ['settingKey' => $settingKey]) }}" id="settingSet" data-mh-target="{{ \App\Http\Controllers\Admin\Settings\ShowSetting::PARTS }}" data-testid="settingSet" novalidate>
                    @csrf
                    <x-record-tag :etag="$etag" />
                    <fieldset {{ $maySet ? '' : 'disabled' }}>
                        <input type="hidden" name="type" value="{{ $type->value }}">
                        @if ($setting->secret)
                            <input type="hidden" name="wasSecret" value="1">
                        @endif
                        <div class="mb-3">
                            @if ($type === SettingType::Boolean)
                                <x-choices name="value" id="value" label="New value" :choices="['true' => 'On', 'false' => 'Off']" :value="old('value', $current) === 'true' ? 'true' : 'false'" />
                            @elseif ($type === SettingType::Structured)
                                <label class="form-label required" for="value">The whole value</label>
                                <textarea @class(['form-control', 'font-monospace', 'is-invalid' => $valueFault]) id="value" name="value" rows="8" spellcheck="false" autocomplete="{{ $setting->secret ? 'new-password' : 'off' }}" aria-describedby="valueHelp{{ $valueFault ? ' valueError' : '' }}">{{ $setting->secret ? '' : old('value', $current) }}</textarea>
                                <div class="form-hint" id="valueHelp">Write the whole value in JSON, such as {"name": "value"} or ["one", "two"]. It replaces the current value.</div>
                            @elseif ($type === SettingType::Text && \App\Support\Admin\SettingWords::severalLines($settingKey))
                                <label class="form-label required" for="value">New value</label>
                                <textarea @class(['form-control', 'is-invalid' => $valueFault]) id="value" name="value" rows="6" autocomplete="{{ $setting->secret ? 'new-password' : 'off' }}" aria-describedby="valueHelp{{ $valueFault ? ' valueError' : '' }}" @if ($valueFault) aria-invalid="true" @endif>{{ $setting->secret ? '' : old('value', $current) }}</textarea>
                                <div class="form-hint" id="valueHelp">Plain text. Each line you write is shown as its own line.</div>
                            @else
                                <label class="form-label required" for="value">New value</label>
                                <input @class(['form-control', 'is-invalid' => $valueFault])
                                       type="{{ $type === SettingType::Integer ? 'number' : 'text' }}"
                                       @if ($type === SettingType::Integer) step="1" @endif
                                       id="value" name="value" autocomplete="{{ $setting->secret ? 'new-password' : 'off' }}" spellcheck="false"
                                       value="{{ $setting->secret ? '' : old('value', $current) }}"
                                       @if ($unit !== null || $valueFault) aria-describedby="{{ trim(($unit !== null ? 'valueUnit' : '').($valueFault ? ' valueError' : '')) }}" @endif
                                       @if ($valueFault) aria-invalid="true" @endif>
                                @if ($unit !== null)
                                    <div class="form-hint" id="valueUnit">{{ $unit }}</div>
                                @endif
                            @endif
                            @if ($valueFault)
                                <div class="invalid-feedback d-block" id="valueError">{{ $refusal->fields['value'] }}</div>
                            @endif
                        </div>
                        @if ($setting->secret)
                            <p class="form-hint" data-testid="secretHint">This value is hidden: once saved it is never shown again. Leave the field empty to keep the current value. Resetting to the default removes it.</p>
                            @if ($setting->isSet && $type === SettingType::Text)
                                <label class="form-check mb-3">
                                    <input class="form-check-input" type="checkbox" name="clear" value="1">
                                    <span class="form-check-label">Clear the value and save it as empty</span>
                                </label>
                            @endif
                        @endif
                        <div class="btn-list">
                            <x-permitted-action operation="setSetting" label="Save the value" testid="saveValue">
                                <button type="submit" class="btn btn-primary" data-testid="saveValue">Save the value</button>
                            </x-permitted-action>
                            @if (! $setting->secret && $type === SettingType::Text)
                                <x-permitted-action operation="setSetting" label="Save as a secret" testid="secretConfirm">
                                    <details class="mh-confirm-action" id="secretConfirm" data-mh-confirm-action data-testid="secretConfirm">
                                        <summary class="btn btn-outline-secondary">Save as a secret</summary>
                                        <div class="mh-confirm-action__body" data-mh-confirm-action-body data-mh-modal-title-id="secretConfirmTitle">
                                            <header class="mh-modal__header">
                                                <h2 class="mh-modal__title" id="secretConfirmTitle">Save {{ $name }} as a secret?</h2>
                                            </header>
                                            <div class="mh-modal__fields">
                                                <p>The value you typed is saved and never shown again, here or anywhere else.</p>
                                                <p class="mb-0">Every later value is hidden too. Only resetting the setting to its default makes it visible again.</p>
                                            </div>
                                            <footer class="mh-modal__actions">
                                                <a class="btn btn-link" href="{{ request()->getPathInfo() }}" data-mh-modal-close>Go back</a>
                                                <button type="submit" class="btn btn-primary" form="settingSet" name="secret" value="1">Save as a secret</button>
                                            </footer>
                                        </div>
                                    </details>
                                </x-permitted-action>
                            @endif
                        </div>
                    </fieldset>
                </form>
            @endif
            @if ($setting->keyed)
                <p class="form-hint" data-testid="keyedHint">This setting is changed one entry at a time. It cannot be replaced or reset as a whole. To remove an entry, set it to null.</p>
            @endif
            @if ($setting->keyed || ($type === SettingType::Structured && $setting->value instanceof \stdClass))
                <form method="post" action="{{ route('admin.settings.patch', ['settingKey' => $settingKey]) }}" @class(['mt-4' => ! $setting->keyed]) data-mh-target="{{ \App\Http\Controllers\Admin\Settings\ShowSetting::PARTS }}" data-testid="settingPatch" novalidate>
                    @csrf
                    <x-record-tag :etag="$etag" />
                    <fieldset {{ $mayChange ? '' : 'disabled' }}>
                        <div class="mb-3">
                            <label class="form-label required" for="patch">Entries to change</label>
                            <textarea @class(['form-control', 'font-monospace', 'is-invalid' => $refusal?->concerns('patch')]) id="patch" name="patch" rows="6" spellcheck="false" required aria-describedby="patchHelp{{ $refusal?->concerns('patch') ? ' patchError' : '' }}">{{ old('patch', '') }}</textarea>
                            <div class="form-hint" id="patchHelp">Write only the entries to change, in JSON, such as {"name": "value"}. An entry set to null is removed. The rest stays as it is.</div>
                            @if ($refusal?->concerns('patch'))
                                <div class="invalid-feedback" id="patchError">{{ $refusal->fields['patch'] }}</div>
                            @endif
                        </div>
                        <x-permitted-action operation="changeSetting" label="Save these entries" testid="saveEntries">
                            <button type="submit" class="btn btn-primary" data-testid="saveEntries">Save these entries</button>
                        </x-permitted-action>
                    </fieldset>
                </form>
            @endif
            <p class="form-hint mt-3 mb-0">You may be asked to confirm it is you.</p>
        </x-card>
        <details class="card mt-3" id="settingDetails" data-mh-part data-testid="settingDetails">
            <summary class="card-header">Details</summary>
            <div class="card-body">
                <dl class="row mb-0">
                    <dt class="col-sm-4">Last updated</dt>
                    <dd class="col-sm-8"><x-moment :at="$setting->updatedAt" /></dd>
                    <dt class="col-sm-4">Type of value</dt>
                    <dd class="col-sm-8" data-testid="settingType">{{ match ($type) { SettingType::Text => 'Text', SettingType::Integer => 'A whole number', SettingType::Boolean => 'On or off', SettingType::Structured => 'A list, or a set of named values' } }}</dd>
                    <dt class="col-sm-4">Technical details</dt>
                    <dd class="col-sm-8 mb-0">Key: <code>{{ $settingKey }}</code></dd>
                </dl>
            </div>
        </details>
    @endif
</x-layouts.admin>
