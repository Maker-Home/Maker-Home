{{--
    Links to sibling pages, as a strip of tabs, the one shown marked aria-current="page". `tabs` maps each
    page's route name to what its tab says, in order. `parameters` are the route parameters every tab's
    route takes: the record's id where the tabs are the pages of one record, and none where the pages take
    none. `queries` maps a tab's route name to the query its link carries, as a list's tab opens one of its
    built-in views. `flags` maps a tab's route name to a word drawn beside what the tab says as a red badge, where that
    page needs attention; a tab with no word, or an empty one, draws none. `disabled` maps a tab's route
    name to the few words that say why it cannot be opened, for a page the person lacks the permission
    for: that tab is drawn greyed with no link, and says them. The page shown is the route of
    this request, or `current` where a page names its tab itself. On a phone the strip scrolls sideways
    inside itself.
--}}
@props(['label', 'tabs', 'parameters' => [], 'queries' => [], 'flags' => [], 'current' => null, 'disabled' => []])
<nav {{ $attributes->class(['mh-tabs']) }} aria-label="{{ $label }}">
    @foreach ($tabs as $tabRoute => $tabLabel)
        @php($shown = $current !== null ? $current === $tabRoute : request()->routeIs($tabRoute))
        @php($flag = (string) ($flags[$tabRoute] ?? ''))
        @php($why = (string) ($disabled[$tabRoute] ?? ''))
        @if ($why !== '')
            <a class="opacity-50" aria-disabled="true" title="{{ $why }}">{{ $tabLabel }}<span class="visually-hidden">, {{ $why }}</span></a>
        @else
            <a href="{{ route($tabRoute, [...$parameters, ...($queries[$tabRoute] ?? [])]) }}" @if ($shown) aria-current="page" @endif>{{ $tabLabel }}@if ($flag !== '') <span class="badge bg-danger-lt ms-1">{{ $flag }}</span>@endif</a>
        @endif
    @endforeach
</nav>
