{{--
    The places a piece of hardware may be at, as the options of one choice ($places, each a PlaceShown and
    how deep it is drawn): each area under the area it is inside and each tool under its area, stepped in
    once more at each level, after None for nowhere. A tool's name is followed by "(tool)", so a tool is
    told apart from an area of the same look. $chosen is the place chosen to start with, as LocationChoice
    writes it.
--}}
@use('App\ApiClient\HardwareLocationType')
@use('App\Support\Admin\LocationChoice')
<option value="" @selected($chosen === '')>None</option>
@foreach ($places as ['place' => $place, 'depth' => $depth])
    <option value="{{ LocationChoice::value($place->type, $place->id) }}" @selected($chosen === LocationChoice::value($place->type, $place->id))>{{ str_repeat("\u{00A0}\u{00A0}\u{00A0}", $depth) }}{{ $place->name }}{{ $place->type === HardwareLocationType::Tool ? ' (tool)' : '' }}</option>
@endforeach
