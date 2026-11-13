{{--
    The admin screens' layout: the kit's page shell with a menu down the side on a desktop, folded into a
    top bar on a phone (docs/design.md section 13). The menu is $menu, which the service providers feed
    (App\Support\Admin\AdminMenu); a screen never edits this file to add itself.
--}}
@props(['title'])
<x-layouts.page :title="$title">
    <x-slot:navigation>
        <aside class="navbar navbar-vertical navbar-expand-lg" data-testid="adminNavigation" aria-label="Admin screens">
            <div class="container-fluid">
                <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#adminMenu"
                        aria-controls="adminMenu" aria-expanded="false" aria-label="Show the menu">
                    <span class="navbar-toggler-icon"></span>
                </button>
                <a class="navbar-brand" href="{{ route('admin.home') }}">MakerHome admin</a>
                <div class="collapse navbar-collapse" id="adminMenu">
                    <ul class="navbar-nav pt-lg-3">
                        @foreach ($menu as $entry)
                            <li @class(['nav-item', 'active' => request()->routeIs($entry->routeName)])>
                                <a class="nav-link" href="{{ route($entry->routeName) }}" @if (request()->routeIs($entry->routeName)) aria-current="page" @endif>
                                    <span class="nav-link-title">{{ $entry->label }}</span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                    <form method="post" action="{{ route('signOut') }}" class="mt-auto p-3">
                        @csrf
                        <button type="submit" class="btn btn-outline-secondary w-100">
                            <x-icon name="logout" />
                            Sign out
                        </button>
                    </form>
                </div>
            </div>
        </aside>
    </x-slot:navigation>
    {{ $slot }}
</x-layouts.page>
