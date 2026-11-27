{{--
    The page that changes a role (App\Http\Controllers\Admin\Roles\ShowRole::edit(), PRM-3, PRM-7): the
    role's one form (admin.roles.form), with $role, $grid, $chips, $needChoices and $mayChange, sent to the
    step that shows the change beside the role as stored and who it reaches, and saved from there. Its save
    is a step of a flow, so it is a page of its own and never a modal; Edit on the role's page leads here,
    and Cancel leads back.
--}}
<x-notices.from every-refusal />
<x-layouts.admin :title="'Edit '.$role->name">
    <x-slot:scripts>
        <script src="/assets/permissions.js?v={{ (int) filemtime(public_path('assets/permissions.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="'Edit '.$role->name" :back="route('admin.roles.show', ['roleId' => $role->id])" :back-label="$role->name" />
    <x-card title="Role" id="changeRoleTitle">
        @include('admin.roles.form', ['role' => $role, 'grid' => $grid, 'chips' => $chips, 'needChoices' => $needChoices, 'mayChange' => $mayChange])
    </x-card>
</x-layouts.admin>
