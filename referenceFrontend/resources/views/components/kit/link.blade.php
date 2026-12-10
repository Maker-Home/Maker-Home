{{--
    A link to a component's entry on its group's page, by its tag without the `x-` (`tag`), in the face the
    page shown is drawn in, its words the tag: what a theme element says where the kit wraps it.
--}}
@props(['tag'])
@php
    $group = \App\Enums\KitGroup::entry($tag)['group'];
    $face = request()->route('face');
@endphp
<a href="{{ route($group->routeName(), $group->routeParameters(is_string($face) ? $face : null)) }}#{{ \App\Enums\KitGroup::anchor($tag) }}"><code>{{ '<x-'.$tag.'>' }}</code></a>