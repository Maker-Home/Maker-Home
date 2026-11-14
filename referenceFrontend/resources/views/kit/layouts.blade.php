{{--
    The component page's links to itself in each face's layout and in the kit's own shell in each area,
    the one shown marked. `shown` is the face (`public`, `portal`, `admin`) or the shell's area
    (`shell-public`, `shell-member`, `shell-admin`).
--}}
@php
    $pages = [
        'public' => ['Public', route('kit.components')],
        'portal' => ['Portal', route('kit.components', ['face' => 'portal'])],
        'admin' => ['Admin', route('kit.components', ['face' => 'admin'])],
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
