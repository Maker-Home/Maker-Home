{{--
    The form that changes a role, on the role's own page (docs/design.md PRM-3, PRM-7): the role's fields
    (admin.roles.fields), sent to the step that shows the change beside the role as stored and who it
    reaches, and saved from there. It stays on the page and is never a modal, since that step is a page
    of its own, which the dialog that confirms it is you is drawn over. Included with $role and $apart.
--}}
<form method="post" action="{{ route('admin.roles.review', ['roleId' => $role->id]) }}" novalidate data-testid="roleForm" id="roleForm">
    @csrf
    @include('admin.roles.fields', ['role' => $role, 'apart' => $apart])
    <p class="form-hint">The next page shows what will change and who it affects. Nothing is saved until you save it there. You may be asked to confirm it is you.</p>
    <button type="submit" class="btn btn-primary">Review the change</button>
</form>
