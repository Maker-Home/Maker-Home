{{--
    Where a part of the kit stands in the app, under its samples: the pages that use it, as their menu
    entries name them (`pages`, up to five), "and others" past them (`more`), and the component's tag
    (`tag`, one or a list). A part no page uses yet says so.
    Classes: .mh-kit-where, .mh-kit-where__label.
--}}
@props(['tag', 'pages' => [], 'more' => false])
@php
    $tags = is_array($tag) ? $tag : [$tag];
    $named = match (true) {
        $pages === [] => 'No page uses it yet',
        $more => implode(', ', $pages).' and others',
        count($pages) === 1 => $pages[0],
        default => implode(', ', array_slice($pages, 0, -1)).' and '.$pages[count($pages) - 1],
    };
@endphp
<p class="mh-kit-where" data-testid="kitWhere"><span class="mh-kit-where__label">Where it stands:</span> {{ $named }}. @foreach ($tags as $one)<code>{{ '<'.$one.'>' }}</code>{{ $loop->last ? '' : ' ' }}@endforeach</p>
