{{--
    One row of a setting drawn as ordered rows (OPS-16): each of $shape's fields, a choice drawn as a select
    and any other as a line of text as wide as its shape says, then its field Position, which sets the order
    with script off and which script hides, drawing Move up and Move down. $place is the row's place, or the
    repeater's placeholder in the template of an empty row; $row its values by field.
--}}
@use('App\Support\Admin\SettingRows')
@php
    $id = 'settingRow-'.$place;
@endphp
<x-field-row>
    @foreach ($shape->fields as $rowField)
        @if (isset($rowField['choices']))
            <x-field :field="SettingRows::FIELD.'.'.$place.'.'.$rowField['field']" :id="$id.'-'.$rowField['field']" :label="$rowField['label']" type="select" :width="$rowField['width']"
                     :options="['' => 'Choose one', ...$rowField['choices']]" :value="$row[$rowField['field']]" :testid="'settingRow-'.$rowField['field']" />
        @else
            <x-field :field="SettingRows::FIELD.'.'.$place.'.'.$rowField['field']" :id="$id.'-'.$rowField['field']" :label="$rowField['label']" :width="$rowField['width']"
                     :value="$row[$rowField['field']]" autocomplete="off" spellcheck="false" :testid="'settingRow-'.$rowField['field']"
                     :data-mh-order-title-field="($rowField['title'] ?? false) ? true : null" />
        @endif
    @endforeach
</x-field-row>
<div class="mh-order-row__position" data-mh-order-position>
    <x-field :field="SettingRows::FIELD.'.'.$place.'.'.SettingRows::POSITION" :id="$id.'-position'" label="Position" type="number" width="short" :value="$row[SettingRows::POSITION]" min="1" step="1" inputmode="numeric" testid="settingRowPosition" />
</div>
