{{--
    A card of the Session settings page drawn from the list of its settings (App\Support\Admin\Sessions\SessionSettingCards,
    docs/design.md ADM-21), inside its tab's one form: $card the card's id, $tab the tab, $cardSettings every
    setting of the tab as readSetting answered it, by key, $maySet whether the person may change settings, and
    $faults the page's faults.

    Each setting is drawn by the type its read declares, named and hinted by App\Support\Admin\SettingWords: a
    setting kept in seconds (SessionSettingCards::SECONDS) as a time with a unit, minutes, hours or days
    (<x-time-before>), a whole number as a number field with its unit in words after it, a yes-or-no as a switch after a hidden
    `0`, and a text setting with choices as those choices (<x-choices>). The card carries each setting's value
    as drawn and its type (the tab's form carries its tag), so the tab's Save
    (App\Http\Controllers\Admin\Sessions\SessionSettings\SaveSessionSettings) sends only the settings typed
    otherwise. A setting refused is marked beside its field in the server's words, with what was typed kept.
    A card that names a setting set on its own page links to it. Without the permission to change settings
    every field is drawn disabled with the kit's sentence.
--}}
@use('App\Support\Admin\Sessions\SessionSettingCards')
@use('App\Support\Admin\SettingWords')
@use('App\ApiClient\SettingType')
@php
    $listed = SessionSettingCards::CARDS[$card];
    $cardId = SessionSettingCards::id($card);
    $tabForm = SessionSettingCards::form($tab);
    $cardRedrawn = $faults->form === $tabForm;
@endphp
<x-card :title="$listed['title']" :id="$cardId.'Title'" :level="2" :testid="$cardId">
    @foreach ($listed['settings'] as $key => $unit)
        @php
            $setting = $cardSettings[$key];
            $type = $setting->type instanceof SettingType ? $setting->type : SettingType::tryFrom((string) $setting->type);
            $drawnValue = SessionSettingCards::drawn($setting->value);
            $choices = SessionSettingCards::CHOICES[$key] ?? null;
        @endphp
        <input type="hidden" name="{{ SessionSettingCards::DRAWN }}[{{ $key }}]" value="{{ $drawnValue }}">
        <input type="hidden" name="{{ SessionSettingCards::TYPE }}[{{ $key }}]" value="{{ $type?->value ?? '' }}">
        @if ($type === SettingType::Boolean)
            <div class="mb-3">
                <input type="hidden" name="{{ $key }}" value="0">
                <x-field :form="$tabForm" :faults="$faults" :field="$key" :id="$cardId.'-'.$key" :label="SettingWords::name($key)" type="switch" value="1" :checked="$setting->value === true"
                         :hint="SettingWords::hint($key)" :no-permission="! $maySet" :testid="$cardId.'-'.$key" />
            </div>
        @elseif ($unit === SessionSettingCards::SECONDS)
            <x-time-before :form="$tabForm" :faults="$faults" :field="$key" :label="SettingWords::name($key)" :seconds="is_int($setting->value) ? $setting->value : null" in-seconds
                           :hint="SettingWords::hint($key)" :no-permission="! $maySet" :testid="$cardId.'-'.$key" />
        @elseif ($choices !== null)
            @php($chosen = $cardRedrawn && is_string(old($key)) ? old($key) : $drawnValue)
            <x-choices :name="$key" :id="$cardId.'-'.$key" :label="SettingWords::name($key)" :value="$chosen" :choices="$choices" :form="$tabForm" :field="$key" :faults="$faults"
                       :disabled="! $maySet" :hint="$maySet ? null : \App\Support\Kit\NoPermission::WORDS" class="mb-3" :testid="$cardId.'-'.$key" />
        @else
            <x-field :form="$tabForm" :faults="$faults" :field="$key" :id="$cardId.'-'.$key" :label="SettingWords::name($key)" type="number" width="medium" inputmode="numeric" :value="$drawnValue"
                     :hint="SettingWords::hint($key)" :no-permission="! $maySet" :testid="$cardId.'-'.$key">
                @if ($unit !== null)
                    <x-slot:suffix><span class="input-group-text">{{ $unit }}</span></x-slot:suffix>
                @endif
            </x-field>
        @endif
    @endforeach
    @if (isset($listed['more']))
        <p class="mb-0"><a href="{{ route('admin.settings.show', ['settingKey' => $listed['more']]) }}" data-testid="{{ $cardId }}-more">{{ SessionSettingCards::MORE }}</a></p>
    @endif
</x-card>
