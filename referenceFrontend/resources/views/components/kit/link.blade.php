{{--
    A link to a part of the kit on its group's page, by the id of its heading (`part`), in the face the
    page shown is drawn in: what a guide's "Not for" names in place of the part (<x-kit.guide>).
--}}
@props(['part'])
@php
    $group = \App\Enums\KitGroup::part($part)['group'];
    $face = request()->route('face');
@endphp
<a href="{{ route($group->routeName(), $group->routeParameters(is_string($face) ? $face : null)) }}#{{ $part }}">{{ $slot }}</a>
