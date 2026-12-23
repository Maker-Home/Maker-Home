{{--
    One row of a setting whose value is a list of plain values, drawn as a table (OPS-16): the value, a
    number field for a whole number and a line of text for text, and Remove ($remove) last. $place is the
    row's place, or the repeater's placeholder in the template of an empty row; $row its value; $items the
    list's shape.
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
