{{--
    One person's roles (App\Http\Controllers\Admin\Roles\ShowPersonRoles): each holding with its end,
    changed on its own form or ended behind an "are you sure" box; what the person may do and which role
    gives it; and Give a role, which leads the page and opens its form in a modal (admin.roles.give).
    Giving, changing and ending are drawn disabled where the person may not change roles ($mayChange):
    each holding's end is then drawn in a disabled fieldset. Each permission is
    named by $meanings, the catalogue's words by key, or by its key where the catalogue gave none. A refused change of one
    holding's end is marked on that holding's form alone. Giving, changing the end and ending redraw the
    roles held and the permissions in place (ShowPersonRoles::HELD, public/assets/parts.js), each with its
    box where it has one and the dialog that confirms it is you. Each holding's form carries the holding's
    version tag as the page read it, or, on the holding's form that came back, the one RecordTags gives.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
    $title = $name.'\'s roles';
    // The holding whose end was sent, when the form that came back is a holding's: its fault and what was
    // typed are drawn on that form.
    $sentHolding = old('holding');
    $sentHolding = is_string($sentHolding) ? $sentHolding : null;
    $endFault = $refused?->concerns('endsAt') === true ? $refused->fields['endsAt'] : null;
@endphp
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
                            @php($thisSent = $sentHolding === $holding->id)
                            <div class="list-group-item">
                                <div class="row align-items-start g-3">
                                    <div class="col-12 col-md">
                                        <a class="fw-bold" href="{{ route('admin.roles.show', ['roleId' => $holding->role->id]) }}">{{ $holding->role->name }}</a>
                                        <div class="text-secondary">Given {{ $moments->show($holding->givenAt) }}</div>
                                        <div class="text-secondary">Last used {{ $moments->show($holding->lastUsedAt, 'not used yet') }}</div>
                                    </div>
                                    <div class="col-12 col-md-auto">
                                        <form method="post" action="{{ route('admin.roles.changeGiven', ['personId' => $personId, 'givenRoleId' => $holding->id]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Roles\ShowPersonRoles::HELD }}">
                                            @csrf
                                            @method('PATCH')
                                            <input type="hidden" name="holding" value="{{ $holding->id }}">
                                            <x-record-tag :etag="$thisSent ? \App\Support\Admin\RecordTags::forForm(request(), null, $holding->etag) : $holding->etag" />
                                            <input type="hidden" name="endsAtShown" value="{{ $holding->endsAt?->format(DATE_ATOM) }}">
                                            <fieldset class="row g-2 align-items-end" {{ $mayChange ? '' : 'disabled' }}>
                                                <div class="col">
                                                    <label class="form-label" for="ends-{{ $holding->id }}">Ends</label>
                                                    <input type="datetime-local" @class(['form-control', 'is-invalid' => $thisSent && $endFault !== null]) id="ends-{{ $holding->id }}" name="endsAt" value="{{ $thisSent ? old('endsAt', '') : $moments->forField($holding->endsAt) }}" aria-describedby="ends-{{ $holding->id }}-hint ends-{{ $holding->id }}-error" data-testid="roleEnds">
                                                    <div class="form-hint" id="ends-{{ $holding->id }}-hint">Leave empty for no end date. Times are in {{ $moments->zone()->getName() }}.</div>
                                                    @if ($thisSent && $endFault !== null)
                                                        <div class="invalid-feedback d-block" id="ends-{{ $holding->id }}-error">{{ $endFault }}</div>
                                                    @endif
                                                </div>
                                                <div class="col-auto">
                                                    <x-permitted-action :when="$mayChange" label="Change the end" testid="changeRoleEnd">
                                                        <button type="submit" class="btn btn-outline-primary" data-testid="changeRoleEnd">Change the end</button>
                                                    </x-permitted-action>
                                                </div>
                                            </fieldset>
                                        </form>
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
                                    From
                                    @foreach ($permission->roles as $role)
                                        {{ $role->name }}@if (! $loop->last), @endif
                                    @endforeach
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
