{{--
    The places a piece of hardware may be at, as the options of one choice ($places, each a PlaceShown and
    how deep it is drawn): each area under the area it is inside and each tool under its area, stepped in
    once more at each level, after None for nowhere. A tool's name is followed by "(tool)", so a tool is
    told apart from an area of the same look. $chosen is the place chosen to start with, as LocationChoice
    writes it. Where $fitType is true, as on the form that adds a piece, a place some types of hardware may
    not be located at is disabled while such a type is chosen (data-mh-enabled-when, public/assets/formFits.js):
    a legacy reader is offered areas alone.
--}}
@use('App\Support\Admin\HardwareWords')
@php($fitType ??= false)
@use('App\ApiClient\HardwareLocationType')
@use('App\Support\Admin\LocationChoice')
<option value="" @selected($chosen === '')>None</option>
@foreach ($places as ['place' => $place, 'depth' => $depth])
    @php($at = $place->type instanceof HardwareLocationType ? HardwareWords::typesAt($place->type) : [])
    <option value="{{ LocationChoice::value($place->type, $place->id) }}" @selected($chosen === LocationChoice::value($place->type, $place->id)) @if ($fitType && count($at) !== count(\App\ApiClient\HardwareType::cases())) data-mh-enabled-when="type:{{ implode(' ', $at) }}" @endif>{{ str_repeat("\u{00A0}\u{00A0}\u{00A0}", $depth) }}{{ $place->name }}{{ $place->type === HardwareLocationType::Tool ? ' (tool)' : '' }}</option>
@endforeach
