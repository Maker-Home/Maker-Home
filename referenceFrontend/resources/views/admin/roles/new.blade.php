{{--
    The form that makes a role (App\Http\Controllers\Admin\Roles\ShowNewRole): the role's fields
    (admin.roles.fields) with $apart, the extra permissions the catalogue offers, and $needChoices, the
    certifications it may need. It is a form's own page
    (<x-modal-page>): the roles' list opens it in a modal, and it is a page of its own with script off.
    A refusal comes back here, drawn in the server's words with what was typed.
--}}
<x-layouts.admin title="New role" width="reading">
    <x-modal-page title="New role" id="newRole" testid="newRoleForm" save="Create the role"
                  :back="route('admin.roles.index')"
                  :action="route('admin.roles.create')"
                  :refusal="app(\App\Services\Admin\AdminFeedback::class)->refusal()">
        <x-slot:line>You may be asked to confirm it is you.</x-slot:line>
        @include('admin.roles.fields', ['role' => null, 'apart' => $apart, 'needChoices' => $needChoices])
    </x-modal-page>
</x-layouts.admin>
