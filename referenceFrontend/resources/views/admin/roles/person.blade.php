{{--
    One person's roles (App\Http\Controllers\Admin\Roles\ShowPersonRoles): each holding with what it is
    limited to (admin.roles.holdingLimit, named from $limits) and its end, changed on its own form in a modal
    (admin.roles.change) or ended behind an "are you sure" box; what the person may do and which roles
    and certifications give it (admin.roles.sources); and Give a role, which leads the page and opens its form in a modal (admin.roles.give).
    Giving, changing and ending are drawn disabled where the person may not change roles ($mayChange). Each permission is
    named by $meanings, the catalogue's words by key, or by its key where the catalogue gave none. Giving,
    changing and ending redraw the roles held and the permissions in place (ShowPersonRoles::HELD,
    public/assets/parts.js), each with its box where it has one and the dialog that confirms it is you.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php($title = $name.'\'s roles')
<x-layouts.admin :title="$title">
    <x-page-header :title="$title" :back="route('admin.roles.people')" back-label="Find someone else">
        <x-slot:actions>
            <x-permitted-action :when="$mayChange" label="Give a role" testid="giveRole">
                <a class="btn btn-primary" href="{{ route('admin.roles.giveForm', ['personId' => $personId]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Roles\ShowPersonRoles::HELD }}" data-testid="giveRole">Give a role</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    <x-admin.flash />
    <div class="row row-cards">
        <div class="col-12 col-xl-7">
            <x-card title="Their roles" id="heldTitle" part="rolesHeld" testid="rolesHeld" flush>
                @if ($held === [])
                    <x-empty icon="user">No roles.</x-empty>
                @else
                    <div class="list-group list-group-flush">
                        @foreach ($held as $holding)
                            <div class="list-group-item">
                                <div class="row align-items-start g-3">
                                    <div class="col-12 col-md">
                                        <a class="fw-bold" href="{{ route('admin.roles.show', ['roleId' => $holding->role->id]) }}">{{ $holding->role->name }}</a>
                                        @include('admin.roles.holdingLimit', ['holding' => $holding, 'limits' => $limits])
                                        <div class="text-secondary">Given {{ $moments->show($holding->givenAt) }}</div>
                                        <div class="text-secondary">Last used {{ $moments->show($holding->lastUsedAt, 'not used yet') }}</div>
                                        <div class="text-secondary" data-testid="roleEnds">{{ $holding->endsAt === null ? 'No end date' : 'Ends '.$moments->show($holding->endsAt) }}</div>
                                    </div>
                                    <div class="col-12 col-md-auto">
                                        <x-permitted-action :when="$mayChange" label="Change" testid="changeGivenRole">
                                            <a class="btn btn-outline-primary" href="{{ route('admin.roles.changeGivenForm', ['personId' => $personId, 'givenRoleId' => $holding->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Roles\ShowPersonRoles::HELD }}" data-testid="changeGivenRole">Change</a>
                                        </x-permitted-action>
                                    </div>
                                    <div class="col-12 col-md-auto">
                                        <x-permitted-action :when="$mayChange" label="End it" testid="endRole">
                                            <x-confirm-action :id="'end-'.$holding->id" testid="endRole" label="End it" :title="'End '.$holding->role->name.' for '.$holding->person->name.'?'" confirm="End the role" :action="route('admin.roles.endGiven', ['personId' => $personId, 'givenRoleId' => $holding->id])" method="delete" :target="\App\Http\Controllers\Admin\Roles\ShowPersonRoles::HELD">
                                                <p class="mb-0">The person loses what this role lets them do right away. You may be asked to confirm it is you.</p>
                                            </x-confirm-action>
                                        </x-permitted-action>
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </x-card>
        </div>
        <div class="col-12 col-xl-5">
            <x-card title="Permissions" id="mayTitle" part="mayList" testid="personPermissions" flush>
                @if ($permissions->items === [])
                    <x-empty>No role gives them any permission.</x-empty>
                @else
                    <div class="list-group list-group-flush">
                        @foreach ($permissions->items as $permission)
                            <div class="list-group-item">
                                {{ $meanings[$permission->permission] ?? $permission->permission }}
                                <div class="text-secondary">
                                    From @include('admin.roles.sources', ['roles' => $permission->roles, 'certifications' => $permission->certifications])
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
                <x-admin.pager target="mayList" :cursor="$permissions->nextCursor" name="permissionsCursor" label="Pages of the permissions" :footer="true" />
            </x-card>
        </div>
    </div>
</x-layouts.admin>
