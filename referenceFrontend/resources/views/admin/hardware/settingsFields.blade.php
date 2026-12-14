{{--
    The fields of the card Settings (App\Support\Admin\HardwareSettingFields), on a piece's page
    (admin.hardware.show) and, for each type that states settings, on the new hardware's page
    (admin.hardware.new): each setting of $settings, drawn with $settingValues, or what was sent where $typed,
    and the server's refusal of its field from $refused. A setting used only with some choices of another
    stands in a fieldset (<x-fits>), drawn disabled while that other holds another choice, with words in its
    hint that say when it is used; disabled, it is not sent, and the server takes it as left out. A hardware
    setting chooses among $hardwareChoices, a secret says whether one is set ($secretsSet, by name) and is
    never drawn back. The group is drawn disabled with the kit's sentence where $settingsOpen is false, on a
    piece that is not $retired. $idPrefix starts each field's id and test id.
--}}
@use('App\Support\Admin\HardwareSettingFields')
@use('App\Support\Admin\HardwareWords')
@use('App\Support\Kit\NoPermission')
<fieldset @disabled(! $settingsOpen) data-testid="hardwareSettingsGroup">
    @php($nowValues = $typed ? array_map(static fn (string $name): string => (string) old(HardwareSettingFields::FIELD.'.'.$name, ''), array_combine(array_keys($settingValues), array_keys($settingValues))) : $settingValues)
    @foreach ($settings as $setting)
        @php($field = HardwareSettingFields::FIELD.'.'.$setting['name'])
        @php($shown = $typed ? (string) old($field, '') : $settingValues[$setting['name']])
        @php($hint = trim($setting['description'].($setting['type'] === 'integer' && $setting['ranges'] !== [] ? ' '.HardwareSettingFields::rangesInWords($setting['ranges']).'.' : '').($setting['nullable'] ? ' Leave it empty for none.' : '').' '.HardwareSettingFields::usedWhenWords($setting, $settings)))
        @php($usedWhen = $setting['usedWhen'] === null ? null : HardwareSettingFields::FIELD.'['.$setting['usedWhen']['setting'].']:'.implode(' ', $setting['usedWhen']['choices']))
        <x-fits :as="$usedWhen === null ? 'div' : 'fieldset'" :enabled-when="$usedWhen" :current="$setting['usedWhen'] === null ? null : ($nowValues[$setting['usedWhen']['setting']] ?? '')" :data-testid="$usedWhen === null ? null : 'hardwareSettingUsed'.$setting['name']">
        @if ($setting['type'] === 'choice')
            <x-field :field="$field" :id="$idPrefix.$setting['name']" :label="$setting['label']" type="select" :hint="$hint" :error="$refused?->fields[$field] ?? null" :testid="$idPrefix.$setting['name']">
                @if ($setting['nullable'])
                    <option value="" @selected($shown === '')>None</option>
                @endif
                @foreach ($setting['choices'] as $choice)
                    <option value="{{ $choice }}" @selected($shown === $choice)>{{ $setting['choiceLabels'][$choice] ?? \App\Support\Admin\Words::of($choice) }}</option>
                @endforeach
            </x-field>
        @elseif ($setting['type'] === 'hardware')
            <x-field :field="$field" :id="$idPrefix.$setting['name']" :label="$setting['label']" type="select" :hint="$hint" :error="$refused?->fields[$field] ?? null" :testid="$idPrefix.$setting['name']">
                @if ($setting['nullable'])
                    <option value="" @selected($shown === '')>None</option>
                @endif
                @if ($shown !== '' && ! array_key_exists($shown, $hardwareChoices))
                    <option value="{{ $shown }}" selected>{{ HardwareWords::HARDWARE_NOT_SEEN }}</option>
                @endif
                @foreach ($hardwareChoices as $choiceId => $choice)
                    <option value="{{ $choiceId }}" @selected($shown === (string) $choiceId) @disabled($choice['off'] !== null && $shown !== (string) $choiceId)>{{ $choice['label'].($choice['off'] !== null ? ': '.$choice['off'] : '') }}</option>
                @endforeach
            </x-field>
        @elseif ($setting['type'] === 'secret')
            <x-field :field="$field" :id="$idPrefix.$setting['name']" :label="$setting['label']" type="password" width="long" :hint="trim($setting['description'].' '.HardwareWords::SECRET_KEPT)" autocomplete="new-password" data-mh-device-secret
                     :maxlength="$setting['maxLength']" :error="$refused?->fields[$field] ?? null" :testid="$idPrefix.$setting['name']">
                <x-slot:suffix><span class="input-group-text" data-testid="{{ $idPrefix.$setting['name'].'Set' }}">{{ ($secretsSet[$setting['name']] ?? false) ? 'Set' : 'Not set' }}</span></x-slot:suffix>
            </x-field>
        @else
            <x-field :field="$field" :id="$idPrefix.$setting['name']" :label="$setting['label']" :type="match ($setting['type']) { 'integer' => 'number', 'moment' => 'datetime-local', default => 'text' }" :width="match ($setting['type']) { 'integer' => 'short', 'moment' => 'medium', default => 'full' }" :value="$shown" :hint="$hint"
                     :required="! $setting['nullable'] && $settingsOpen" :maxlength="$setting['maxLength']" :error="$refused?->fields[$field] ?? null" :testid="$idPrefix.$setting['name']" />
        @endif
        </x-fits>
    @endforeach
    @unless ($settingsOpen || $retired)
        <div class="form-hint mb-3">{{ NoPermission::WORDS }}</div>
    @endunless
</fieldset>
