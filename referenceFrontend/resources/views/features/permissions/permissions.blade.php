{{--
    The permissions, as every screen that shows or sets them draws them (docs/design.md PRM-1, PRM-3),
    from the catalogues the server generates (App\Support\Admin\Permissions\PermissionGrid). From the top: a
    toolbar that stays at the top, with "Search permissions", the switch "Given only", "Expand all" and, where
    the screen shows it, "Advanced"; All permissions; then a card for each area, its band holding the name,
    a heading whose button opens and closes the card, and beside it All and None and the count of single
    permissions given, "65 of 71". A card holds a row for each API group: a tick before the name, the four
    cells View, Create, Edit and Delete, then the row's extra ticks. A row's name opens it in place, to its
    single permissions by column and then by tick, each its own tick box. Advanced, closed each time the
    page opens, shows each group's built-in permissions in grey, read only. public/assets/permissions.js
    does the half-ticked state, the cells, ticks, row ticks, All and None, the counts, opening a card and a
    row, Expand all, the search, Given only and Advanced's count of matches, in place.

    Without script every card and row is drawn open, every single permission is its own tick box and is sent
    as it is, the boxes of cells and ticks show the state at load, disabled, and Advanced still opens and
    closes, its blocks following it by a style rule. Every input that is sent is a single permission: its
    value is the key and its label that key's words, from the one permission object.

    `grid` is the PermissionGrid; `id` begins the component's own ids, one for each on a page; `mode` how the
    screen draws it (PermissionsMode: a form, the list of permissions, what a person holds, a key's page);
    `given` the keys given; `holds` what the maker holds, where a form gives no more than that, null where
    they may give anything; `limitedTo` the type of record a certification's reach is limited to (`area`,
    `program`), null for anything else; `unusable` what a key is given and can't use now; `aside` what the
    screen draws at the right of each single permission, by key (chips, sources, "Who has it"), text or
    markup the screen made; `advanced` whether the screen shows Advanced; `name` what a form sends the keys
    under, as a list; `closed` single permissions the screen draws disabled for a reason of its own, by key,
    each with its words; `level` the heading level of each area's title, 3 under a section's or a card's
    heading and 2 straight under the page's, with "Also" and a group's title one under it; `testid` names the
    component.

        <x-feature::permissions.permissions :grid="$grid" id="rolePermissions" :given="$role->permissions" :holds="$mine" :advanced="true" />
--}}
@props(['grid', 'id', 'mode' => \App\Support\Admin\Permissions\PermissionsMode::Form, 'given' => [], 'holds' => null, 'limitedTo' => null, 'unusable' => [], 'aside' => [], 'advanced' => false, 'name' => 'permissions', 'closed' => [], 'level' => 3, 'testid' => 'permissions'])
@use('App\Support\Admin\Permissions\PermissionsShown')
@php
    $shown = PermissionsShown::of($grid, $id, $mode, $given, $holds, $limitedTo, $unusable, $aside, $advanced, $name, $closed);
@endphp
<div {{ $attributes->class(['mh-perms', 'mh-perms--all' => $shown->allGiven()]) }} id="{{ $id }}" data-mh-perms data-mh-perms-mode="{{ $mode->value }}" data-mh-perms-some="{{ PermissionsShown::SOME }}" data-testid="{{ $testid }}">
    <x-feature::permissions.permissions.toolbar :shown="$shown" />
    @if ($grid->allPermissions() !== null)
        <x-feature::permissions.permissions.all :shown="$shown" :permission="$grid->allPermissions()" />
    @endif
    @foreach ($grid->cards() as $card)
        <x-feature::permissions.permissions.card :shown="$shown" :card="$card" :level="max(2, min(5, (int) $level))" />
    @endforeach
    <p class="mh-perms__legend" data-testid="{{ $testid }}Legend">
        @if ($mode === \App\Support\Admin\Permissions\PermissionsMode::Catalogue)
            <span><span class="mh-perms__mark mh-perms__mark--neutral" aria-hidden="true"></span> a permission</span>
        @else
            <span><span class="mh-perms__mark mh-perms__mark--all" aria-hidden="true"></span> all given</span>
            <span><span class="mh-perms__mark mh-perms__mark--some" aria-hidden="true"></span> some given</span>
            <span><span class="mh-perms__mark mh-perms__mark--none" aria-hidden="true"></span> none given</span>
            @if ($mode === \App\Support\Admin\Permissions\PermissionsMode::Key)
                <span><span class="mh-perms__mark mh-perms__mark--unusable" aria-hidden="true"></span> given, not usable now</span>
            @endif
        @endif
        <span><span class="mh-perms__dash" aria-hidden="true">&ndash;</span> no such action</span>
    </p>
</div>
