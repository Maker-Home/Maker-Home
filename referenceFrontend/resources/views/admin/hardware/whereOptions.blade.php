{{--
    The places a piece of hardware may be at, as the options of one choice ($places, each a PlaceShown and
    how deep it is drawn): each area under the area it is inside and each tool under its area, stepped in
    once more at each level, after None for nowhere. A tool's name is followed by "(tool)", so a tool is
    told apart from an area of the same look. $chosen is the place chosen to start with, as LocationChoice
    writes it. Where $fitType is true, as on the form that adds a piece, a place some types of hardware may
    not be located at is disabled while such a type is chosen ($typeChosen, the type the form is drawn with,
    <x-fits>): a legacy reader is offered areas alone.
--}}
@use('App\Support\Admin\HardwareWords')
@php($fitType ??= false)
@php($typeChosen ??= null)
@use('App\ApiClient\HardwareLocationType')
@use('App\Support\Admin\LocationChoice')
<option value="" @selected($chosen === '')>None</option>
@foreach ($places as ['place' => $place, 'depth' => $depth])
    @php($at = $place->type instanceof HardwareLocationType ? HardwareWords::typesAt($place->type) : [])
    <x-fits as="option" :value="LocationChoice::value($place->type, $place->id)" :selected="$chosen === LocationChoice::value($place->type, $place->id)" :enabled-when="$fitType && count($at) !== count(\App\ApiClient\HardwareType::cases()) ? 'type:'.implode(' ', $at) : null" :current="$typeChosen">{{ str_repeat("\u{00A0}\u{00A0}\u{00A0}", $depth) }}{{ $place->name }}{{ $place->type === HardwareLocationType::Tool ? ' (tool)' : '' }}</x-fits>
@endforeach
