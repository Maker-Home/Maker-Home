{{--
    A rule between two groups of lines of the kit's dropdown button (<x-dropdown>). Any attribute given
    is written on it, and a class given is added to its own.
--}}
<hr class="{{ $attributes->class(['dropdown-divider'])->get('class') }}"{!! \App\Support\Kit\WrittenAttributes::of($attributes) !!}>
