{{--
    One person's roles (App\Http\Controllers\Admin\Roles\ShowPersonRoles): each holding with its end,
    changed or ended behind a dialog; what the person may do and which role gives it; and giving a role.
    A refused change of one holding's end is marked on that holding's form, never on the Give form.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
    $refused = $refused instanceof \App\Support\Api\ShownRefusal ? $refused : null;
    $title = $name === null ? 'A person\'s roles' : $name.'\'s roles';
    // The holding whose end was sent, when the form that came back is a holding's: its fault and what was
    // typed are drawn on that form, and the Give form is drawn as it stands.
    $sentHolding = old('holding');
    $sentHolding = is_string($sentHolding) ? $sentHolding : null;
    $endFault = $refused?->concerns('endsAt') === true ? $refused->fields['endsAt'] : null;
@endphp
<x-layouts.admin :title="$title">
    <div class="page-header d-print-none">
        <h1 class="page-title">{{ $title }}</h1>
    </div>
    <x-admin.flash />
    <div class="row row-cards">
        <div class="col-12 col-lg-7">
            <section class="card" aria-labelledby="heldTitle" data-testid="rolesHeld">
                <div class="card-header"><h2 class="card-title" id="heldTitle">Roles held</h2></div>
                <div class="list-group list-group-flush">
                    @forelse ($held->items as $holding)
                        <div class="list-group-item">
                            <div class="row align-items-center g-2">
                                <div class="col-12 col-md">
                                    <a href="{{ route('admin.roles.show', ['roleId' => $holding->role->id]) }}">{{ $holding->role->name }}</a>
                                    <div class="text-secondary">Given {{ $moments->show($holding->givenAt) }}; last used {{ $moments->show($holding->lastUsedAt) }}</div>
                                </div>
                                <div class="col-12 col-md-auto">
                                    <form method="post" action="{{ route('admin.roles.changeGiven', ['personId' => $personId, 'givenRoleId' => $holding->id]) }}" class="row g-2 align-items-end">
                                        @csrf
                                        @method('PATCH')
                                        <input type="hidden" name="holding" value="{{ $holding->id }}">
                                        <input type="hidden" name="endsAtShown" value="{{ $holding->endsAt?->format(DATE_ATOM) }}">
                                        @php($thisSent = $sentHolding === $holding->id)
                                        <div class="col">
                                            <label class="form-label" for="ends-{{ $holding->id }}">Ends</label>
                                            <input type="datetime-local" @class(['form-control', 'is-invalid' => $thisSent && $endFault !== null]) id="ends-{{ $holding->id }}" name="endsAt" value="{{ $thisSent ? old('endsAt', '') : $moments->forField($holding->endsAt) }}" aria-describedby="ends-{{ $holding->id }}-hint ends-{{ $holding->id }}-error">
                                            <div class="form-hint" id="ends-{{ $holding->id }}-hint">Empty for no end. Times are in {{ $moments->zone()->getName() }}.</div>
                                            @if ($thisSent && $endFault !== null)
                                                <div class="invalid-feedback d-block" id="ends-{{ $holding->id }}-error">{{ $endFault }}</div>
                                            @endif
                                        </div>
                                        <div class="col-auto"><button type="submit" class="btn btn-outline-primary">Change the end</button></div>
                                    </form>
                                </div>
                                <div class="col-12 col-md-auto">
                                    <button type="button" class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#end-{{ $holding->id }}">End it</button>
                                </div>
                            </div>
                        </div>
                        <div class="modal modal-blur fade" id="end-{{ $holding->id }}" tabindex="-1" aria-labelledby="end-{{ $holding->id }}-title" aria-hidden="true">
                            <div class="modal-dialog modal-dialog-centered" role="document">
                                <div class="modal-content">
                                    <form method="post" action="{{ route('admin.roles.endGiven', ['personId' => $personId, 'givenRoleId' => $holding->id]) }}">
                                        @csrf
                                        @method('DELETE')
                                        <div class="modal-header">
                                            <h2 class="modal-title h3" id="end-{{ $holding->id }}-title">End {{ $holding->role->name }} for {{ $holding->person->name }}?</h2>
                                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                        </div>
                                        <div class="modal-body">The role's powers stop at the person's next request. You will be asked to prove it is you again.</div>
                                        <div class="modal-footer">
                                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Keep it</button>
                                            <button type="submit" class="btn btn-danger">End the role</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    @empty
                        <div class="list-group-item">No roles.</div>
                    @endforelse
                </div>
                <div class="card-footer"><x-admin.pager :cursor="$held->nextCursor" label="Pages of the roles held" /></div>
            </section>
        </div>
        <div class="col-12 col-lg-5">
            <section class="card mb-3" aria-labelledby="giveTitle">
                <div class="card-header"><h2 class="card-title" id="giveTitle">Give a role</h2></div>
                <div class="card-body">
                    <form method="post" action="{{ route('admin.roles.give', ['personId' => $personId]) }}" novalidate data-testid="giveRoleForm">
                        @csrf
                        <div class="mb-3">
                            <label class="form-label required" for="giveRoleId">Role</label>
                            <select @class(['form-select', 'is-invalid' => $refused?->concerns('roleId')]) id="giveRoleId" name="roleId" required aria-describedby="giveRoleIdError">
                                <option value="">Choose a role</option>
                                @foreach ($roles as $role)
                                    <option value="{{ $role->id }}" @selected($sentHolding === null && old('roleId') === $role->id)>{{ $role->name }}</option>
                                @endforeach
                            </select>
                            <x-admin.field-error field="roleId" id="giveRoleIdError" />
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="giveEndsAt">Ends</label>
                            <input type="datetime-local" @class(['form-control', 'is-invalid' => $sentHolding === null && $endFault !== null]) id="giveEndsAt" name="endsAt" value="{{ $sentHolding === null ? old('endsAt', '') : '' }}" aria-describedby="giveEndsAtHint giveEndsAtError">
                            <div class="form-hint" id="giveEndsAtHint">Leave it empty for a role held until it is ended. Times are in {{ $moments->zone()->getName() }}.</div>
                            @if ($sentHolding === null && $endFault !== null)
                                <div class="invalid-feedback d-block" id="giveEndsAtError">{{ $endFault }}</div>
                            @endif
                        </div>
                        <p class="form-hint">Giving a role asks you to prove it is you again. Its powers start once the person has set up a second factor.</p>
                        <button type="submit" class="btn btn-primary">Give the role</button>
                    </form>
                </div>
            </section>
            <section class="card" aria-labelledby="mayTitle" data-testid="personPermissions">
                <div class="card-header"><h2 class="card-title" id="mayTitle">What they may do</h2></div>
                <div class="list-group list-group-flush">
                    @forelse ($permissions->items as $permission)
                        <div class="list-group-item">
                            <code>{{ $permission->permission }}</code>
                            <div class="text-secondary">
                                @foreach ($permission->roles as $role)
                                    {{ $role->name }}@if (! $loop->last), @endif
                                @endforeach
                            </div>
                        </div>
                    @empty
                        <div class="list-group-item">Nothing a role gives.</div>
                    @endforelse
                </div>
                <div class="card-footer"><x-admin.pager :cursor="$permissions->nextCursor" name="permissionsCursor" label="Pages of what they may do" /></div>
            </section>
        </div>
    </div>
</x-layouts.admin>
