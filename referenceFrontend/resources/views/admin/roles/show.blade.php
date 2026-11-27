{{--
    One role (App\Http\Controllers\Admin\Roles\ShowRole): the first of who holds it ($holders) and their total,
    with See all in the card's head, which leads to Who has which role kept to the role, where its list's bar is; the form that changes it, sent
    first to the step that shows the change against the role as stored and whose powers it reaches
    (ReviewRoleChange), and retiring it, which leads the page behind an "are you sure" box. Where the
    person may not change roles ($mayChange), the form is drawn in a disabled fieldset, and its submit
    and Delete the role are drawn disabled. The change's form leads to its step, and Delete the role to
    the roles, so each is a page of its own. Delete the role carries the role's version tag as the page read
    it (App\Support\Admin\RecordTags). Above the form, the line of what the role needs: "Needs: {certifications}."
    or "Needs: nothing." (App\Support\Admin\Roles\RoleNeeds), and $needChoices, the certifications the
    form offers it, or the refusal of their read.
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
            <x-permitted-action operation="retireRole" label="Delete the role" testid="retireRole">
                <x-confirm-action id="retireRole" testid="retireRole" label="Delete the role" :title="'Delete '.$role->name.'?'" confirm="Delete" :action="route('admin.roles.retire', ['roleId' => $role->id])" method="delete" page :etag="\App\Support\Admin\RecordTags::forForm(request(), null, $role->etag)">
                    <p class="mb-0">It is kept in the history and can no longer be given to anyone. A role that someone still has cannot be deleted: end it for each person first. You may be asked to confirm it is you.</p>
                </x-confirm-action>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    <div class="row row-cards">
        <div class="col-12">
            <x-card title="Permissions" id="changeRoleTitle">
                <p data-testid="roleNeedsLine">{{ \App\Support\Admin\Roles\RoleNeeds::line($role->needsCertifications) }}</p>
                @include('admin.roles.form', ['role' => $role, 'grid' => $grid, 'chips' => $chips, 'needChoices' => $needChoices, 'mayChange' => $mayChange])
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
