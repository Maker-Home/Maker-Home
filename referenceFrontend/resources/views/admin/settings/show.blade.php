{{--
    One system setting (App\Http\Controllers\Admin\Settings\ShowSetting) and the form that changes it: a
    structured setting part by part, any other replaced. The API asks for a fresh proof when the form is
    sent, and the person comes back here once it is given. A field the API finds at fault is marked.
--}}
<x-layouts.admin title="Setting {{ $settingKey }}">
    <div class="page-header d-print-none">
        <h1 class="page-title">Setting {{ $settingKey }}</h1>
        <p class="mb-0"><a href="{{ route('admin.settings') }}">Every setting</a></p>
    </div>
    <x-admin-notices :done="$done" />
    @if ($setting === null)
        <x-refusal :refusal="$readRefusal" />
    @else
        <div class="row row-cards">
            <div class="col-12 col-lg-6">
                <section class="card" aria-labelledby="nowTitle" data-testid="settingNow">
                    <div class="card-header"><h2 class="card-title" id="nowTitle">As it is now</h2></div>
                    <div class="card-body">
                        <dl class="row mb-0">
                            <dt class="col-sm-4">Value</dt>
                            <dd class="col-sm-8">@include('admin.settings.value', ['setting' => $setting])</dd>
                            <dt class="col-sm-4">Set</dt>
                            <dd class="col-sm-8">{{ $setting->isSet ? 'Yes' : 'No, the declared default is used' }}</dd>
                            <dt class="col-sm-4">Secret</dt>
                            <dd class="col-sm-8">{{ $setting->secret ? 'Yes, stored encrypted and never shown' : 'No' }}</dd>
                            <dt class="col-sm-4">Changed</dt>
                            <dd class="col-sm-8">{{ $setting->structured ? 'In place, part by part' : 'By replacing the whole value' }}</dd>
                            <dt class="col-sm-4">Last changed</dt>
                            <dd class="col-sm-8 mb-0"><x-moment :at="$setting->updatedAt" :zone="$zone" /></dd>
                        </dl>
                    </div>
                </section>
            </div>
            <div class="col-12 col-lg-6">
                <section class="card" aria-labelledby="changeTitle" data-testid="settingChange">
                    <div class="card-header"><h2 class="card-title" id="changeTitle">Change it</h2></div>
                    <div class="card-body">
                        @if ($refusal !== null)
                            <x-refusal :refusal="$refusal" />
                        @endif
                        @if ($setting->structured)
                            <form method="post" action="{{ route('admin.settings.patch', ['settingKey' => $settingKey]) }}" novalidate>
                                @csrf
                                <div class="mb-3">
                                    <label class="form-label required" for="patch">The parts to change</label>
                                    <textarea @class(['form-control', 'font-monospace', 'is-invalid' => $refusal?->concerns('patch')]) id="patch" name="patch" rows="6" spellcheck="false" required aria-describedby="patchHelp{{ $refusal?->concerns('patch') ? ' patchError' : '' }}">{{ old('patch', '') }}</textarea>
                                    <div class="form-hint" id="patchHelp">A JSON object of the parts to change, such as {"name": "value"}. A part set to null is removed; the rest is left as it is.</div>
                                    @if ($refusal?->concerns('patch'))
                                        <div class="invalid-feedback" id="patchError">{{ $refusal->fields['patch'] }}</div>
                                    @endif
                                </div>
                                <button type="submit" class="btn btn-primary">Change the parts</button>
                            </form>
                        @else
                            <form method="post" action="{{ route('admin.settings.set', ['settingKey' => $settingKey]) }}" novalidate>
                                @csrf
                                <input type="hidden" name="kind" value="{{ $kind }}">
                                @if ($setting->secret)
                                    <input type="hidden" name="wasSecret" value="1">
                                @endif
                                <div class="mb-3">
                                    <label class="form-label required" for="value">New value</label>
                                    @if ($kind === \App\Http\Controllers\Admin\Settings\SetSetting::KIND_BOOLEAN)
                                        <select @class(['form-select', 'is-invalid' => $refusal?->concerns('value')]) id="value" name="value" @if ($refusal?->concerns('value')) aria-describedby="valueError" aria-invalid="true" @endif>
                                            <option value="true" @selected(old('value', $setting->value === true ? 'true' : 'false') === 'true')>true</option>
                                            <option value="false" @selected(old('value', $setting->value === true ? 'true' : 'false') === 'false')>false</option>
                                        </select>
                                    @else
                                        <input @class(['form-control', 'is-invalid' => $refusal?->concerns('value')])
                                               type="{{ in_array($kind, [\App\Http\Controllers\Admin\Settings\SetSetting::KIND_INTEGER, \App\Http\Controllers\Admin\Settings\SetSetting::KIND_NUMBER], true) ? 'number' : 'text' }}"
                                               @if ($kind === \App\Http\Controllers\Admin\Settings\SetSetting::KIND_NUMBER) step="any" @endif
                                               id="value" name="value" autocomplete="off" spellcheck="false"
                                               value="{{ $setting->secret ? '' : old('value', is_string($setting->value) || is_int($setting->value) || is_float($setting->value) ? (string) $setting->value : '') }}"
                                               @if ($refusal?->concerns('value')) aria-describedby="valueError" aria-invalid="true" @endif>
                                    @endif
                                    @if ($refusal?->concerns('value'))
                                        <div class="invalid-feedback" id="valueError">{{ $refusal->fields['value'] }}</div>
                                    @endif
                                </div>
                                @if ($setting->secret)
                                    <p class="form-hint">This setting is a secret: what is typed is stored encrypted, and stays a secret.</p>
                                @else
                                    <label class="form-check mb-3">
                                        <input class="form-check-input" type="checkbox" name="secret" value="1">
                                        <span class="form-check-label">Keep it a secret: stored encrypted, never shown again</span>
                                    </label>
                                @endif
                                <button type="submit" class="btn btn-primary">Save the value</button>
                            </form>
                        @endif
                        <p class="form-hint mt-3 mb-0">Changing a setting asks you to prove who you are again, on the sign-in page.</p>
                    </div>
                </section>
            </div>
        </div>
    @endif
</x-layouts.admin>
