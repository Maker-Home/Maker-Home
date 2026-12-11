{{--
    A link to a component's entry on its group's page, by its tag without the `x-` (`tag`), its words the
    tag: what a theme element says where the kit wraps it.
--}}
@props(['tag'])
@php($group = \App\Enums\KitGroup::entry($tag)['group'])
<a href="{{ route($group->routeName(), $group->routeParameters()) }}#{{ \App\Enums\KitGroup::anchor($tag) }}"><code>{{ '<x-'.$tag.'>' }}</code></a>