{{--
    One row of a setting drawn as a table of rows (App\Support\Admin\SettingRows with `columns`,
    admin.settings.show, a row of <x-repeater>): each of $shape's fields in a cell of its own, a choice drawn
    as a select, a whole number as a number field and any other as a line of text, and Remove ($remove)
    last. $place is the row's place, or App\Support\Kit\Repeater::PLACE in the template of an empty row;
    $row its values by field.
--}}
@use('App\Support\Admin\SettingRows')
@php
    $id = 'settingRow-'.$place;
@endphp
<tr data-testid="settingTableRow">
    @foreach ($shape->fields as $rowField)
        <td>
            @if (isset($rowField['choices']))
                <x-field :field="SettingRows::FIELD.'.'.$place.'.'.$rowField['field']" :id="$id.'-'.$rowField['field']" :label="$rowField['label']" type="select" :width="$rowField['width']"
                         :options="['' => 'Choose one', ...$rowField['choices']]" :value="$row[$rowField['field']]" :testid="'settingRow-'.$rowField['field']" />
            @elseif ($rowField['integer'] ?? false)
                <x-field :field="SettingRows::FIELD.'.'.$place.'.'.$rowField['field']" :id="$id.'-'.$rowField['field']" :label="$rowField['label']" type="number" :width="$rowField['width']"
                         :value="$row[$rowField['field']]" step="1" inputmode="numeric" :testid="'settingRow-'.$rowField['field']" />
            @else
                <x-field :field="SettingRows::FIELD.'.'.$place.'.'.$rowField['field']" :id="$id.'-'.$rowField['field']" :label="$rowField['label']" :width="$rowField['width']"
                         :value="$row[$rowField['field']]" autocomplete="off" spellcheck="false" :testid="'settingRow-'.$rowField['field']" />
            @endif
        </td>
    @endforeach
    {{ $remove }}
</tr>
