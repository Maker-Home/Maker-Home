{{--
    One element of the theme on its group's page (App\Enums\ThemeGroup), in the same order on every one: its
    name as the heading, its one line, ending "The kit:" and a link to the component that wraps it where one
    does (<x-kit.link>), the classes that make its variants, and its samples (the slot), drawn with the
    theme's own markup. `element` is the id of its heading, by which the group names it and the overview
    links to it.

        <x-kit.element element="themeBadge"><span class="badge">New</span></x-kit.element>
--}}
@props(['element'])
@php
    $shown = \App\Enums\ThemeGroup::element($element);
@endphp
<section class="mh-kit-part" aria-labelledby="{{ $element }}" data-testid="{{ $element }}">
    <h2 class="mh-kit-part__title" id="{{ $element }}">{{ $shown['name'] }}</h2>
    <p class="mh-kit-part__line" data-testid="kitLine">{{ $shown['line'] }}@if ($shown['kit'] !== null) The kit: <x-kit.link :tag="$shown['kit']" />@endif</p>
    @if ($shown['classes'] !== [])
        <p class="mh-kit-usage" data-testid="kitUsage">@foreach ($shown['classes'] as $class)<code>{{ $class }}</code>{{ $loop->last ? '' : ' ' }}@endforeach</p>
    @endif
    <div class="mh-kit-theme">
        {{ $slot }}
    </div>
</section>
