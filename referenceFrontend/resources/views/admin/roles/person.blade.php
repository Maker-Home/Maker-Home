{{--
    One person's roles (PRM-4, PRM-5, PRM-6, PRM-7, PRM-8): each holding with its limit and its end, with Edit
    and End it; what the person may do, read only, with where each permission comes from; and Give a role.
    Giving, changing and ending redraw the roles held and the permissions in place and are drawn disabled where
    the person may not change roles; a refused End it is drawn under its holding, or by the page's notice where
    the holding is gone from the page.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
<x-notices.from every-refusal />
@php($title = $name.'\'s roles')
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        <script src="/assets/permissions.js?v={{ (int) filemtime(public_path('assets/permissions.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="$title" :back="route('admin.roles.people')" back-label="Find someone else">
        <x-slot:actions>
            <x-button variant="primary" :href="route('admin.roles.giveForm', ['personId' => $personId])" modal :target="\App\Http\Controllers\Admin\Roles\ShowPersonRoles::HELD" testid="grantRole" operation="grantRole">Give a role</x-button>
        </x-slot:actions>
    </x-page-header>
    <div class="row row-cards">
        <div class="col-12">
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
                                        <div class="text-secondary">Given {{ $moments->show($holding->grantedAt) }}</div>
                                        <div class="text-secondary">Last used {{ $moments->show($holding->lastUsedAt, 'not used yet') }}</div>
                                        <div class="text-secondary" data-testid="roleEnds">{{ $holding->endsAt === null ? 'No end date' : 'Ends '.$moments->show($holding->endsAt) }}</div>
                                    </div>
                                    <div class="col-12 col-md-auto">
                                        <x-button :href="route('admin.roles.changeGivenForm', ['personId' => $personId, 'roleGrantId' => $holding->id])" modal :target="\App\Http\Controllers\Admin\Roles\ShowPersonRoles::HELD" testid="changeRoleGrant" operation="changeRoleGrant">Edit</x-button>
                                    </div>
                                    <div class="col-12 col-md-auto">
                                        <x-permitted-action operation="endRoleGrant" label="End it" testid="endRole">
                                            <x-confirm-action :id="'end-'.$holding->id" testid="endRole" label="End it" :title="'End '.$holding->role->name.' for '.$holding->person->name.'?'" confirm="End the role" :action="route('admin.roles.endGiven', ['personId' => $personId, 'roleGrantId' => $holding->id])" method="delete" :target="\App\Http\Controllers\Admin\Roles\ShowPersonRoles::HELD">
                                                <p class="mb-0">The person loses what this role lets them do right away. You may be asked to confirm it is you.</p>
                                            </x-confirm-action>
                                        </x-permitted-action>
                                    </div>
                                </div>
                                @if ($faults->refusalFor(\App\Http\Controllers\Admin\Roles\ShowPersonRoles::endForm($holding->id)) !== null)
                                    <div class="mt-2" data-testid="endRoleRefused">@include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Roles\ShowPersonRoles::endForm($holding->id)])</div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif
            </x-card>
        </div>
        <div class="col-12">
            <x-card title="Permissions" id="mayTitle" part="mayList" testid="personPermissions" subtitle="Read only: what their roles give them. A role's permissions are changed on the role's page.">
                @if (array_intersect($given, $grid->keys()) === [])
                    <x-empty>No role gives them any permission.</x-empty>
                @else
                    <x-feature::permissions.permissions :grid="$grid" id="personHeld" :mode="\App\Support\Admin\Permissions\PermissionsMode::Held" :given="$given" :aside="$sources" testid="personHeldPermissions" />
                @endif
            </x-card>
        </div>
    </div>
</x-layouts.admin>
