{{--
    One system setting (App\Http\Controllers\Admin\Settings\ShowSetting), its declared default beside its
    value, the way to its entries in the audit trail, and the forms that change it, each field shaped by the
    setting's declared type: the value replaced (a structured one as JSON), an object also changed part by
    part, keeping it a secret and putting it back to its default (the confirm shows both values) each behind
    a confirm. A secret's field left empty keeps its value, and clearing a secret text is its own tick. A
    setting kept by key is changed only part by part, whatever its value holds, a secret one included: it
    is offered no whole value, no secret and no return to its default, each of which the API refuses. The
    API asks for a fresh proof when a form is sent, and the person comes back here once it is given. A
    field the API finds at fault is marked.
--}}
@php
    use App\ApiClient\SettingType;
@endphp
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
                            <dt class="col-sm-4">Its default</dt>
                            <dd class="col-sm-8" data-testid="settingDefault">@include('admin.settings.default', ['setting' => $setting])</dd>
                            <dt class="col-sm-4">Set</dt>
                            <dd class="col-sm-8">{{ $setting->isSet ? 'Yes' : 'No, the declared default is used' }}</dd>
                            <dt class="col-sm-4">Secret</dt>
                            <dd class="col-sm-8">{{ $setting->secret ? 'Yes, stored encrypted and never shown' : 'No' }}</dd>
                            <dt class="col-sm-4">Type</dt>
                            <dd class="col-sm-8" data-testid="settingType">{{ match ($type) { SettingType::Text => 'Text', SettingType::Integer => 'A whole number', SettingType::Boolean => 'True or false', SettingType::Structured => 'Structured: an object or a list' } }}</dd>
                            <dt class="col-sm-4">Last changed</dt>
                            <dd class="col-sm-8"><x-moment :at="$setting->updatedAt" /></dd>
                            <dt class="col-sm-4">History</dt>
                            <dd class="col-sm-8 mb-0"><a href="{{ route('admin.audit', ['settingKey' => $settingKey]) }}" data-testid="settingHistory">Every change in the audit trail</a></dd>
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
                        @if (! $setting->keyed)
                            <form method="post" action="{{ route('admin.settings.set', ['settingKey' => $settingKey]) }}" id="settingSet" data-testid="settingSet" novalidate>
                                @csrf
                                <input type="hidden" name="type" value="{{ $type->value }}">
                                @if ($setting->secret)
                                    <input type="hidden" name="wasSecret" value="1">
                                @endif
                                <div class="mb-3">
                                    <label class="form-label required" for="value">{{ $type === SettingType::Structured ? 'The whole value' : 'New value' }}</label>
                                    @if ($type === SettingType::Boolean)
                                        <select @class(['form-select', 'is-invalid' => $refusal?->concerns('value')]) id="value" name="value" @if ($refusal?->concerns('value')) aria-describedby="valueError" aria-invalid="true" @endif>
                                            <option value="true" @selected(old('value', $current) === 'true')>true</option>
                                            <option value="false" @selected(old('value', $current) !== 'true')>false</option>
                                        </select>
                                    @elseif ($type === SettingType::Structured)
                                        <textarea @class(['form-control', 'font-monospace', 'is-invalid' => $refusal?->concerns('value')]) id="value" name="value" rows="8" spellcheck="false" autocomplete="{{ $setting->secret ? 'new-password' : 'off' }}" aria-describedby="valueHelp{{ $refusal?->concerns('value') ? ' valueError' : '' }}">{{ $setting->secret ? '' : old('value', $current) }}</textarea>
                                        <div class="form-hint" id="valueHelp">The whole value as JSON: an object, such as {"name": "value"}, or a list, such as ["one", "two"]. It replaces what is there.</div>
                                    @else
                                        <input @class(['form-control', 'is-invalid' => $refusal?->concerns('value')])
                                               type="{{ $type === SettingType::Integer ? 'number' : 'text' }}"
                                               @if ($type === SettingType::Integer) step="1" @endif
                                               id="value" name="value" autocomplete="{{ $setting->secret ? 'new-password' : 'off' }}" spellcheck="false"
                                               value="{{ $setting->secret ? '' : old('value', $current) }}"
                                               @if ($refusal?->concerns('value')) aria-describedby="valueError" aria-invalid="true" @endif>
                                    @endif
                                    @if ($refusal?->concerns('value'))
                                        <div class="invalid-feedback" id="valueError">{{ $refusal->fields['value'] }}</div>
                                    @endif
                                </div>
                                @if ($setting->secret)
                                    <p class="form-hint" data-testid="secretHint">This setting is a secret: what is typed is stored encrypted, and stays a secret. Left empty, it keeps the value it has. Putting it back to its default removes the value.</p>
                                    @if ($setting->isSet && $type === SettingType::Text)
                                        <label class="form-check mb-3">
                                            <input class="form-check-input" type="checkbox" name="clear" value="1">
                                            <span class="form-check-label">Clear it: store empty text in its place, whatever the field holds</span>
                                        </label>
                                    @endif
                                @endif
                                <div class="btn-list">
                                    <button type="submit" class="btn btn-primary">Save the value</button>
                                    @if (! $setting->secret)
                                        <button type="button" class="btn btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#secretModal">Save it as a secret</button>
                                    @endif
                                </div>
                            </form>
                        @endif
                        @if ($setting->keyed)
                            <p class="form-hint" data-testid="keyedHint">This setting is changed one entry at a time, so that no change made meanwhile is taken back: it is never replaced or put back to its default whole. To empty it, set each entry to null.</p>
                        @endif
                        @if ($setting->keyed || ($type === SettingType::Structured && $setting->value instanceof \stdClass))
                            <form method="post" action="{{ route('admin.settings.patch', ['settingKey' => $settingKey]) }}" class="mt-4" data-testid="settingPatch" novalidate>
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
                        @endif
                        @if ($setting->isSet && ! $setting->keyed)
                            <div class="mt-4">
                                <button type="button" class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#unsetModal">Put it back to its default</button>
                            </div>
                        @endif
                        <p class="form-hint mt-3 mb-0">Changing a setting asks you to prove who you are again, on the sign-in page.</p>
                    </div>
                </section>
            </div>
        </div>

        @if (! $setting->secret && ! $setting->keyed)
            <div class="modal modal-blur fade" id="secretModal" tabindex="-1" aria-labelledby="secretModalTitle" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered" role="document">
                    <div class="modal-content" data-testid="secretConfirm">
                        <div class="modal-header">
                            <h2 class="modal-title h3" id="secretModalTitle">Keep {{ $settingKey }} a secret?</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <p>The value typed is stored encrypted and is never shown again, here or anywhere else.</p>
                            <p class="mb-0">It stays a secret on every later change. Only putting the setting back to its default makes it plain again.</p>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Go back</button>
                            <button type="submit" class="btn btn-primary" form="settingSet" name="secret" value="1">Save it as a secret</button>
                        </div>
                    </div>
                </div>
            </div>
        @endif
        @if ($setting->isSet && ! $setting->keyed)
            <div class="modal modal-blur fade" id="unsetModal" tabindex="-1" aria-labelledby="unsetModalTitle" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered" role="document">
                    <form class="modal-content" method="post" action="{{ route('admin.settings.unset', ['settingKey' => $settingKey]) }}" data-testid="unsetConfirm">
                        @csrf
                        <div class="modal-header">
                            <h2 class="modal-title h3" id="unsetModalTitle">Put {{ $settingKey }} back to its default?</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <p>The value stored now is removed, and the setting reads the default its part declares.</p>
                            <dl class="row" data-testid="unsetValues">
                                <dt class="col-sm-4">Now</dt>
                                <dd class="col-sm-8">@include('admin.settings.value', ['setting' => $setting])</dd>
                                <dt class="col-sm-4">Its default</dt>
                                <dd class="col-sm-8">@include('admin.settings.default', ['setting' => $setting])</dd>
                            </dl>
                            <p class="mb-0">{{ $setting->secret ? 'It is then a secret only if its part declares it one.' : 'Nothing else changes.' }}</p>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Keep the value</button>
                            <button type="submit" class="btn btn-danger">Put it back to its default</button>
                        </div>
                    </form>
                </div>
            </div>
        @endif
    @endif
</x-layouts.admin>
