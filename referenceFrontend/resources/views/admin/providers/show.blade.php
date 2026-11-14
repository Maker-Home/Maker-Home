{{--
    One provider (App\Http\Controllers\Admin\Providers\ShowProvider): what its manifest declares, its
    settings, its state, its self-test and its recent faults. A secret setting is never drawn back: the
    API sends none, and its field is always empty.
--}}
@php
    use App\ApiClient\ProviderSettingType;
    use App\ApiClient\ProviderState;
    use App\Http\Controllers\Admin\Providers\ChangeProviderSettings;
    use App\Support\Admin\IntegrationWords;
@endphp
<x-layouts.admin :title="$provider->name">
    <div class="page-header d-print-none">
        <div class="row align-items-center g-2">
            <div class="col">
                <div class="page-pretitle"><a href="{{ route('admin.providers') }}">Providers</a></div>
                <h1 class="page-title">{{ $provider->name }}</h1>
            </div>
            <div class="col-auto">
                <span class="badge {{ IntegrationWords::providerStateBadge($provider->state) }}" data-testid="providerState">{{ IntegrationWords::providerState($provider->state) }}</span>
            </div>
        </div>
    </div>

    <x-admin.feedback :refusal="$refusal" :notice="$notice" />

    <div class="row row-cards">
        <div class="col-12 col-lg-6">
            <section class="card" aria-labelledby="manifestTitle">
                <div class="card-header"><h2 class="card-title" id="manifestTitle">What it is</h2></div>
                <div class="card-body">
                    <dl class="row mb-0" data-testid="manifest">
                        <dt class="col-sm-5">Capability</dt>
                        <dd class="col-sm-7">{{ IntegrationWords::capability($provider->capability) }}</dd>
                        <dt class="col-sm-5">Interface version</dt>
                        <dd class="col-sm-7">{{ $provider->interfaceVersion }}</dd>
                        <dt class="col-sm-5">Abilities</dt>
                        <dd class="col-sm-7">{{ $provider->abilities === [] ? 'None declared' : implode(', ', $provider->abilities) }}</dd>
                        <dt class="col-sm-5">Least authority its key needs</dt>
                        <dd class="col-sm-7" data-testid="leastAuthority">{{ $provider->leastAuthority ?? 'Not stated' }}</dd>
                        <dt class="col-sm-5">Address its outside system calls</dt>
                        <dd class="col-sm-7">{{ $provider->incomingWebhookAddress ?? 'It receives no calls' }}</dd>
                        <dt class="col-sm-5">Hooks it listens to</dt>
                        <dd class="col-sm-7">{{ $provider->listensTo === [] ? 'None' : implode(', ', array_map(static fn (\App\ApiClient\HookName|string $hook): string => is_string($hook) ? $hook : $hook->value, $provider->listensTo)) }}</dd>
                    </dl>
                </div>
            </section>
        </div>

        <div class="col-12 col-lg-6">
            <section class="card" aria-labelledby="settingsTitle">
                <div class="card-header"><h2 class="card-title" id="settingsTitle">Settings</h2></div>
                <div class="card-body">
                    @if ($provider->settings === [])
                        <p class="mb-0">Its manifest declares no settings.</p>
                    @elseif ($mayChangeSettings)
                        <form method="post" action="{{ route('admin.providers.settings', ['providerId' => $provider->id]) }}" data-testid="settingsForm" novalidate>
                            @csrf
                            @method('PUT')
                            @foreach ($provider->settings as $setting)
                                @php
                                    $fieldId = 'setting'.$loop->index;
                                    $fieldName = 'settings.'.$setting->key;
                                    $atFault = $refusal !== null && $refusal->concerns($fieldName);
                                @endphp
                                <div class="mb-3">
                                    <label class="form-label" for="{{ $fieldId }}">{{ $setting->key }}</label>
                                    @if ($setting->secret)
                                        <input type="password" @class(['form-control', 'is-invalid' => $atFault]) id="{{ $fieldId }}" name="settings[{{ $setting->key }}]" value="" autocomplete="off" aria-describedby="{{ $fieldId }}Hint{{ $atFault ? ' '.$fieldId.'Error' : '' }}" @if ($atFault) aria-invalid="true" @endif>
                                        <div class="form-hint" id="{{ $fieldId }}Hint">{{ $setting->description }} {{ $setting->isSet ? 'A secret, set. It is never shown again: type a new one only to replace it.' : 'A secret, not set yet. It is never shown again once saved.' }}</div>
                                    @elseif ($setting->type === ProviderSettingType::Boolean)
                                        <select @class(['form-select', 'is-invalid' => $atFault]) id="{{ $fieldId }}" name="settings[{{ $setting->key }}]" aria-describedby="{{ $fieldId }}Hint{{ $atFault ? ' '.$fieldId.'Error' : '' }}" @if ($atFault) aria-invalid="true" @endif>
                                            <option value="" @selected(old($fieldName, ChangeProviderSettings::shown($setting->value)) === '')>Not set</option>
                                            <option value="1" @selected(old($fieldName, ChangeProviderSettings::shown($setting->value)) === '1')>Yes</option>
                                            <option value="0" @selected(old($fieldName, ChangeProviderSettings::shown($setting->value)) === '0')>No</option>
                                        </select>
                                        <div class="form-hint" id="{{ $fieldId }}Hint">{{ $setting->description }}</div>
                                    @else
                                        @php
                                            $inputType = match ($setting->type) {
                                                ProviderSettingType::Integer, ProviderSettingType::Number => 'number',
                                                ProviderSettingType::Address => 'url',
                                                default => 'text',
                                            };
                                        @endphp
                                        <input type="{{ $inputType }}" @if ($setting->type === ProviderSettingType::Integer) step="1" @elseif ($setting->type === ProviderSettingType::Number) step="any" @endif @class(['form-control', 'is-invalid' => $atFault]) id="{{ $fieldId }}" name="settings[{{ $setting->key }}]" value="{{ old($fieldName, ChangeProviderSettings::shown($setting->value)) }}" autocomplete="off" aria-describedby="{{ $fieldId }}Hint{{ $atFault ? ' '.$fieldId.'Error' : '' }}" @if ($atFault) aria-invalid="true" @endif>
                                        <div class="form-hint" id="{{ $fieldId }}Hint">{{ $setting->description }} {{ $setting->isSet ? 'Set.' : 'Not set yet.' }}</div>
                                    @endif
                                    @if ($atFault)
                                        <div class="invalid-feedback" id="{{ $fieldId }}Error">{{ $refusal->fields[$fieldName] }}</div>
                                    @endif
                                </div>
                            @endforeach
                            <p class="text-secondary">Saving asks you to prove it is you again.</p>
                            <button type="submit" class="btn btn-primary">Save the settings</button>
                        </form>
                    @else
                        <ul class="list-unstyled mb-0" data-testid="settingsList">
                            @foreach ($provider->settings as $setting)
                                <li><strong>{{ $setting->key }}</strong>: {{ $setting->secret ? ($setting->isSet ? 'a secret, set' : 'a secret, not set') : ($setting->isSet ? ChangeProviderSettings::shown($setting->value) : 'not set') }}</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </section>
        </div>

        @if ($mayManage)
            <div class="col-12">
                <section class="card" aria-labelledby="actionsTitle">
                    <div class="card-header"><h2 class="card-title" id="actionsTitle">State and self-test</h2></div>
                    <div class="card-body">
                        <div class="btn-list">
                            <button type="button" class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#stateModal">Change the state</button>
                            <form method="post" action="{{ route('admin.providers.test', ['providerId' => $provider->id]) }}" data-testid="testForm">
                                @csrf
                                <input type="hidden" name="idempotencyKey" value="{{ $testKey }}">
                                <button type="submit" class="btn btn-outline-secondary">Run its self-test</button>
                            </form>
                        </div>
                    </div>
                </section>
            </div>
        @endif

        <div class="col-12">
            <section class="card" aria-labelledby="faultsTitle">
                <div class="card-header"><h2 class="card-title" id="faultsTitle">Recent faults</h2></div>
                @if ($faultsRefusal !== null)
                    <div class="card-body"><x-refusal :refusal="$faultsRefusal" /></div>
                @elseif ($faults === [])
                    <div class="card-body"><p class="mb-0" data-testid="noFaults">No recent fault.</p></div>
                @else
                    <div class="table-responsive" tabindex="0" role="region" aria-label="The faults, which scroll sideways on a narrow screen">
                        <table class="table card-table table-vcenter" data-testid="faults">
                            <thead>
                                <tr>
                                    <th scope="col">When</th>
                                    <th scope="col">What happened</th>
                                    <th scope="col">Summary</th>
                                    <th scope="col">Request id</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($faults as $fault)
                                    <tr>
                                        <td><x-admin.moment :at="$fault->at" /></td>
                                        <td>{{ IntegrationWords::faultKind($fault->kind) }}</td>
                                        <td>{{ $fault->summary }}</td>
                                        <td><code>{{ $fault->requestId ?? 'None' }}</code></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="card-footer">
                        <x-admin.pager :first="$firstFaults" :next="$nextFaults" label="Pages of the faults" />
                    </div>
                @endif
            </section>
        </div>
    </div>

    @if ($mayManage)
        <div class="modal modal-blur fade" id="stateModal" tabindex="-1" aria-labelledby="stateModalTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered" role="document">
                <form class="modal-content" method="post" action="{{ route('admin.providers.state', ['providerId' => $provider->id]) }}" data-testid="stateForm">
                    @csrf
                    @method('PUT')
                    <div class="modal-header">
                        <h2 class="modal-title h3" id="stateModalTitle">Change the state of {{ $provider->name }}</h2>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <fieldset>
                            <legend class="form-label">The state it is put in</legend>
                            @foreach (ProviderState::cases() as $case)
                                <label class="form-check">
                                    <input class="form-check-input" type="radio" name="state" value="{{ $case->value }}" @checked($provider->state === $case)>
                                    <span class="form-check-label">{{ IntegrationWords::providerState($case) }}: {{ IntegrationWords::providerStateMeaning($case) }}</span>
                                </label>
                            @endforeach
                        </fieldset>
                        <p class="text-secondary mb-0">Changing it asks you to prove it is you again.</p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Keep it as it is</button>
                        <button type="submit" class="btn btn-primary">Change the state</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</x-layouts.admin>
