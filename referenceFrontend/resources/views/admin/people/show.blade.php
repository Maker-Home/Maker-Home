{{--
    One person's page (App\Http\Controllers\Admin\People\ShowPerson, ADM-2). Only the fields the API
    answered are shown: the client reads a field the caller may not see as null, so a group of fields is
    shown when the field of that group the API always sends with it is there (contactPoints for the
    contact details, secondFactorSetUp for the sign-in, suspended for the account, createdAt for the
    admin's). Each part beside the record is null when the person may not see it, a ShownRefusal when
    the API refused it, and otherwise the API's answer. $may holds each permission the person has.
    $chatTransports is null when no chat account can be tied here, and otherwise the chat transports
    (listChatTransports), each with whether it takes a tie now; $refreshRun is the run a refresh from the
    import source started, as the API answers it now, or null; $signInKey and $emailLinkKey are the
    idempotency keys of the sign-in address form and of the form that sends the confirming link again.
--}}
@use('App\ApiClient\ImportRunState')
@use('App\ApiClient\TiedBy')
@use('App\Http\Controllers\Admin\People\ShowPerson')
@use('App\Support\Admin\IdempotencyKeys')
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
    $imported = $person->inChargeElsewhere === true;
    $chatPoints = array_values(array_filter($person->contactPoints ?? [], static fn ($point): bool => $point->providerId !== null));
    $transportName = static function (string $providerId) use ($chatTransports): string {
        foreach (is_array($chatTransports) ? $chatTransports : [] as $transport) {
            if ($transport->providerId === $providerId) {
                return $transport->name;
            }
        }

        return 'Chat';
    };
    $takingTies = array_values(array_filter(is_array($chatTransports) ? $chatTransports : [], static fn ($transport): bool => $transport->takesTies));
    $notTakingTies = array_values(array_filter(is_array($chatTransports) ? $chatTransports : [], static fn ($transport): bool => ! $transport->takesTies));
    $tiedAt = [];
    foreach ($chatPoints as $point) {
        $tiedAt[$point->providerId] = $point->address;
    }
    $chosenTransport = $faults->form === 'chatAccount' ? old('providerId') : null;
    $mayCorrectBirth = $may['members.person.correct'] && $may['members.person.viewAge'];
    $importedMemberships = $memberships !== null && ! $memberships instanceof ShownRefusal
        ? array_values(array_filter($memberships->items, static fn ($membership): bool => $membership->inChargeElsewhere === true)) : [];
    $membershipImported = $importedMemberships !== [];
@endphp
<x-layouts.admin :title="$person->name">
    <x-slot:scripts>
        <script src="/assets/sendOnce.js?v={{ (int) filemtime(public_path('assets/sendOnce.js')) }}" defer></script>
    </x-slot:scripts>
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
                            <dt class="col-5">Email for messages</dt>
                            <dd class="col-7" data-testid="email">
                                {{ $person->email ?? '—' }}
                                @if ($person->email !== null && $person->emailConfirmed === true)
                                    <span class="badge bg-success-lt" data-testid="emailConfirmed">Confirmed</span>
                                @elseif ($person->email !== null && $person->emailConfirmed === false)
                                    <span class="badge bg-warning-lt" data-testid="emailNotConfirmed">Not confirmed</span>
                                @endif
                            </dd>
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
                                    <div class="d-flex flex-wrap align-items-center gap-1 mb-1" @if ($point->providerId !== null) data-testid="chatAccount" @endif>
                                        <span>{{ $point->providerId !== null ? $transportName($point->providerId) : Words::of($point->channel) }}: {{ $point->address }}</span>
                                        @if ($point->working)
                                            <span class="badge bg-success-lt">Works</span>
                                        @else
                                            <span class="badge bg-danger-lt">Does not work{{ $point->notWorkingReason !== null ? ': '.Words::of($point->notWorkingReason) : '' }}</span>
                                        @endif
                                        @if ($point->tiedBy instanceof TiedBy)
                                            <span class="text-secondary small" data-testid="tiedBy">{{ match ($point->tiedBy) { TiedBy::Hand => 'Tied by hand', TiedBy::Match => 'Found by the email address', TiedBy::Import => 'Tied by the import, from the account the import source keeps' } }}</span>
                                        @endif
                                        @if ($point->providerId !== null && $may['messages.chatAccount.tie'])
                                            <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#untieChat-{{ $point->providerId }}">Untie</button>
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
                            <dt class="col-5">Since</dt><dd class="col-7"><x-moment :at="$person->suspension->suspendedAt" /></dd>
                            <dt class="col-5">By</dt><dd class="col-7"><a href="{{ route('admin.people.show', ['personId' => $person->suspension->suspendedByPersonId]) }}">Who suspended them</a></dd>
                        @endif
                        @if ($person->createdAt !== null)
                            <dt class="col-5">On record since</dt><dd class="col-7"><x-moment :at="$person->createdAt" /></dd>
                            <dt class="col-5">Last changed</dt><dd class="col-7"><x-moment :at="$person->updatedAt" /></dd>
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
                        @include('admin.shared.formRefusal', ['form' => 'emailLink'])
                        @if ($person->email !== null && $person->emailConfirmed === false)
                            <div class="mb-3" data-testid="emailLink">
                                <p>{{ $person->email }} is not confirmed as theirs, so messages to it leave out what they typed. The link that confirms it can be sent again; an older one still works.</p>
                                <form method="post" action="{{ route('admin.people.emailLink', ['personId' => $person->id]) }}" data-mh-send-once>
                                    @csrf
                                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $emailLinkKey }}">
                                    <button type="submit" class="btn btn-outline-primary">Send the confirming link again</button>
                                </form>
                            </div>
                        @endif
                        @if ($imported)
                            <div class="alert alert-info" role="status" data-testid="inChargeElsewhere">
                                The import source is in charge of this person's email address and phone, so they are read-only here until that changes. The postal address and the emergency contact are entered here.
                            </div>
                            <dl class="row" data-testid="importedDetails">
                                <dt class="col-5">Email for messages</dt><dd class="col-7">{{ $person->email ?? '—' }}</dd>
                                <dt class="col-5">Phone</dt><dd class="col-7">{{ $person->phone ?? '—' }}</dd>
                            </dl>
                        @endif
                        <form method="post" action="{{ route('admin.people.details', ['personId' => $person->id]) }}">
                            @csrf
                            @include('admin.people.detailsFields', ['form' => 'details', 'imported' => $imported, 'drawn' => true])
                            <button type="submit" class="btn btn-primary">Save the details</button>
                        </form>
                    </div>
                </section>
            </div>
        @endif

        @if ($may['members.person.correct'])
            <div class="col-12 col-lg-6">
                <section class="card" aria-labelledby="correctTitle" data-testid="correctForms">
                    <div class="card-header"><h2 class="card-title" id="correctTitle">{{ $mayCorrectBirth ? 'Name and date of birth' : 'Name' }}</h2></div>
                    <div class="card-body">
                        @if ($imported)
                            <div class="alert alert-info" role="status" data-testid="correctImported">
                                The import source is in charge of this person's name and date of birth, so they are read-only here until that changes.
                            </div>
                            <dl class="row mb-0">
                                <dt class="col-5">Name</dt><dd class="col-7">{{ $person->name }}</dd>
                                @if ($may['members.person.viewAge'])
                                    <dt class="col-5">Date of birth</dt><dd class="col-7">{{ $person->dateOfBirth ?? '—' }}</dd>
                                @endif
                            </dl>
                        @else
                        @include('admin.shared.formRefusal', ['form' => 'name'])
                        <form method="post" action="{{ route('admin.people.name', ['personId' => $person->id]) }}" class="mb-4">
                            @csrf
                            @include('admin.shared.field', ['form' => 'name', 'field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off', 'value' => $person->name])
                            <button type="submit" class="btn btn-primary">Change the name</button>
                        </form>
                        @if ($mayCorrectBirth)
                            @include('admin.shared.formRefusal', ['form' => 'dateOfBirth'])
                            <form method="post" action="{{ route('admin.people.dateOfBirth', ['personId' => $person->id]) }}" data-testid="dateOfBirthForm">
                                @csrf
                                @include('admin.shared.field', ['form' => 'dateOfBirth', 'field' => 'dateOfBirth', 'name' => 'dateOfBirth', 'label' => 'Date of birth', 'type' => 'date', 'autocomplete' => 'off', 'hint' => 'Left empty, none is on record.', 'value' => $person->dateOfBirth ?? ''])
                                <button type="submit" class="btn btn-primary">Change the date of birth</button>
                            </form>
                        @endif
                        @endif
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


        @if ($may['members.signInAddress.changeForAnother'] || ($person->secondFactorSetUp === true && $may['members.secondFactor.reset']))
            <div class="col-12 col-lg-6">
                <section class="card" aria-labelledby="signInTitle" data-testid="signIn">
                    <div class="card-header"><h2 class="card-title" id="signInTitle">Sign-in</h2></div>
                    <div class="card-body">
                        @if ($person->secondFactorSetUp !== null)
                            <p>{{ $person->signInAddress !== null ? 'Signs in with '.$person->signInAddress.'.' : 'Has no sign-in.' }}</p>
                        @endif
                        @if ($may['members.signInAddress.changeForAnother'])
                            @include('admin.shared.formRefusal', ['form' => 'signInAddress'])
                            <p>Check a photo ID against the person in front of you first. A message goes to the new address, and it replaces the old one once the person confirms it from there. You will be asked to prove it is you.</p>
                            <form method="post" action="{{ route('admin.people.signInAddress', ['personId' => $person->id]) }}" data-testid="signInAddressForm">
                                @csrf
                                <input type="hidden" name="idempotencyKey" value="{{ $signInKey }}">
                                @include('admin.shared.field', ['form' => 'signInAddress', 'field' => 'newAddress', 'name' => 'newAddress', 'label' => 'New sign-in address', 'type' => 'email', 'required' => true, 'autocomplete' => 'off', 'value' => ''])
                                @include('admin.shared.field', ['form' => 'signInAddress', 'field' => 'idKindSeen', 'name' => 'idKindSeen', 'label' => 'Kind of photo ID checked', 'required' => true, 'autocomplete' => 'off', 'hint' => 'Such as a driver license or a passport.', 'value' => ''])
                                <button type="submit" class="btn btn-primary">{{ $person->signInAddress === null && $person->secondFactorSetUp !== null ? 'Give the sign-in' : 'Change the sign-in address' }}</button>
                            </form>
                        @endif
                        @if ($person->secondFactorSetUp === true && $may['members.secondFactor.reset'])
                            <button type="button" class="btn btn-outline-danger mt-3" data-bs-toggle="modal" data-bs-target="#resetSecondFactor">Reset the second factor</button>
                        @endif
                    </div>
                </section>
            </div>
        @endif

        @if ($chatTransports !== null)
            <div class="col-12 col-lg-6">
                <section class="card" aria-labelledby="chatTitle" data-testid="tieChatAccount">
                    <div class="card-header"><h2 class="card-title" id="chatTitle">Chat account</h2></div>
                    <div class="card-body">
                        @include('admin.shared.formRefusal', ['form' => 'chatAccount'])
                        @if ($chatTransports instanceof ShownRefusal)
                            <x-refusal :refusal="$chatTransports" />
                        @elseif ($takingTies === [])
                            <p class="mb-0" data-testid="noChatTransport">No chat transport takes a tie now.</p>
                        @else
                            <p>Where the system found no account by the person's email address, tie theirs by hand. A transport the person already has an account at keeps only the one tied now.</p>
                            <form method="post" action="{{ route('admin.people.chatAccounts.tie', ['personId' => $person->id]) }}">
                                @csrf
                                <div class="mb-3">
                                    <label class="form-label required" for="chatAccount-providerId">Chat transport</label>
                                    <select @class(['form-select', 'is-invalid' => $faults->fieldFor('chatAccount', 'providerId') !== null]) id="chatAccount-providerId" name="providerId" required
                                            @if ($faults->fieldFor('chatAccount', 'providerId') !== null) aria-invalid="true" aria-describedby="chatAccount-providerId-error" @endif>
                                        @foreach ($takingTies as $transport)
                                            <option value="{{ $transport->providerId }}" @selected($chosenTransport === $transport->providerId)>{{ $transport->name }}{{ isset($tiedAt[$transport->providerId]) ? ', replacing '.$tiedAt[$transport->providerId] : '' }}</option>
                                        @endforeach
                                    </select>
                                    @if ($faults->fieldFor('chatAccount', 'providerId') !== null)
                                        <div class="invalid-feedback" id="chatAccount-providerId-error">{{ $faults->fieldFor('chatAccount', 'providerId') }}</div>
                                    @endif
                                </div>
                                @foreach ($takingTies as $transport)
                                    @if (isset($tiedAt[$transport->providerId]))
                                        <p class="text-secondary" data-testid="tieReplaces">At {{ $transport->name }} the person already has the account {{ $tiedAt[$transport->providerId] }}. Tying another there unties it.</p>
                                    @endif
                                @endforeach
                                @include('admin.shared.field', ['form' => 'chatAccount', 'field' => 'account', 'name' => 'account', 'label' => 'Account id at the transport', 'required' => true, 'autocomplete' => 'off', 'value' => ''])
                                <button type="submit" class="btn btn-primary">Tie the account</button>
                            </form>
                        @endif
                        @if (! $chatTransports instanceof ShownRefusal && $notTakingTies !== [])
                            <p class="text-secondary mt-3 mb-0" data-testid="noTiesAt">Takes no new tie now: {{ implode(', ', array_map(static fn ($transport): string => $transport->name, $notTakingTies)) }}.</p>
                        @endif
                    </div>
                </section>
            </div>
        @endif

        @if ($may['members.person.refresh'] && ($imported || $membershipImported))
            <div class="col-12 col-lg-6">
                <section class="card" aria-labelledby="importTitle" data-testid="importRefresh">
                    <div class="card-header"><h2 class="card-title" id="importTitle">Import source</h2></div>
                    <div class="card-body">
                        @include('admin.shared.formRefusal', ['form' => 'refresh'])
                        @if ($refreshRun instanceof ShownRefusal)
                            <x-refusal :refusal="$refreshRun" />
                        @elseif ($refreshRun !== null)
                            <div @class(['alert', 'alert-danger' => $refreshRun->state === ImportRunState::Failed, 'alert-info' => $refreshRun->state !== ImportRunState::Failed]) role="status" data-testid="refreshRun">
                                @switch ($refreshRun->state)
                                    @case (ImportRunState::Waiting)
                                        The refresh is waiting for a worker.
                                        @break
                                    @case (ImportRunState::Running)
                                        The refresh is running.
                                        @break
                                    @case (ImportRunState::Finished)
                                        The refresh finished <x-moment :at="$refreshRun->finishedAt" />: {{ $refreshRun->changedCount }} changed, {{ $refreshRun->madeCount }} made, {{ $refreshRun->unchangedCount }} as the source has them.
                                        @break
                                    @case (ImportRunState::Failed)
                                        The refresh failed: {{ $refreshRun->failure ?? 'the API gives no reason.' }}
                                        @break
                                    @default
                                        The refresh is {{ Words::of($refreshRun->state) }}.
                                @endswitch
                            </div>
                        @endif
                        @if ($imported && $person->importedAt !== null)
                            <p data-testid="importedAt">Their details were last brought from the import source <x-moment :at="$person->importedAt" />.</p>
                        @elseif ($imported)
                            <p data-testid="importedAt">The import source has not brought this person's details yet.</p>
                        @endif
                        @foreach ($importedMemberships as $membership)
                            <p data-testid="membershipBroughtAt">
                                @if ($membership->lastBroughtAt !== null)
                                    Their membership on {{ $membership->plan->name }} was last brought from the import source <x-moment :at="$membership->lastBroughtAt" />.
                                @else
                                    The import source keeps their membership on {{ $membership->plan->name }}, and has not brought it yet.
                                @endif
                            </p>
                        @endforeach
                        <p>What changed at the import source shows here after its next run. Bring this person up to date now instead.</p>
                        <form method="post" action="{{ route('admin.people.importRefresh', ['personId' => $person->id]) }}">
                            @csrf
                            <button type="submit" class="btn btn-primary">Bring up to date now</button>
                        </form>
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
                                        @if ($guardian->email !== null)
                                            <span class="text-secondary" data-testid="guardianEmail">{{ $guardian->email }}</span>
                                        @endif
                                        @if ($guardian->phone !== null)
                                            <span class="text-secondary" data-testid="guardianPhone">{{ $guardian->phone }}</span>
                                        @endif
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
                                        <li class="d-flex flex-wrap align-items-center gap-2 mb-2" data-testid="foundPerson">
                                            <a href="{{ route('admin.people.show', ['personId' => $other->id]) }}">{{ $other->name }}</a>
                                            @if (is_string($other->email))
                                                <span class="text-secondary">{{ $other->email }}</span>
                                            @endif
                                            @if ($may['members.guardian.manage'])
                                                <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#addGuardian-{{ $other->id }}">Add as guardian</button>
                                            @endif
                                            @if ($mayMerge)
                                                <a class="btn btn-sm btn-outline-secondary" href="{{ route('admin.people.merge', ['personId' => $person->id, 'mergedPersonId' => $other->id]) }}">Review a merge</a>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                                <x-admin.pager :first="$findCursor !== null ? route('admin.people.show', ['personId' => $person->id, 'find' => $find]) : null" :next="$found->nextCursor !== null ? route('admin.people.show', ['personId' => $person->id, 'find' => $find, \App\Http\Controllers\Admin\People\ShowPerson::FIND_CURSOR => $found->nextCursor]) : null" label="Pages of the people found" />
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
                            <div class="card-actions"><a class="btn btn-outline-primary" href="{{ route('admin.people.memberships.create', ['personId' => $person->id]) }}">Assign a membership</a></div>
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
                                            <td>
                                                <a href="{{ route('admin.memberships.show', ['membershipId' => $membership->id]) }}">{{ $membership->plan->name }}</a>
                                                @if ($membership->householdId !== null)
                                                    <span class="text-secondary small" data-testid="householdMembership">for the household, paid for by {{ $membership->person->name }}</span>
                                                @endif
                                            </td>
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
                    <div class="card-header">
                        <h2 class="card-title" id="rolesTitle">Roles</h2>
                        <div class="card-actions"><a class="btn btn-outline-primary" href="{{ route('admin.roles.person', ['personId' => $person->id]) }}">Their roles and powers</a></div>
                    </div>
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
                                        Given <x-moment :at="$given->givenAt" />@if ($given->endsAt !== null), ends <x-moment :at="$given->endsAt" />@endif.
                                        Last used: <x-moment :at="$given->lastUsedAt" />.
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
                                            <td>
                                                {{ $message->notificationKey ?? '—' }}
                                                @if ($message->test)
                                                    <span class="badge bg-info-lt" data-testid="testMessage">An admin's test</span>
                                                @endif
                                            </td>
                                            <td>{{ Words::of($message->channel) }}</td>
                                            <td><x-moment :at="$message->sentAt" /></td>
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

        @if ($history !== null)
            <div class="col-12">
                <section class="card" aria-labelledby="historyTitle" data-testid="history">
                    <div class="card-header">
                        <h2 class="card-title" id="historyTitle">History</h2>
                        <div class="card-actions btn-list">
                            <a class="btn btn-outline-primary" href="{{ route('admin.audit', ['aboutPersonId' => $person->id]) }}">The whole history</a>
                            <a class="btn btn-outline-secondary" href="{{ route('admin.audit', ['actorPersonId' => $person->id]) }}">What they did</a>
                        </div>
                    </div>
                    @if ($history instanceof ShownRefusal)
                        <div class="card-body"><x-refusal :refusal="$history" /></div>
                    @elseif ($history->items === [])
                        <div class="card-body"><p class="mb-0">No change about this person is recorded.</p></div>
                    @else
                        <ul class="list-group list-group-flush">
                            @foreach ($history->items as $entry)
                                <li class="list-group-item" data-testid="historyEntry">
                                    <div>{{ Words::of($entry->record->kind) }}: {{ strtolower(Words::of($entry->kind)) }}{{ $entry->operationId !== null ? ', through '.$entry->operationId : '' }}</div>
                                    <div class="text-secondary small">
                                        <span data-testid="historyActed">{{ $entry->actor->personId === $person->id ? 'By them' : 'To them' }}</span> ·
                                        <x-moment :at="$entry->at" />
                                        @if ($entry->changes !== [])
                                            · {{ implode(', ', array_map(static fn ($change): string => $change->field, $entry->changes)) }}
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ul>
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

    @if ($found !== null && ! $found instanceof ShownRefusal && $may['members.guardian.manage'])
        @foreach ($found->items as $other)
            @continue($other->id === $person->id)
            <div class="modal modal-blur fade" id="addGuardian-{{ $other->id }}" tabindex="-1" aria-labelledby="addGuardianTitle-{{ $other->id }}" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered" role="document">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h2 class="modal-title h3" id="addGuardianTitle-{{ $other->id }}">Add {{ $other->name }} as {{ $person->name }}'s guardian?</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            {{ $other->name }}@if (is_string($other->email)) ({{ $other->email }})@endif is then on record as {{ $person->name }}'s guardian, and can read and act on {{ $person->name }}'s record as a guardian does.
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Do not add</button>
                            <form method="post" action="{{ route('admin.people.guardians.add', ['personId' => $person->id]) }}">
                                @csrf
                                <input type="hidden" name="guardianPersonId" value="{{ $other->id }}">
                                <button type="submit" class="btn btn-primary">Add as guardian</button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        @endforeach
    @endif

    @if ($may['messages.chatAccount.tie'])
        @foreach ($chatPoints as $point)
            <div class="modal modal-blur fade" id="untieChat-{{ $point->providerId }}" tabindex="-1" aria-labelledby="untieChatTitle-{{ $point->providerId }}" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered" role="document">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h2 class="modal-title h3" id="untieChatTitle-{{ $point->providerId }}">Untie {{ $point->address }}?</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">Messages no longer reach {{ $person->name }} at this chat account until one is tied again.</div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Keep it</button>
                            <form method="post" action="{{ route('admin.people.chatAccounts.untie', ['personId' => $person->id, 'providerId' => $point->providerId]) }}">
                                @csrf
                                <button type="submit" class="btn btn-danger">Untie</button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        @endforeach
    @endif

    @if ($person->secondFactorSetUp === true && $may['members.secondFactor.reset'])
        <div class="modal modal-blur fade" id="resetSecondFactor" tabindex="-1" aria-labelledby="resetSecondFactorTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered" role="document">
                <div class="modal-content">
                    <div class="modal-header">
                        <h2 class="modal-title h3" id="resetSecondFactorTitle">Reset {{ $person->name }}'s second factor?</h2>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">It takes effect at once. Every other sign-in session of theirs ends, they set up a new second factor when they next sign in, and they and every system admin are told. You will be asked to prove it is you again.</div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Leave it</button>
                        <form method="post" action="{{ route('admin.sessions.reset', ['personId' => $person->id]) }}">
                            @csrf
                            <button type="submit" class="btn btn-danger">Reset</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    @endif
</x-layouts.admin>
