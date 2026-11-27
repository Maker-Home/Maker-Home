{{--
    The form that changes a role, on the page that changes it (admin.roles.edit, docs/design.md PRM-3, PRM-7): the role's fields
    (admin.roles.fields), sent to the step that shows the change beside the role as stored and who it
    reaches, and saved from there. It stays on the page and is never a modal, since that step is a page
    of its own, which the dialog that confirms it is you is drawn over. Included with $role, $grid, $chips, $needChoices and
    $mayChange: where the person may not change roles, the fields are drawn in a disabled fieldset and
    the submit is drawn disabled.
--}}
<form method="post" action="{{ route('admin.roles.review', ['roleId' => $role->id]) }}" novalidate data-mh-page data-testid="roleForm" id="roleForm">
    @csrf
    <fieldset {{ $mayChange ? '' : 'disabled' }}>
        @include('admin.roles.fields', ['role' => $role, 'grid' => $grid, 'chips' => $chips, 'needChoices' => $needChoices])
        <p class="form-hint">The next page shows what will change and who it affects. Nothing is saved until you save it there. You may be asked to confirm it is you.</p>
        <x-permitted-action operation="changeRole|createRole" label="Review the change" testid="reviewRoleChange">
            <button type="submit" class="btn btn-primary" data-testid="reviewRoleChange">Review the change</button>
        </x-permitted-action>
    </fieldset>
</form>
