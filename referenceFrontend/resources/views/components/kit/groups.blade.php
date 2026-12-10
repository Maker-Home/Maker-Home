{{--
    The kit's groups as a row of links (App\Enums\KitGroup), each to its page in the face `face` names
    (`portal`, `admin`, or null for the public one), the one shown (`shown`) marked: under the overview's
    "How a part is chosen", and under the head of each group's page.
--}}
@props(['face' => null, 'shown' => null])
<nav aria-label="Groups" data-testid="kitGroups">
    <ul class="nav nav-pills">
        @foreach (\App\Enums\KitGroup::cases() as $group)
            <li class="nav-item"><a @class(['nav-link', 'active' => $shown === $group]) href="{{ route($group->routeName(), $group->routeParameters($face)) }}" @if ($shown === $group) aria-current="page" @endif>{{ $group->label() }}</a></li>
        @endforeach
    </ul>
</nav>
