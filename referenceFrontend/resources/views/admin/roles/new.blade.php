{{--
    The form that makes a role (App\Http\Controllers\Admin\Roles\ShowNewRole): the role's fields
    (admin.roles.fields) with $grid, the permissions, $chips, the roles that hold each, and $needChoices, the
    certifications it may need. It is a form's own page
    (<x-modal-page>): the roles' list opens it in a modal, and it is a page of its own with script off.
    A refusal comes back here, drawn in the server's words with what was typed.
--}}
<x-layouts.admin title="New role">
    <x-slot:scripts>
        <script src="/assets/permissions.js?v={{ (int) filemtime(public_path('assets/permissions.js')) }}" defer></script>
        <script src="/assets/pillsField.js?v={{ (int) filemtime(public_path('assets/pillsField.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page operation="createRole" title="New role" id="newRole" testid="newRoleForm" save="Create the role" width="full"
                  :back="route('admin.roles.index')"
                  :action="route('admin.roles.create')"
                  :refusal="app(\App\Services\Admin\AdminFeedback::class)->refusal()">
        <x-slot:line>You may be asked to confirm it is you.</x-slot:line>
        <div>
            @include('admin.roles.fields', ['form' => \App\Http\Controllers\Admin\Roles\CreateRole::FORM, 'role' => null, 'grid' => $grid, 'chips' => $chips, 'needChoices' => $needChoices, 'level' => 2])
        </div>
    </x-modal-page>
</x-layouts.admin>
