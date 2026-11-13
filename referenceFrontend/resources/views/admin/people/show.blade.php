{{--
    One person's page (App\Http\Controllers\Admin\People\ShowPerson, ADM-2). Only the fields the API
    answered are shown: the client reads a field the caller may not see as null, so a group of fields is
    shown when the field of that group the API always sends with it is there (contactPoints for the
    contact details, secondFactorSetUp for the sign-in, suspended for the account, createdAt for the
    admin's). Each part beside the record is null when the person may not see it, a ShownRefusal when
    the API refused it, and otherwise the API's answer. $may holds each permission the person has.
--}}
@use('App\Support\Admin\Words')
@use('App\Support\Api\ShownRefusal')
@php
    $profile = $person->contactPoints !== null;
    $pageQuery = static fn (string $part, ?string $cursor): array => array_filter([
        'personId' => $person->id,
        ...array_combine(array_values(\App\Http\Controllers\Admin\People\ShowPerson::CURSORS), array_values($cursors)),
        \App\Http\Controllers\Admin\People\ShowPerson::CURSORS[$part] => $cursor,
    ], static fn (?string $value): bool => $value !== null);
    $standingBadge = static fn (\BackedEnum|string $standing): string => match ($standing instanceof \BackedEnum ? $standing->value : $standing) {
        'good' => 'bg-success-lt',
        'grace', 'pending', 'paused' => 'bg-warning-lt',
        'lapsed', 'suspended' => 'bg-danger-lt',
        default => 'bg-secondary-lt',
    };
    $mayMerge = $may['members.person.merge'] || $may['members.person.mergeWithSignIn'];
@endphp
<x-layouts.admin :title="$person->name">
    <div class="page-header d-print-none">
        <div class="row align-items-center g-2">
            <div class="col">
                <div class="page-pretitle"><a href="{{ route('admin.people.index') }}">People</a></div>
                <h1 class="page-title" data-testid="personName">{{ $person->name }}</h1>
            </div>
            @if ($person->suspended === true)
                <div class="col-auto"><span class="badge bg-danger-lt" data-testid="suspendedBadge">Suspended</span></div>
            @endif
        </div>
    </div>

    @include('admin.shared.done')
    @if ($looksLike !== [])
        <div class="alert alert-warning" role="status" data-testid="looksLike">
            <h2 class="alert-title h4">This person looks like someone already on record</h2>
            <ul class="mb-0">
                @foreach ($looksLike as $other)
                    <li>
                        <a href="{{ route('admin.people.show', ['personId' => $other->id]) }}">{{ $other->name }}</a>
                        @if ($mayMerge)
                            · <a href="{{ route('admin.people.merge', ['personId' => $other->id, 'mergedPersonId' => $person->id]) }}">Review a merge</a>
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="row row-cards">
        <div class="col-12 col-lg-6">
            <section class="card" aria-labelledby="recordTitle" data-testid="record">
                <div class="card-header"><h2 class="card-title" id="recordTitle">Record</h2></div>
                <div class="card-body">
                    <dl class="row mb-0">
                        @if ($profile)
                            <dt class="col-5">Email for messages</dt><dd class="col-7" data-testid="email">{{ $person->email ?? '—' }}</dd>
                            <dt class="col-5">Phone</dt><dd class="col-7">{{ $person->phone ?? '—' }}</dd>
                            <dt class="col-5">Postal address</dt>
                            <dd class="col-7">
                                @if ($person->postalAddress === null)
                                    —
                                @else
                                    @foreach ($person->postalAddress->lines as $line){{ $line }}<br>@endforeach
                                    {{ $person->postalAddress->city }}, {{ $person->postalAddress->region }} {{ $person->postalAddress->postalCode }}<br>
                                    {{ $person->postalAddress->country }}
                                @endif
                            </dd>
                            <dt class="col-5">Emergency contact</dt>
                            <dd class="col-7">
                                @if ($person->emergencyContact === null)
                                    —
                                @else
                                    {{ $person->emergencyContact->name }}, {{ $person->emergencyContact->phone }}@if (is_string($person->emergencyContact->relationship)), {{ $person->emergencyContact->relationship }}@endif
                                @endif
                            </dd>
                            <dt class="col-5">Reached by</dt>
                            <dd class="col-7">
                                @forelse ($person->contactPoints as $point)
                                    <div>
                                        {{ Words::of($point->channel) }}: {{ $point->address }}
                                        @if ($point->working)
                                            <span class="badge bg-success-lt">Works</span>
                                        @else
                                            <span class="badge bg-danger-lt">Does not work{{ $point->notWorkingReason !== null ? ': '.Words::of($point->notWorkingReason) : '' }}</span>
                                        @endif
                                    </div>
                                @empty
                                    Nothing
                                @endforelse
                            </dd>
                        @endif
                        @if ($person->dateOfBirth !== null)
                            <dt class="col-5">Date of birth</dt><dd class="col-7" data-testid="dateOfBirth">{{ $person->dateOfBirth }}</dd>
                        @endif
                        @if ($person->secondFactorSetUp !== null)
                            <dt class="col-5">Signs in with</dt><dd class="col-7">{{ $person->signInAddress ?? 'No sign-in' }}</dd>
                            <dt class="col-5">Second factor</dt><dd class="col-7">{{ $person->secondFactorSetUp ? 'Set up' : 'Not set up' }}</dd>
                        @endif
                        @if ($person->suspended !== null)
                            <dt class="col-5">Suspended</dt><dd class="col-7" data-testid="suspended">{{ $person->suspended ? 'Yes' : 'No' }}</dd>
                        @endif
                        @if ($person->suspension !== null)
                            <dt class="col-5">Why</dt><dd class="col-7" data-testid="suspensionReason">{{ $person->suspension->reason }}</dd>
                            <dt class="col-5">Since</dt><dd class="col-7">{{ Words::moment($person->suspension->suspendedAt) }}</dd>
                            <dt class="col-5">By</dt><dd class="col-7"><a href="{{ route('admin.people.show', ['personId' => $person->suspension->suspendedByPersonId]) }}">Who suspended them</a></dd>
                        @endif
                        @if ($person->createdAt !== null)
                            <dt class="col-5">On record since</dt><dd class="col-7">{{ Words::moment($person->createdAt) }}</dd>
                            <dt class="col-5">Last changed</dt><dd class="col-7">{{ Words::moment($person->updatedAt) }}</dd>
                        @endif
                    </dl>
                </div>
            </section>
        </div>

        @if ($profile && $may['members.person.update'])
            <div class="col-12 col-lg-6">
                <section class="card" aria-labelledby="detailsTitle" data-testid="detailsForm">
                    <div class="card-header"><h2 class="card-title" id="detailsTitle">Contact details</h2></div>
                    <div class="card-body">
                        @include('admin.shared.formRefusal', ['form' => 'details'])
                        @if ($person->inChargeElsewhere === true)
                            <div class="alert alert-info" role="status" data-testid="inChargeElsewhere">
                                The import source is in charge of this person's contact details, so they are read-only here until that changes.
                            </div>
                        @endif
                        <form method="post" action="{{ route('admin.people.details', ['personId' => $person->id]) }}">
                            @csrf
                            <fieldset @disabled($person->inChargeElsewhere === true)>
                                <legend class="visually-hidden">Contact details</legend>
                                @include('admin.people.detailsFields', ['form' => 'details'])
                                @if ($person->inChargeElsewhere !== true)
                                    <button type="submit" class="btn btn-primary">Save the details</button>
                                @endif
                            </fieldset>
                        </form>
                    </div>
                </section>
            </div>
        @endif

        @if ($may['members.person.correct'])
            <div class="col-12 col-lg-6">
                <section class="card" aria-labelledby="correctTitle" data-testid="correctForms">
                    <div class="card-header"><h2 class="card-title" id="correctTitle">Name and date of birth</h2></div>
                    <div class="card-body">
                        @include('admin.shared.formRefusal', ['form' => 'name'])
                        <form method="post" action="{{ route('admin.people.name', ['personId' => $person->id]) }}" class="mb-4">
                            @csrf
                            @include('admin.shared.field', ['form' => 'name', 'field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off', 'value' => $person->name])
                            <button type="submit" class="btn btn-primary">Change the name</button>
                        </form>
                        @include('admin.shared.formRefusal', ['form' => 'dateOfBirth'])
                        <form method="post" action="{{ route('admin.people.dateOfBirth', ['personId' => $person->id]) }}">
                            @csrf
                            @include('admin.shared.field', ['form' => 'dateOfBirth', 'field' => 'dateOfBirth', 'name' => 'dateOfBirth', 'label' => 'Date of birth', 'type' => 'date', 'autocomplete' => 'off', 'hint' => 'Left empty, none is on record.', 'value' => $person->dateOfBirth ?? ''])
                            <button type="submit" class="btn btn-primary">Change the date of birth</button>
                        </form>
                    </div>
                </section>
            </div>
        @endif

        @if ($may['members.person.suspend'] && $person->suspended !== null)
            <div class="col-12 col-lg-6">
                <section class="card" aria-labelledby="suspensionTitle" data-testid="suspensionForm">
                    <div class="card-header"><h2 class="card-title" id="suspensionTitle">Suspension</h2></div>
                    <div class="card-body">
                        @include('admin.shared.formRefusal', ['form' => 'suspend'])
                        @include('admin.shared.formRefusal', ['form' => 'reinstate'])
                        @if ($person->suspended)
                            <p>Lifting the suspension gives back whatever standing the recorded facts give. You will be asked to prove it is you.</p>
                            <form method="post" action="{{ route('admin.people.reinstate', ['personId' => $person->id]) }}">
                                @csrf
                                <button type="submit" class="btn btn-primary">Lift the suspension</button>
                            </form>
                        @else
                            <p>A suspension takes effect at once: every sign-in session of the person ends. You will be asked to prove it is you.</p>
                            <form method="post" action="{{ route('admin.people.suspend', ['personId' => $person->id]) }}">
                                @csrf
                                @include('admin.shared.field', ['form' => 'suspend', 'field' => 'reason', 'name' => 'reason', 'label' => 'Why', 'type' => 'textarea', 'required' => true, 'value' => ''])
                                <button type="submit" class="btn btn-danger">Suspend</button>
                            </form>
                        @endif
                    </div>
                </section>
            </div>
        @endif

        @if ($person->guardians !== null && $person->guardianOf !== null)
            <div class="col-12 col-lg-6">
                <section class="card" aria-labelledby="guardiansTitle" data-testid="guardians">
                    <div class="card-header"><h2 class="card-title" id="guardiansTitle">Guardians</h2></div>
                    <div class="card-body">
                        @include('admin.shared.formRefusal', ['form' => 'guardians'])
                        @if ($person->guardians === [])
                            <p>No guardian is on record.</p>
                        @else
                            <ul class="list-unstyled">
                                @foreach ($person->guardians as $guardian)
                                    <li class="d-flex flex-wrap align-items-center gap-2 mb-2">
                                        <a href="{{ route('admin.people.show', ['personId' => $guardian->id]) }}">{{ $guardian->name }}</a>
                                        @if ($may['members.guardian.manage'])
                                            <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#removeGuardian-{{ $guardian->id }}">Remove</button>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                        @if ($person->guardianOf !== [])
                            <h3 class="h4">Guardian of</h3>
                            <ul>
                                @foreach ($person->guardianOf as $child)
                                    <li><a href="{{ route('admin.people.show', ['personId' => $child->id]) }}">{{ $child->name }}</a></li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                </section>
            </div>
        @endif

        @if ($may['members.person.list'] && ($may['members.guardian.manage'] || $mayMerge))
            <div class="col-12 col-lg-6">
                <section class="card" aria-labelledby="findTitle" data-testid="findPerson">
                    <div class="card-header"><h2 class="card-title" id="findTitle">Find another record</h2></div>
                    <div class="card-body">
                        <p>To add a guardian, or to merge a record into this one.</p>
                        <form method="get" action="{{ route('admin.people.show', ['personId' => $person->id]) }}" class="mb-3">
                            <label class="form-label" for="find">Name or email</label>
                            <div class="input-group">
                                <input type="search" class="form-control" id="find" name="find" value="{{ $find ?? '' }}" autocomplete="off">
                                <button type="submit" class="btn btn-secondary">Find</button>
                            </div>
                        </form>
                        @if ($found instanceof ShownRefusal)
                            <x-refusal :refusal="$found" />
                        @elseif ($found !== null)
                            @if ($found->items === [])
                                <p class="mb-0">Nobody matches.</p>
                            @else
                                <ul class="list-unstyled mb-0" data-testid="found">
                                    @foreach ($found->items as $other)
                                        @continue($other->id === $person->id)
                                        <li class="d-flex flex-wrap align-items-center gap-2 mb-2">
                                            <span>{{ $other->name }}</span>
                                            @if ($may['members.guardian.manage'])
                                                <form method="post" action="{{ route('admin.people.guardians.add', ['personId' => $person->id]) }}">
                                                    @csrf
                                                    <input type="hidden" name="guardianPersonId" value="{{ $other->id }}">
                                                    <button type="submit" class="btn btn-sm btn-outline-primary">Add as guardian</button>
                                                </form>
                                            @endif
                                            @if ($mayMerge)
                                                <a class="btn btn-sm btn-outline-secondary" href="{{ route('admin.people.merge', ['personId' => $person->id, 'mergedPersonId' => $other->id]) }}">Review a merge</a>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        @endif
                    </div>
                </section>
            </div>
        @endif

        @if ($duplicates !== null)
            <div class="col-12 col-lg-6">
                <section class="card" aria-labelledby="duplicatesTitle" data-testid="duplicates">
                    <div class="card-header"><h2 class="card-title" id="duplicatesTitle">Possible duplicates</h2></div>
                    <div class="card-body">
                        @if ($duplicates instanceof ShownRefusal)
                            <x-refusal :refusal="$duplicates" />
                        @elseif ($duplicates->items === [])
                            <p class="mb-0">Nobody on record looks like this person.</p>
                        @else
                            <ul class="list-unstyled mb-0">
                                @foreach ($duplicates->items as $other)
                                    <li class="d-flex flex-wrap align-items-center gap-2 mb-2">
                                        <a href="{{ route('admin.people.show', ['personId' => $other->id]) }}">{{ $other->name }}</a>
                                        @if ($mayMerge)
                                            <a class="btn btn-sm btn-outline-secondary" href="{{ route('admin.people.merge', ['personId' => $person->id, 'mergedPersonId' => $other->id]) }}">Review a merge</a>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                </section>
            </div>
        @endif

        @if ($household !== null)
            <div class="col-12 col-lg-6">
                <section class="card" aria-labelledby="householdTitle" data-testid="household">
                    <div class="card-header"><h2 class="card-title" id="householdTitle">Household</h2></div>
                    <div class="card-body">
                        @if ($household instanceof ShownRefusal)
                            <x-refusal :refusal="$household" />
                        @else
                            <p>Paid for by <a href="{{ route('admin.people.show', ['personId' => $household->payer->id]) }}">{{ $household->payer->name }}</a>.</p>
                            <ul class="mb-0">
                                @foreach ($household->people as $member)
                                    <li><a href="{{ route('admin.people.show', ['personId' => $member->id]) }}">{{ $member->name }}</a></li>
                                @endforeach
                            </ul>
                            @if ($may['members.membership.list'])
                                <a class="d-inline-block mt-2" href="{{ route('admin.memberships.index', ['householdId' => $household->id]) }}">The household's memberships</a>
                            @endif
                        @endif
                    </div>
                </section>
            </div>
        @endif

        @if ($memberships !== null)
            <div class="col-12">
                <section class="card" aria-labelledby="membershipsTitle" data-testid="memberships">
                    <div class="card-header">
                        <h2 class="card-title" id="membershipsTitle">Memberships</h2>
                        @if ($may['members.membership.assign'])
                            <div class="card-actions"><a class="btn btn-outline-primary" href="{{ route('admin.memberships.create', ['personId' => $person->id]) }}">Assign a membership</a></div>
                        @endif
                    </div>
                    @if ($memberships instanceof ShownRefusal)
                        <div class="card-body"><x-refusal :refusal="$memberships" /></div>
                    @elseif ($memberships->items === [])
                        <div class="card-body"><p class="mb-0">No membership, now or before.</p></div>
                    @else
                        <div class="table-responsive" tabindex="0" role="region" aria-label="The memberships, which scroll sideways on a narrow screen">
                            <table class="table card-table table-vcenter">
                                <thead><tr><th scope="col">Plan</th><th scope="col">Standing</th><th scope="col">Started</th><th scope="col">Paid through</th><th scope="col">Ends</th></tr></thead>
                                <tbody>
                                    @foreach ($memberships->items as $membership)
                                        <tr>
                                            <td><a href="{{ route('admin.memberships.show', ['membershipId' => $membership->id]) }}">{{ $membership->plan->name }}</a></td>
                                            <td><span class="badge {{ $standingBadge($membership->standing) }}">{{ Words::of($membership->standing) }}</span></td>
                                            <td>{{ $membership->startedOn ?? '—' }}</td>
                                            <td>{{ $membership->paidThrough ?? '—' }}</td>
                                            <td>{{ $membership->endsOn ?? '—' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                    @if (! $memberships instanceof ShownRefusal)
                        <x-admin.pager footer :first="$cursors['memberships'] !== null ? route('admin.people.show', $pageQuery('memberships', null)) : null" :next="$memberships->nextCursor !== null ? route('admin.people.show', $pageQuery('memberships', $memberships->nextCursor)) : null" label="Pages of the memberships" />
                    @endif
                </section>
            </div>
        @endif

        @if ($roles !== null)
            <div class="col-12 col-lg-6">
                <section class="card" aria-labelledby="rolesTitle" data-testid="roles">
                    <div class="card-header"><h2 class="card-title" id="rolesTitle">Roles</h2></div>
                    @if ($roles instanceof ShownRefusal)
                        <div class="card-body"><x-refusal :refusal="$roles" /></div>
                    @elseif ($roles->items === [])
                        <div class="card-body"><p class="mb-0">No role.</p></div>
                    @else
                        <ul class="list-group list-group-flush">
                            @foreach ($roles->items as $given)
                                <li class="list-group-item">
                                    <div>{{ $given->role->name }}</div>
                                    <div class="text-secondary small">
                                        Given {{ Words::moment($given->givenAt) }}@if ($given->endsAt !== null), ends {{ Words::moment($given->endsAt) }}@endif.
                                        Last used: {{ Words::moment($given->lastUsedAt) }}.
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    @if (! $roles instanceof ShownRefusal)
                        <x-admin.pager footer :first="$cursors['roles'] !== null ? route('admin.people.show', $pageQuery('roles', null)) : null" :next="$roles->nextCursor !== null ? route('admin.people.show', $pageQuery('roles', $roles->nextCursor)) : null" label="Pages of the roles" />
                    @endif
                </section>
            </div>
        @endif

        @if ($messages !== null)
            <div class="col-12 col-lg-6">
                <section class="card" aria-labelledby="messagesTitle" data-testid="messages">
                    <div class="card-header"><h2 class="card-title" id="messagesTitle">Messages</h2></div>
                    @if ($messages instanceof ShownRefusal)
                        <div class="card-body"><x-refusal :refusal="$messages" /></div>
                    @elseif ($messages->items === [])
                        <div class="card-body"><p class="mb-0">No message was sent.</p></div>
                    @else
                        <div class="table-responsive" tabindex="0" role="region" aria-label="The messages, which scroll sideways on a narrow screen">
                            <table class="table card-table table-vcenter">
                                <thead><tr><th scope="col">What</th><th scope="col">On</th><th scope="col">Sent</th><th scope="col">State</th></tr></thead>
                                <tbody>
                                    @foreach ($messages->items as $message)
                                        <tr>
                                            <td>{{ $message->notificationKey ?? '—' }}</td>
                                            <td>{{ Words::of($message->channel) }}</td>
                                            <td>{{ Words::moment($message->sentAt) }}</td>
                                            <td>{{ Words::of($message->state) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                    @if (! $messages instanceof ShownRefusal)
                        <x-admin.pager footer :first="$cursors['messages'] !== null ? route('admin.people.show', $pageQuery('messages', null)) : null" :next="$messages->nextCursor !== null ? route('admin.people.show', $pageQuery('messages', $messages->nextCursor)) : null" label="Pages of the messages" />
                    @endif
                </section>
            </div>
        @endif
    </div>

    @if ($person->guardians !== null && $may['members.guardian.manage'])
        @foreach ($person->guardians as $guardian)
            <div class="modal modal-blur fade" id="removeGuardian-{{ $guardian->id }}" tabindex="-1" aria-labelledby="removeGuardianTitle-{{ $guardian->id }}" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered" role="document">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h2 class="modal-title h3" id="removeGuardianTitle-{{ $guardian->id }}">Remove {{ $guardian->name }} as a guardian?</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">{{ $guardian->name }} is no longer on record as {{ $person->name }}'s guardian.</div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Keep them</button>
                            <form method="post" action="{{ route('admin.people.guardians.remove', ['personId' => $person->id, 'guardianPersonId' => $guardian->id]) }}">
                                @csrf
                                <button type="submit" class="btn btn-danger">Remove</button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        @endforeach
    @endif
</x-layouts.admin>
