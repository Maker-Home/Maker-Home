{{--
    The areas of a choice, drawn as their tree ($rows, each an area and how deep it is drawn), each under
    the area it is inside, stepped in once more at each level. $chosen is the id chosen to start with.
--}}
@foreach ($rows as ['area' => $option, 'depth' => $depth])
    <option value="{{ $option->id }}" @selected($chosen === $option->id)>{{ str_repeat("\u{00A0}\u{00A0}\u{00A0}", $depth) }}{{ $option->name }}</option>
@endforeach
