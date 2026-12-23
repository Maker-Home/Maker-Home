{{--
    The field Reaches of the forms that give a role and change a holding (PRM-5): Everything, then the areas as
    their tree, the programs and the mailing lists, as the API answered them, with one disabled option that
    says so where a group's read was refused. Which limit a role can take is the server's to say.
--}}
@use('App\ApiClient\RoleGrantLimit')
@use('App\ApiClient\RoleGrantLimitInput')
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
    // The holding's own limit and the one the form was sent with keep an option of their own where their
    // record is not among those read this time, so a save that does not touch the field leaves it as it is
    // and a form drawn again never shows Everything in place of what was sent.
    $kept = [];
    $sentLimit = LimitChoice::read($chosen);
    foreach ([$current, $sentLimit instanceof RoleGrantLimitInput ? new RoleGrantLimit($sentLimit->type, $sentLimit->recordId) : null] as $limit) {
        if ($limit !== null && $choices->nameOf($limit) === null) {
            $kept[LimitChoice::valueOf($limit)] = $limit;
        }
    }
    $keptFor = static fn (?HoldingLimitType $type): array => array_filter($kept, static fn (RoleGrantLimit $limit): bool => $type === null ? ! $limit->type instanceof HoldingLimitType : $limit->type === $type);
@endphp
<x-field :field="LimitChoice::FIELD" :id="$fieldId" label="Reaches" type="select" testid="roleLimit" :error="$limitFault"
         hint="An area reaches that area and everything inside it. A program reaches the instructors' own classes and the certifications it grants. A mailing list limits sending to that list.">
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
        @foreach ([[HoldingLimitType::Program, 'Programs', $choices->programs], [HoldingLimitType::MailingList, 'Mailing lists', $choices->lists]] as [$type, $groupLabel, $records])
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
</x-field>
