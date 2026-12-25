{{--
    The form that makes a role (PRM-3, PRM-7), a page of its own that the list of roles opens in a modal. A
    refusal comes back here in the server's words with what was typed. The form carries $idempotencyKey, so a
    second press makes one role.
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
        <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <div>
            @include('admin.roles.fields', ['form' => \App\Http\Controllers\Admin\Roles\CreateRole::FORM, 'role' => null, 'grid' => $grid, 'chips' => $chips, 'needChoices' => $needChoices, 'level' => 2])
        </div>
    </x-modal-page>
</x-layouts.admin>
