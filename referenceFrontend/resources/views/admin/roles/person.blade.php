{{--
    One person's roles (App\Http\Controllers\Admin\Roles\ShowPersonRoles): each holding with what it is
    limited to (admin.roles.holdingLimit, named from $limits) and its end, changed on its own form in a modal
    (admin.roles.change) or ended behind an "are you sure" box; what the person may do and which roles
    and certifications give it; and Give a role, which leads the page and opens its form in a modal (admin.roles.give).
    Giving, changing and ending are drawn disabled where the person may not change roles ($mayChange). What
    they hold ($given) is drawn in the permissions component ($grid), read only, with where each comes from
    at its right ($sources). Giving,
    changing and ending redraw the roles held and the permissions in place (ShowPersonRoles::HELD,
    public/assets/parts.js), each with its box where it has one and the dialog that confirms it is you.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php($title = $name.'\'s roles')
<x-notices.from every-refusal />
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        <script src="/assets/permissions.js?v={{ (int) filemtime(public_path('assets/permissions.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="$title" :back="route('admin.roles.people')" back-label="Find someone else">
        <x-slot:actions>
            <x-permitted-action operation="giveRole" label="Give a role" testid="giveRole">
                <a class="btn btn-primary" href="{{ route('admin.roles.giveForm', ['personId' => $personId]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Roles\ShowPersonRoles::HELD }}" data-testid="giveRole">Give a role</a>
            </x-permitted-action>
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
                                        <div class="text-secondary">Given {{ $moments->show($holding->givenAt) }}</div>
                                        <div class="text-secondary">Last used {{ $moments->show($holding->lastUsedAt, 'not used yet') }}</div>
                                        <div class="text-secondary" data-testid="roleEnds">{{ $holding->endsAt === null ? 'No end date' : 'Ends '.$moments->show($holding->endsAt) }}</div>
                                    </div>
                                    <div class="col-12 col-md-auto">
                                        <x-permitted-action operation="changeGivenRole" label="Change" testid="changeGivenRole">
                                            <a class="btn btn-outline-primary" href="{{ route('admin.roles.changeGivenForm', ['personId' => $personId, 'givenRoleId' => $holding->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Roles\ShowPersonRoles::HELD }}" data-testid="changeGivenRole">Change</a>
                                        </x-permitted-action>
                                    </div>
                                    <div class="col-12 col-md-auto">
                                        <x-permitted-action operation="endGivenRole" label="End it" testid="endRole">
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
        <div class="col-12">
            <x-card title="Permissions" id="mayTitle" part="mayList" testid="personPermissions">
                @if (array_intersect($given, $grid->keys()) === [])
                    <x-empty>No role gives them any permission.</x-empty>
                @else
                    <x-permissions :grid="$grid" id="personHeld" :mode="\App\Support\Admin\Permissions\PermissionsMode::Held" :given="$given" :aside="$sources" testid="personHeldPermissions" />
                @endif
            </x-card>
        </div>
    </div>
</x-layouts.admin>
