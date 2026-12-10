{{--
    The catalogue of permissions (App\Http\Controllers\Admin\Roles\ListPermissions): every permission in
    the permissions component, read only ($grid), with a neutral mark where a permission is, Advanced shown,
    and "Who has it" at the right of each opened permission ($aside).
--}}
<x-layouts.admin title="Permissions">
    <x-slot:scripts>
        <script src="/assets/permissions.js?v={{ (int) filemtime(public_path('assets/permissions.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header part="tabHead" title="Permissions">
        A role, a certification and a key are given permissions one by one. Open a row to see each one and who has it.
    </x-page-header>
    @include('admin.roles.tabs')

    <x-tab-panel>
        <x-feature::permissions.permissions :grid="$grid" id="catalogue" :mode="\App\Support\Admin\Permissions\PermissionsMode::Catalogue" :aside="$aside" :advanced="true" :level="2" testid="permissions" />
    </x-tab-panel>
</x-layouts.admin>
