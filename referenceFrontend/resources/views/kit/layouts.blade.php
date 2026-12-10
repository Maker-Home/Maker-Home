{{--
    The kit's links to the page shown in each face's layout and to the overview in the kit's own shell in
    each area, the one shown marked. `shown` is the face (`public`, `portal`, `admin`) or the shell's area
    (`shell-public`, `shell-member`, `shell-admin`). `group` (App\Enums\KitGroup or ThemeGroup), where given, is the group
    whose page is shown: each face's link then leads to that group's page in that face, and each shell's
    to the overview in it.
--}}
@php
    $group ??= null;
    $face = static fn (?string $face): string => $group === null
        ? route('kit.components', $face === null ? [] : ['face' => $face])
        : route($group->routeName(), $group->routeParameters($face));
    $pages = [
        'public' => ['Public', $face(null)],
        'portal' => ['Portal', $face('portal')],
        'admin' => ['Admin', $face('admin')],
        'shell-public' => ['Public shell', route('kit.shell', ['area' => 'public'])],
        'shell-member' => ['Member shell', route('kit.shell', ['area' => 'member'])],
        'shell-admin' => ['Admin shell', route('kit.shell', ['area' => 'admin'])],
    ];
@endphp
<nav aria-label="Layouts" data-testid="componentLayouts">
    <ul class="nav nav-pills">
        @foreach ($pages as $key => [$label, $href])
            <li class="nav-item"><a @class(['nav-link', 'active' => $shown === $key]) href="{{ $href }}" @if ($shown === $key) aria-current="page" @endif>{{ $label }}</a></li>
        @endforeach
    </ul>
</nav>
