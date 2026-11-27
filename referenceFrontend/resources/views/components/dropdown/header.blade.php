{{--
    A heading over a group of lines of the kit's dropdown button (<x-dropdown>), its words the slot. It is
    a line of words, not a heading of the page, so the page's outline is the same open or closed. Any
    attribute given is written on it, and a class given is added to its own.
--}}
<div class="{{ $attributes->class(['dropdown-header'])->get('class') }}"{!! \App\Support\Kit\WrittenAttributes::of($attributes) !!}>{{ $slot }}</div>
