{{--
    A card of the Event settings page drawn from the list of its settings (App\Support\Admin\Events\EventSettingCards,
    docs/design.md ADM-21): $card the card's id, $cardSettings every such setting as readSetting answered it, by
    key, $maySet whether the person may change settings, and $faults the page's faults.

    Each setting is drawn by the type its read declares, named and hinted by App\Support\Admin\SettingWords: a
    whole number as a short number field with its unit in words after it, a yes-or-no as a switch after a
    hidden `0`, and a text setting with choices as those choices (<x-choices>). The form carries each
    setting's tag as this read gave it, its value as drawn and its type, so its Save
    (App\Http\Controllers\Admin\Events\EventSettings\SaveEventSettingCard) sends only the settings typed
    otherwise, and redraws in place the cards drawn from the list (EventSettingCards::PARTS). A save refused is drawn above the fields in the server's words,
    with what was typed kept, and after a later setting was refused where an earlier one saved, the line that
    says so. A card that names a setting set on its own page links to it. Without the permission to change
    settings every field and Save is drawn disabled, the fields with the kit's sentence and Save with the
    words of the settings' pages.
--}}
@use('App\Http\Controllers\Admin\Events\EventSettings\ShowEventSettings')
@use('App\Support\Admin\Events\EventSettingCards')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Admin\SettingWords')
@use('App\Support\Admin\SeveralCallSave')
@use('App\ApiClient\SettingType')
@php
    $listed = EventSettingCards::CARDS[$card];
    $cardForm = EventSettingCards::form($card);
    $cardRedrawn = $faults->form === $cardForm;
    $cardOthersSaved = $cardRedrawn ? SeveralCallSave::othersSaved(app(\App\Services\Admin\AdminFeedback::class)) : null;
@endphp
<x-card :title="$listed['title']" :id="$cardForm.'Title'" :level="3" :testid="$cardForm">
    @if ($cardOthersSaved !== null)
        <x-alert tone="info" data-testid="othersSaved">{{ $cardOthersSaved }}</x-alert>
    @endif
    @if ($faults->refusalFor($cardForm) !== null)
        <x-refusal :refusal="$faults->refusalFor($cardForm)" />
    @endif
    <form method="post" action="{{ route('admin.eventSettings.card', ['card' => $card]) }}" data-mh-target="{{ \App\Support\Admin\Events\EventSettingCards::PARTS }}">
        @csrf
        @foreach ($listed['settings'] as $key => $unit)
            @php
                $setting = $cardSettings[$key];
                $type = $setting->type instanceof SettingType ? $setting->type : SettingType::tryFrom((string) $setting->type);
                $drawnValue = EventSettingCards::drawn($setting->value);
                $choices = EventSettingCards::CHOICES[$key] ?? null;
            @endphp
            <x-record-tag :etag="RecordTags::forForm(request(), $cardForm, $setting->etag, $key)" :of="$key" />
            <input type="hidden" name="{{ EventSettingCards::DRAWN }}[{{ $key }}]" value="{{ $drawnValue }}">
            <input type="hidden" name="{{ EventSettingCards::TYPE }}[{{ $key }}]" value="{{ $type?->value ?? '' }}">
            @if ($type === SettingType::Boolean)
                <div class="mb-3">
                    <input type="hidden" name="{{ $key }}" value="0">
                    <x-field :form="$cardForm" :faults="$faults" :field="$key" :label="SettingWords::name($key)" type="switch" value="1" :checked="$setting->value === true"
                             :hint="SettingWords::hint($key)" :no-permission="! $maySet" :testid="$cardForm.'-'.$key" />
                </div>
            @elseif ($choices !== null)
                @php($chosen = $cardRedrawn && is_string(old($key)) ? old($key) : $drawnValue)
                <x-choices :name="$key" :id="$cardForm.'-'.$key" :label="SettingWords::name($key)" :value="$chosen" :choices="$choices" :form="$cardForm" :field="$key" :faults="$faults"
                           :disabled="! $maySet" :hint="$maySet ? null : \App\Support\Kit\NoPermission::WORDS" class="mb-3" :testid="$cardForm.'-'.$key" />
            @else
                <x-field :form="$cardForm" :faults="$faults" :field="$key" :label="SettingWords::name($key)" type="number" width="medium" inputmode="numeric" :value="$drawnValue"
                         :hint="SettingWords::hint($key)" :no-permission="! $maySet" :testid="$cardForm.'-'.$key">
                    @if ($unit !== null)
                        <x-slot:suffix><span class="input-group-text">{{ $unit }}</span></x-slot:suffix>
                    @endif
                </x-field>
            @endif
        @endforeach
        @if (isset($listed['more']))
            <p class="mb-3"><a href="{{ route('admin.settings.show', ['settingKey' => $listed['more']]) }}" data-testid="{{ $cardForm }}-more">{{ EventSettingCards::MORE }}</a></p>
        @endif
        <x-permitted-action operation="setSetting" label="Save" :testid="'save'.ucfirst($cardForm)" :words="ShowEventSettings::NO_PERMISSION">
            <x-button variant="primary" :testid="'save'.ucfirst($cardForm)">Save</x-button>
        </x-permitted-action>
    </form>
</x-card>
