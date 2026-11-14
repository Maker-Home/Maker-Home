{{--
    Links to sibling pages, as a strip of tabs, the one shown marked aria-current="page". `tabs` maps each
    page's route name, which takes no parameters, to what its tab says, in order; the page shown is the
    route of this request, or `current` where a page names its tab itself. On a phone the strip scrolls
    sideways inside itself.
--}}
@props(['label', 'tabs', 'current' => null])
<nav {{ $attributes->class(['mh-tabs']) }} aria-label="{{ $label }}">
    @foreach ($tabs as $tabRoute => $tabLabel)
        @php($shown = $current !== null ? $current === $tabRoute : request()->routeIs($tabRoute))
        <a href="{{ route($tabRoute) }}" @if ($shown) aria-current="page" @endif>{{ $tabLabel }}</a>
    @endforeach
</nav>
