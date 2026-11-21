{{--
    The field Limited to of the forms that give a role and change a holding (PRM-5): Everything, then the
    group Areas, the areas drawn as their tree (admin.places.areaOptions), then Courses, then Mailing lists,
    each from $choices (App\Support\Admin\Roles\LimitChoices) as the API answered them; a group whose read was
    refused holds one disabled option that says so. Each option's value is the type and the id
    (App\Support\Admin\Roles\LimitChoice). $chosen is the value chosen to start with. $current is the limit the
    holding has now, null for none or for a new holding: where its record is not among those read, it keeps
    an option of its own, chosen, so a save that does not touch the field leaves it as it is. A form drawn
    again shows the choice that was sent the same way, never Everything in its place, where its record is
    not among those read this time. $fieldId is the
    select's id, and $refused the refusal the form came back with, whose fault for the limit is drawn under
    the field in the server's words. Which limit a role can take is the server's to say.
--}}
@use('App\ApiClient\GivenRoleLimit')
@use('App\ApiClient\GivenRoleLimitInput')
@use('App\ApiClient\HoldingLimitType')
@use('App\Support\Admin\Roles\HoldingLimitWords')
@use('App\Support\Admin\Roles\LimitChoice')
@php
    $limitFault = null;
    foreach (LimitChoice::FAULTS as $faultField) {
        if ($refused?->concerns($faultField) === true) {
            $limitFault = $refused->fields[$faultField];
            break;
        }
    }
    // The limits that keep an option of their own, chosen where they are chosen: the holding's own, and the
    // one the form was sent with, each where its record is not among those read this time.
    $kept = [];
    $sentLimit = LimitChoice::read($chosen);
    foreach ([$current, $sentLimit instanceof GivenRoleLimitInput ? new GivenRoleLimit($sentLimit->type, $sentLimit->recordId) : null] as $limit) {
        if ($limit !== null && $choices->nameOf($limit) === null) {
            $kept[LimitChoice::valueOf($limit)] = $limit;
        }
    }
    $keptFor = static fn (?HoldingLimitType $type): array => array_filter($kept, static fn (GivenRoleLimit $limit): bool => $type === null ? ! $limit->type instanceof HoldingLimitType : $limit->type === $type);
@endphp
<div class="mb-3">
    <label class="form-label" for="{{ $fieldId }}">Limited to</label>
    <select @class(['form-select', 'is-invalid' => $limitFault !== null]) id="{{ $fieldId }}" name="{{ LimitChoice::FIELD }}" aria-describedby="{{ $fieldId }}Hint {{ $fieldId }}Error" data-testid="roleLimit">
        <option value="" @selected($chosen === '')>Everything</option>
        @foreach ($keptFor(null) as $keptValue => $keptLimit)
            <option value="{{ $keptValue }}" @selected($chosen === $keptValue)>{{ ucfirst(HoldingLimitWords::one($keptLimit)) }}</option>
        @endforeach
        <optgroup label="Areas">
            @foreach ($keptFor(HoldingLimitType::Area) as $keptValue => $keptLimit)
                <option value="{{ $keptValue }}" @selected($chosen === $keptValue)>{{ ucfirst(HoldingLimitWords::one($keptLimit)) }}</option>
            @endforeach
            @if ($choices->areas === null)
                <option value="" disabled>Could not be read.</option>
            @else
                @foreach ($choices->areas as ['area' => $area, 'depth' => $depth])
                    @php($value = LimitChoice::value(HoldingLimitType::Area, $area->id))
                    <option value="{{ $value }}" @selected($chosen === $value)>{{ str_repeat("\u{00A0}\u{00A0}\u{00A0}", $depth) }}{{ $area->name }}</option>
                @endforeach
            @endif
        </optgroup>
        @foreach ([[HoldingLimitType::Course, 'Courses', $choices->courses], [HoldingLimitType::MailingList, 'Mailing lists', $choices->lists]] as [$type, $groupLabel, $records])
            <optgroup label="{{ $groupLabel }}">
                @foreach ($keptFor($type) as $keptValue => $keptLimit)
                    <option value="{{ $keptValue }}" @selected($chosen === $keptValue)>{{ ucfirst(HoldingLimitWords::one($keptLimit)) }}</option>
                @endforeach
                @if ($records === null)
                    <option value="" disabled>Could not be read.</option>
                @else
                    @foreach ($records as $recordId => $recordName)
                        @php($value = LimitChoice::value($type, (string) $recordId))
                        <option value="{{ $value }}" @selected($chosen === $value)>{{ $recordName }}</option>
                    @endforeach
                @endif
            </optgroup>
        @endforeach
    </select>
    <div class="form-hint" id="{{ $fieldId }}Hint">An area reaches that area and everything inside it. A course reaches the instructors' own classes and the certifications it grants. A mailing list limits sending to that list.</div>
    @if ($limitFault !== null)
        <div class="invalid-feedback d-block" id="{{ $fieldId }}Error">{{ $limitFault }}</div>
    @endif
</div>
