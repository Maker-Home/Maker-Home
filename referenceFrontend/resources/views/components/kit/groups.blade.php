{{--
    The groups of the component pages as two rows of links, each to its page in the face `face` names
    (`portal`, `admin`, or null for the public one): the kit's groups (App\Enums\KitGroup), then the theme's
    (App\Enums\ThemeGroup), the one shown (`shown`, a case of either) marked. Under the head of each group's
    page.
--}}
@props(['face' => null, 'shown' => null])
<nav aria-label="Kit groups" data-testid="kitGroups" class="mh-kit-groups">
    <span class="mh-kit-groups__label">Kit</span>
    <ul class="nav nav-pills">
        @foreach (\App\Enums\KitGroup::cases() as $group)
            <li class="nav-item"><a @class(['nav-link', 'active' => $shown === $group]) href="{{ route($group->routeName(), $group->routeParameters($face)) }}" @if ($shown === $group) aria-current="page" @endif>{{ $group->label() }}</a></li>
        @endforeach
    </ul>
</nav>
<nav aria-label="Theme groups" data-testid="themeGroups" class="mh-kit-groups">
    <span class="mh-kit-groups__label">Theme</span>
    <ul class="nav nav-pills">
        @foreach (\App\Enums\ThemeGroup::cases() as $group)
            <li class="nav-item"><a @class(['nav-link', 'active' => $shown === $group]) href="{{ route($group->routeName(), $group->routeParameters($face)) }}" @if ($shown === $group) aria-current="page" @endif>{{ $group->label() }}</a></li>
        @endforeach
    </ul>
</nav>
