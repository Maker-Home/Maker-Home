{{--
    One role (App\Http\Controllers\Admin\Roles\ShowRole), read-only: what its form holds, in its order, its
    name, its permissions in the permissions component ($grid, held, with Advanced and the other roles that
    hold each, $chips) and the line of what it needs: "Needs: {certifications}." or "Needs: nothing."
    (App\Support\Admin\Roles\RoleNeeds); then the first of who holds it ($holders) and their total, with See
    all in the card's head, which leads to Who has which role kept to the role, where its list's bar is. In
    the head, Edit, which leads to the form that changes it (admin.roles.edit), a page of its own, since its
    save is a step of a flow, and Delete the role, which leads to the roles behind an "are you sure" box and
    carries the role's version tag as the page read it (App\Support\Admin\RecordTags). Each is drawn disabled
    for a person who may not make its call.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
<x-notices.from every-refusal />
<x-layouts.admin :title="$role->name">
    <x-slot:scripts>
        <script src="/assets/permissions.js?v={{ (int) filemtime(public_path('assets/permissions.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="$role->name" :back="route('admin.roles.index')" back-label="Roles">
        Created {{ $moments->show($role->createdAt) }}. Last updated {{ $moments->show($role->updatedAt) }}.
        <x-slot:actions>
            <x-button variant="primary" :href="route('admin.roles.edit', ['roleId' => $role->id])" operation="changeRole" testid="editRole">Edit</x-button>
            <x-permitted-action operation="retireRole" label="Delete the role" testid="retireRole">
                <x-confirm-action id="retireRole" testid="retireRole" label="Delete the role" :title="'Delete '.$role->name.'?'" confirm="Delete" :action="route('admin.roles.retire', ['roleId' => $role->id])" method="delete" page :etag="\App\Support\Admin\RecordTags::forForm(request(), null, $role->etag)">
                    <p class="mb-0">It is kept in the history and can no longer be given to anyone. A role that someone still has cannot be deleted: end it for each person first. You may be asked to confirm it is you.</p>
                </x-confirm-action>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    <div class="row row-cards">
        <div class="col-12">
            <x-card title="Role" id="roleTitle" testid="roleRead">
                <dl>
                    <dt>Name</dt>
                    <dd data-testid="roleName">{{ $role->name }}</dd>
                </dl>
                <x-permissions :grid="$grid" id="rolePermissions" :mode="\App\Support\Admin\Permissions\PermissionsMode::Held" :given="$role->permissions" :aside="$chips" :advanced="true" testid="rolePermissions" class="mb-3" />
                <p class="mb-0" data-testid="roleNeedsLine">{{ \App\Support\Admin\Roles\RoleNeeds::line($role->needsCertifications) }}</p>
            </x-card>
        </div>
        <div class="col-12">
            <x-card title="Who has this role" id="holdersTitle" testid="roleHolders" flush :href="route('admin.roles.holdings', [\App\Http\Controllers\Admin\Roles\GivenRolesList::ROLE => $role->id])">
                @if ($holders->items === [])
                    <x-empty icon="user">Nobody has this role.</x-empty>
                @else
                    <x-table label="Who has the role" :headings="['Person', 'Ends', 'Last used']">
                        @foreach ($holders->items as $holding)
                            <tr>
                                <td><a href="{{ route('admin.roles.person', ['personId' => $holding->person->id]) }}">{{ $holding->person->name }}</a></td>
                                <td>{{ $moments->show($holding->endsAt, 'No end date') }}</td>
                                <td>{{ $moments->show($holding->lastUsedAt, 'Not used yet') }}</td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                @php($total = \App\Support\Admin\Lists\ListTotal::words(count($holders->items), $holders->totalSize, $holders->totalSizeIsMore))
                @if ($total !== null)
                    <div class="card-footer text-end"><span class="text-secondary small" data-testid="listTotal">{{ $total }}</span></div>
                @endif
            </x-card>
        </div>
    </div>
</x-layouts.admin>
