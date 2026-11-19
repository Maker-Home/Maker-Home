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

    A tab switches in place (public/assets/parts.js). The strip is the part tabStrip, and each tab's link
    names the parts the tab's page redraws: tabHead tabStrip tabPanel. Every page that draws tabs marks the
    one region under the strip that its tabs switch with <x-tab-panel>, the part tabPanel; a page whose
    header differs between its tabs also draws the header as the part tabHead (<x-page-header
    part="tabHead">). A press on a tab reads the tab's page, redraws those parts from it, leaves
    everything else above the strip as it stands, and adds the tab's address to the history. With script
    off each tab is a plain link, and each keeps its own address. `pages` lists the route names of the
    tabs that lead out of the strip's set of pages, to another record or another area: each is a page of
    its own, marked data-mh-page, and a strip of such tabs alone is no part. `nested` is for a second strip
    drawn inside the region another strip switches: it is redrawn with that region and is no part of its
    own.
--}}
@props(['label', 'tabs', 'parameters' => [], 'queries' => [], 'flags' => [], 'current' => null, 'disabled' => [], 'pages' => [], 'nested' => false])
@php($strip = ! $nested && array_diff(array_keys($tabs), $pages) !== [])
<nav {{ $attributes->class(['mh-tabs']) }} aria-label="{{ $label }}" @if ($strip) id="tabStrip" data-mh-part @endif>
    @foreach ($tabs as $tabRoute => $tabLabel)
        @php($shown = $current !== null ? $current === $tabRoute : request()->routeIs($tabRoute))
        @php($flag = (string) ($flags[$tabRoute] ?? ''))
        @php($why = (string) ($disabled[$tabRoute] ?? ''))
        @if ($why !== '')
            <a class="opacity-50" aria-disabled="true" title="{{ $why }}">{{ $tabLabel }}<span class="visually-hidden">, {{ $why }}</span></a>
        @elseif (in_array($tabRoute, $pages, true))
            <a href="{{ route($tabRoute, [...$parameters, ...($queries[$tabRoute] ?? [])]) }}" data-mh-page @if ($shown) aria-current="page" @endif>{{ $tabLabel }}@if ($flag !== '') <span class="badge bg-danger-lt ms-1">{{ $flag }}</span>@endif</a>
        @else
            <a href="{{ route($tabRoute, [...$parameters, ...($queries[$tabRoute] ?? [])]) }}" data-mh-target="tabHead tabStrip tabPanel" data-mh-tab @if ($strip) id="tab-{{ str_replace('.', '-', $tabRoute) }}" @endif @if ($shown) aria-current="page" @endif>{{ $tabLabel }}@if ($flag !== '') <span class="badge bg-danger-lt ms-1">{{ $flag }}</span>@endif</a>
        @endif
    @endforeach
</nav>
