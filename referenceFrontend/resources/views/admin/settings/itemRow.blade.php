{{--
    One row of a setting whose value is a list of plain values (App\Support\Admin\SettingItems,
    admin.settings.show, a row of <x-repeater> drawn as a table): the value, a number field for a whole
    number and a line of text for text, and Remove ($remove) last. $place is the row's place, or
    App\Support\Kit\Repeater::PLACE in the template of an empty row; $row its value; $items the list's shape.
--}}
@use('App\ApiClient\SettingType')
@use('App\Support\Admin\SettingItems')
<tr data-testid="settingItem">
    <td>
        @if ($items->type === SettingType::Integer)
            <x-field :field="SettingItems::FIELD.'.'.$place.'.'.SettingItems::VALUE" :id="'settingItem-'.$place" label="Value" type="number" width="short"
                     :value="$row[SettingItems::VALUE]" step="1" inputmode="numeric" testid="settingItemValue" />
        @else
            <x-field :field="SettingItems::FIELD.'.'.$place.'.'.SettingItems::VALUE" :id="'settingItem-'.$place" label="Value" width="long"
                     :value="$row[SettingItems::VALUE]" autocomplete="off" spellcheck="false" testid="settingItemValue" />
        @endif
    </td>
    {{ $remove }}
</tr>
