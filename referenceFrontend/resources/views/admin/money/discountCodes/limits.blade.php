{{--
    A discount code's limits, for its create and edit forms: $form the form's name, and $usesAllowed,
    $usesPerPerson, $startsOn and $endsOn what the fields hold to start with, empty for no limit or no end.
--}}
@include('admin.shared.field', ['form' => $form, 'field' => 'usesAllowed', 'name' => 'usesAllowed', 'label' => 'Uses in all', 'type' => 'number', 'autocomplete' => 'off', 'value' => $usesAllowed, 'hint' => 'Empty for no limit.'])
@include('admin.shared.field', ['form' => $form, 'field' => 'usesPerPerson', 'name' => 'usesPerPerson', 'label' => 'Uses for each person', 'type' => 'number', 'autocomplete' => 'off', 'value' => $usesPerPerson, 'hint' => 'Empty for no limit.'])
@include('admin.shared.field', ['form' => $form, 'field' => 'startsOn', 'name' => 'startsOn', 'label' => 'First day', 'type' => 'date', 'value' => $startsOn])
@include('admin.shared.field', ['form' => $form, 'field' => 'endsOn', 'name' => 'endsOn', 'label' => 'Last day', 'type' => 'date', 'value' => $endsOn, 'hint' => 'Empty for no end.'])
