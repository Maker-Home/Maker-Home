{{--
    The places a piece of hardware may be at, as the options of one choice: None, then each area under the
    area it is inside and each tool under its area, stepped in once more at each level, a tool's name
    followed by "(tool)" ($places, each a PlaceShown and its depth; $chosen the one chosen to start with).
    Where $fitType is true, a place some types may not be located at is disabled while such a type is chosen
    ($typeChosen).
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
