{{--
    One person's page (App\Http\Controllers\Admin\People\ShowPerson, ADM-2), at the full width. It leads
    with its actions in the page's head (suspending or lifting a suspension, resetting the second factor,
    each an "are you sure" box), and its first screenful answers who this is and what they hold: the
    summary beside the cards (<x-split>), and the memberships first among the cards. The rest stand in a
    grid that uses the width.

    Only the fields the API answered are shown: the client reads a field the caller may not see as null,
    so a group of fields is shown when the field of that group the API always sends with it is there
    (contactPoints for the contact details, secondFactorSetUp for the sign-in, suspended for the account,
    createdAt for the admin's). Each part beside the record is null when the person may not see it, a
    ShownRefusal when the API refused it, and otherwise the API's answer. $may holds each permission the
    person has. $chatTransports is null when no chat account can be tied here, and otherwise the chat
    plugins (listChatTransports), each with whether it takes a tie now; $refreshRun is the run a refresh
    from the import source started, as the API answers it now, or null; $signInKey and $emailLinkKey are
    the idempotency keys of the sign-in address form and of the form that sends the confirming link again.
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
        ...array_combine(array_values(ShowPerson::CURSORS), array_values($cursors)),
        ShowPerson::CURSORS[$part] => $cursor,
    ], static fn (?string $value): bool => $value !== null);
    $mayMerge = $may['members.person.merge'] || $may['members.person.mergeWithSignIn'];
    $imported = $person->inChargeElsewhere === true;
    $chatPoints = array_values(array_filter($person->contactPoints ?? [], static fn ($point): bool => $point->pluginId !== null));
    $transportName = static function (string $pluginId) use ($chatTransports): string {
        foreach (is_array($chatTransports) ? $chatTransports : [] as $transport) {
            if ($transport->pluginId === $pluginId) {
                return $transport->name;
            }
        }

        return 'Chat';
    };
    $takingTies = array_values(array_filter(is_array($chatTransports) ? $chatTransports : [], static fn ($transport): bool => $transport->takesTies));
    $notTakingTies = array_values(array_filter(is_array($chatTransports) ? $chatTransports : [], static fn ($transport): bool => ! $transport->takesTies));
    $tiedAt = [];
    foreach ($chatPoints as $point) {
        $tiedAt[$point->pluginId] = $point->address;
    }
    $chosenTransport = $faults->form === 'chatAccount' ? old('pluginId') : null;
    $mayCorrectBirth = $may['members.person.correct'] && $may['members.person.viewAge'];
    $importedMemberships = $memberships !== null && ! $memberships instanceof ShownRefusal
        ? array_values(array_filter($memberships->items, static fn ($membership): bool => $membership->inChargeElsewhere === true)) : [];
    $membershipImported = $importedMemberships !== [];
    $maySuspend = $may['members.person.suspend'] && $person->suspended !== null;
    $mayReset = $person->secondFactorSetUp === true && $may['members.secondFactor.reset'];
    $noticeWords = static fn (string $key): string => Words::of(str_replace(['.', '_'], ' ', $key));
    $day = static fn (?string $on): string => $on === null ? '—' : (\DateTimeImmutable::createFromFormat('!Y-m-d', $on)?->format('j M Y') ?? $on);
    $channelWords = static fn (\BackedEnum|string $channel): string => match ($channel instanceof \BackedEnum ? (string) $channel->value : $channel) {
        'email' => 'Email',
        'chatDirectMessage' => 'Direct message in chat',
        'chatChannel' => 'Chat channel',
        'text' => 'Text message',
        default => Words::of($channel),
    };
    $reasonWords = static fn (\BackedEnum|string $reason): string => match ($reason instanceof \BackedEnum ? (string) $reason->value : $reason) {
        'complained' => 'marked as spam',
        default => strtolower(Words::of($reason)),
    };
    $stateWords = static fn (\BackedEnum|string $state): string => match ($state instanceof \BackedEnum ? (string) $state->value : $state) {
        'waiting' => 'Waiting to send',
        'complained' => 'Marked as spam',
        'failed' => 'Not sent',
        default => Words::of($state),
    };
@endphp
<x-layouts.admin :title="$person->name">
    <x-page-header :title="$person->name" :back="route('admin.people.index')" back-label="People">
        @if ($person->standing !== null)
            @include('admin.people.standing', ['standing' => $person->standing])
        @endif
        @if ($person->suspended === true)
            <span class="badge bg-danger-lt" data-testid="suspendedBadge">Suspended</span>
        @endif
        @if ($maySuspend || $mayReset)
            <x-slot:actions>
                @if ($maySuspend && $person->suspended)
                    <x-confirm-action id="reinstate" testid="reinstate" label="Lift the suspension" tone="primary" confirm="Lift the suspension"
                                      :title="'Lift '.$person->name.'\'s suspension?'"
                                      :action="route('admin.people.reinstate', ['personId' => $person->id])">
                        <p class="mb-0">Lifting the suspension puts their memberships back where their payments leave them. You may be asked to confirm it is you.</p>
                    </x-confirm-action>
                @elseif ($maySuspend)
                    <x-confirm-action id="suspend" testid="suspend" label="Suspend" confirm="Suspend"
                                      :title="'Suspend '.$person->name.'?'"
                                      :action="route('admin.people.suspend', ['personId' => $person->id])"
                                      :open="$faults->form === 'suspend'">
                        <p>A suspension starts right away and signs the person out everywhere. You may be asked to confirm it is you.</p>
                        @include('admin.shared.field', ['form' => 'suspend', 'field' => 'reason', 'name' => 'reason', 'label' => 'Why', 'type' => 'textarea', 'required' => true, 'value' => ''])
                    </x-confirm-action>
                @endif
                @if ($mayReset)
                    <x-confirm-action id="resetSecondFactor" testid="resetSecondFactor" label="Reset the second factor" confirm="Reset"
                                      :title="'Reset '.$person->name.'\'s second factor?'"
                                      :action="route('admin.sessions.reset', ['personId' => $person->id])">
                        <p class="mb-0">This happens right away. They are signed out everywhere and set up a new second factor the next time they sign in. They and every system admin get a message. You may be asked to confirm it is you.</p>
                    </x-confirm-action>
                @endif
            </x-slot:actions>
        @endif
    </x-page-header>

    @include('admin.shared.done')
    @include('admin.shared.formRefusal', ['form' => 'suspend'])
    @include('admin.shared.formRefusal', ['form' => 'reinstate'])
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

    <x-split>
        <x-slot:side>
            <x-card title="Summary" id="recordTitle" testid="record">
                <dl class="mb-0">
                    @if ($profile)
                        <dt>Email for messages</dt>
                        <dd data-testid="email">
                            {{ $person->email ?? '—' }}
                            @if ($person->email !== null && $person->emailConfirmed === true)
                                <span class="badge bg-success-lt" data-testid="emailConfirmed">Confirmed</span>
                            @elseif ($person->email !== null && $person->emailConfirmed === false)
                                <span class="badge bg-warning-lt" data-testid="emailNotConfirmed">Not confirmed</span>
                            @endif
                        </dd>
                        <dt>Phone</dt>
                        <dd>{{ $person->phone ?? '—' }}</dd>
                    @endif
                    @if ($person->dateOfBirth !== null)
                        <dt>Date of birth</dt>
                        <dd data-testid="dateOfBirth">{{ $day($person->dateOfBirth) }}</dd>
                    @endif
                    @if ($person->secondFactorSetUp !== null)
                        <dt>Sign-in email</dt>
                        <dd data-testid="signsInWith">{{ $person->signInAddress ?? 'None' }}</dd>
                        <dt>Second factor</dt>
                        <dd>{{ $person->secondFactorSetUp ? 'Set up' : 'Not set up' }}</dd>
                    @endif
                    @if ($person->suspended !== null)
                        <dt>Suspended</dt>
                        <dd data-testid="suspended">{{ $person->suspended ? 'Yes' : 'No' }}</dd>
                    @endif
                    @if ($person->suspension !== null)
                        <dt>Why</dt>
                        <dd data-testid="suspensionReason">{{ $person->suspension->reason }}</dd>
                        <dt>Since</dt>
                        <dd><x-moment :at="$person->suspension->suspendedAt" /></dd>
                        <dt>By</dt>
                        <dd><a href="{{ route('admin.people.show', ['personId' => $person->suspension->suspendedByPersonId]) }}">Who suspended them</a></dd>
                    @endif
                    @if ($person->createdAt !== null)
                        <dt>On record since</dt>
                        <dd><x-moment :at="$person->createdAt" /></dd>
                        <dt>Last changed</dt>
                        <dd class="mb-0"><x-moment :at="$person->updatedAt" /></dd>
                    @endif
                </dl>
                @if ($profile && $may['members.person.update'])
                    @include('admin.shared.formRefusal', ['form' => 'emailLink'])
                    @if ($person->email !== null && $person->emailConfirmed === false)
                        <form method="post" action="{{ route('admin.people.emailLink', ['personId' => $person->id]) }}" class="mt-3" data-testid="emailLink">
                            @csrf
                            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $emailLinkKey }}">
                            <p class="text-secondary small">{{ $person->email }} is not confirmed yet. Until it is, messages to it leave out anything a person typed. You can send the confirmation link again. An earlier link still works.</p>
                            <button type="submit" class="btn btn-outline-primary btn-sm">Send the confirmation link again</button>
                        </form>
                    @endif
                @endif
            </x-card>
        </x-slot:side>

        <div class="space-y">
            @if ($memberships !== null)
                <section class="card" aria-labelledby="membershipsTitle" data-testid="memberships">
                    <div class="card-header">
                        <h2 class="card-title" id="membershipsTitle">Memberships</h2>
                        @if ($may['members.membership.assign'])
                            <div class="card-actions"><a class="btn btn-outline-primary" href="{{ route('admin.people.memberships.create', ['personId' => $person->id]) }}" data-mh-modal>Assign a membership</a></div>
                        @endif
                    </div>
                    @if ($memberships instanceof ShownRefusal)
                        <div class="card-body"><x-refusal :refusal="$memberships" /></div>
                    @elseif ($memberships->items === [])
                        <x-empty testid="noMemberships">No membership, now or before.</x-empty>
                    @else
                        <x-table label="Memberships" :headings="['Plan', 'Standing', 'Started', 'Paid through', 'Ends']">
                            @foreach ($memberships->items as $membership)
                                <tr>
                                    <td>
                                        <a href="{{ route('admin.memberships.show', ['membershipId' => $membership->id]) }}">{{ $membership->plan->name }}</a>
                                        @if ($membership->householdId !== null)
                                            <span class="text-secondary small" data-testid="householdMembership">for the household, paid for by {{ $membership->person->name }}</span>
                                        @endif
                                    </td>
                                    <td>@include('admin.people.standing', ['standing' => $membership->standing])</td>
                                    <td>{{ $day($membership->startedOn) }}</td>
                                    <td>{{ $day($membership->paidThrough) }}</td>
                                    <td>{{ $day($membership->endsOn) }}</td>
                                </tr>
                            @endforeach
                        </x-table>
                    @endif
                    @if (! $memberships instanceof ShownRefusal)
                        <x-admin.pager footer :first="$cursors['memberships'] !== null ? route('admin.people.show', $pageQuery('memberships', null)) : null" :next="$memberships->nextCursor !== null ? route('admin.people.show', $pageQuery('memberships', $memberships->nextCursor)) : null" label="Pages of the memberships" />
                    @endif
                </section>
            @endif

            <x-grid>
                @if ($roles !== null)
                    <section class="card" aria-labelledby="rolesTitle" data-testid="roles">
                        <div class="card-header">
                            <h2 class="card-title" id="rolesTitle">Roles</h2>
                            <div class="card-actions"><a class="btn btn-outline-primary btn-sm" href="{{ route('admin.roles.person', ['personId' => $person->id]) }}">Roles and permissions</a></div>
                        </div>
                        @if ($roles instanceof ShownRefusal)
                            <div class="card-body"><x-refusal :refusal="$roles" /></div>
                        @elseif ($roles->items === [])
                            <x-empty testid="noRoles">No role.</x-empty>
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
                @endif

                @if ($household !== null)
                    <x-card title="Household" id="householdTitle" testid="household">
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
                    </x-card>
                @endif

                @if ($person->guardians !== null && $person->guardianOf !== null)
                    <x-card title="Guardians" id="guardiansTitle" testid="guardians">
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
                                            <x-confirm-action :id="'removeGuardian-'.$guardian->id" label="Remove" confirm="Remove" small level="3"
                                                              :title="'Remove '.$guardian->name.' as a guardian?'"
                                                              :action="route('admin.people.guardians.remove', ['personId' => $person->id, 'guardianPersonId' => $guardian->id])">
                                                <p class="mb-0">{{ $guardian->name }} will no longer be {{ $person->name }}'s guardian.</p>
                                            </x-confirm-action>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                        @if ($person->guardianOf !== [])
                            <h3 class="h4">Guardian of</h3>
                            <ul class="mb-0">
                                @foreach ($person->guardianOf as $child)
                                    <li><a href="{{ route('admin.people.show', ['personId' => $child->id]) }}">{{ $child->name }}</a></li>
                                @endforeach
                            </ul>
                        @endif
                    </x-card>
                @endif

                @if ($profile)
                    <x-card title="Contact details" id="contactTitle" testid="contactDetails">
                        <dl class="mb-0">
                            <dt>Postal address</dt>
                            <dd>
                                @if ($person->postalAddress === null)
                                    —
                                @else
                                    @foreach ($person->postalAddress->lines as $line){{ $line }}<br>@endforeach
                                    {{ $person->postalAddress->city }}, {{ $person->postalAddress->region }} {{ $person->postalAddress->postalCode }}<br>
                                    {{ $person->postalAddress->country }}
                                @endif
                            </dd>
                            <dt>Emergency contact</dt>
                            <dd>
                                @if ($person->emergencyContact === null)
                                    —
                                @else
                                    {{ $person->emergencyContact->name }}, {{ $person->emergencyContact->phone }}@if (is_string($person->emergencyContact->relationship)), {{ $person->emergencyContact->relationship }}@endif
                                @endif
                            </dd>
                            <dt>Messages go to</dt>
                            <dd class="mb-0">
                                @forelse ($person->contactPoints as $point)
                                    <div class="d-flex flex-wrap align-items-center gap-1 mb-1" @if ($point->pluginId !== null) data-testid="chatAccount" @endif>
                                        <span>{{ $point->pluginId !== null ? $transportName($point->pluginId) : $channelWords($point->channel) }}: {{ $point->address }}</span>
                                        @if ($point->working)
                                            <span class="badge bg-success-lt">Works</span>
                                        @else
                                            <span class="badge bg-danger-lt">Does not work{{ $point->notWorkingReason !== null ? ': '.$reasonWords($point->notWorkingReason) : '' }}</span>
                                        @endif
                                        @if ($point->tiedBy instanceof TiedBy)
                                            <span class="text-secondary small" data-testid="tiedBy">{{ match ($point->tiedBy) { TiedBy::Hand => 'Linked by an admin', TiedBy::Match => 'Matched by email address', TiedBy::Import => 'Linked by the import' } }}</span>
                                        @endif
                                        @if ($point->pluginId !== null && $may['messages.chatAccount.tie'])
                                            <x-confirm-action :id="'untieChat-'.$point->pluginId" label="Unlink" confirm="Unlink" small level="3"
                                                              :title="'Unlink '.$point->address.'?'"
                                                              :action="route('admin.people.chatAccounts.untie', ['personId' => $person->id, 'pluginId' => $point->pluginId])">
                                                <p class="mb-0">{{ $person->name }} stops getting messages on this chat account until one is linked again.</p>
                                            </x-confirm-action>
                                        @endif
                                    </div>
                                @empty
                                    Nowhere yet
                                @endforelse
                            </dd>
                        </dl>
                    </x-card>
                @endif

                @if ($profile && $may['members.person.update'])
                    <x-card title="Change the contact details" id="detailsTitle" testid="detailsForm">
                        @include('admin.shared.formRefusal', ['form' => 'details'])
                        @if ($imported)
                            <div class="alert alert-info" role="status" data-testid="inChargeElsewhere">
                                Email and phone are managed in the system you are importing from. Change them there. The postal address and the emergency contact are changed here.
                            </div>
                            <dl class="mb-3" data-testid="importedDetails">
                                <dt>Email for messages</dt><dd>{{ $person->email ?? '—' }}</dd>
                                <dt>Phone</dt><dd class="mb-0">{{ $person->phone ?? '—' }}</dd>
                            </dl>
                        @endif
                        <form method="post" action="{{ route('admin.people.details', ['personId' => $person->id]) }}">
                            @csrf
                            @include('admin.people.detailsFields', ['form' => 'details', 'imported' => $imported, 'drawn' => true])
                            <button type="submit" class="btn btn-primary">Save the details</button>
                        </form>
                    </x-card>
                @endif

                @if ($may['members.person.correct'])
                    <x-card :title="$mayCorrectBirth ? 'Name and date of birth' : 'Name'" id="correctTitle" testid="correctForms">
                        @if ($imported)
                            <div class="alert alert-info" role="status" data-testid="correctImported">
                                Name and date of birth are managed in the system you are importing from. Change them there.
                            </div>
                            <dl class="mb-0">
                                <dt>Name</dt><dd>{{ $person->name }}</dd>
                                @if ($may['members.person.viewAge'])
                                    <dt>Date of birth</dt><dd class="mb-0">{{ $day($person->dateOfBirth) }}</dd>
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
                                    @include('admin.shared.field', ['form' => 'dateOfBirth', 'field' => 'dateOfBirth', 'name' => 'dateOfBirth', 'label' => 'Date of birth', 'type' => 'date', 'autocomplete' => 'off', 'hint' => 'Leave empty if you do not know it.', 'value' => $person->dateOfBirth ?? ''])
                                    <button type="submit" class="btn btn-primary">Change the date of birth</button>
                                </form>
                            @endif
                        @endif
                    </x-card>
                @endif

                @if ($may['members.signInAddress.changeForAnother'])
                    <x-card title="Sign-in" id="signInTitle" testid="signIn">
                        @include('admin.shared.formRefusal', ['form' => 'signInAddress'])
                        <p class="text-secondary">Check the person's photo ID first. A message goes to the new email address. It replaces the old one once the person confirms it from that message. You may be asked to confirm it is you.</p>
                        <form method="post" action="{{ route('admin.people.signInAddress', ['personId' => $person->id]) }}" data-testid="signInAddressForm">
                            @csrf
                            <input type="hidden" name="idempotencyKey" value="{{ $signInKey }}">
                            @include('admin.shared.field', ['form' => 'signInAddress', 'field' => 'newAddress', 'name' => 'newAddress', 'label' => 'New sign-in email', 'type' => 'email', 'required' => true, 'autocomplete' => 'off', 'value' => ''])
                            @include('admin.shared.field', ['form' => 'signInAddress', 'field' => 'idKindSeen', 'name' => 'idKindSeen', 'label' => 'Kind of photo ID checked', 'required' => true, 'autocomplete' => 'off', 'hint' => 'Such as a driver license or a passport.', 'value' => ''])
                            <button type="submit" class="btn btn-primary">{{ $person->signInAddress === null && $person->secondFactorSetUp !== null ? 'Set up their sign-in' : 'Change the sign-in email' }}</button>
                        </form>
                    </x-card>
                @endif

                @if ($chatTransports !== null)
                    <x-card title="Chat account" id="chatTitle" testid="tieChatAccount">
                        @include('admin.shared.formRefusal', ['form' => 'chatAccount'])
                        @if ($chatTransports instanceof ShownRefusal)
                            <x-refusal :refusal="$chatTransports" />
                        @elseif ($takingTies === [])
                            <p class="mb-0" data-testid="noChatTransport">No chat service can link accounts right now.</p>
                        @else
                            <p class="text-secondary">If no chat account was found by the person's email address, link theirs here. A person has one account on each chat service: linking another replaces it.</p>
                            <form method="post" action="{{ route('admin.people.chatAccounts.tie', ['personId' => $person->id]) }}">
                                @csrf
                                <div class="mb-3">
                                    <label class="form-label required" for="chatAccount-pluginId">Chat service</label>
                                    <select @class(['form-select', 'is-invalid' => $faults->fieldFor('chatAccount', 'pluginId') !== null]) id="chatAccount-pluginId" name="pluginId" required
                                            @if ($faults->fieldFor('chatAccount', 'pluginId') !== null) aria-invalid="true" aria-describedby="chatAccount-pluginId-error" @endif>
                                        @foreach ($takingTies as $transport)
                                            <option value="{{ $transport->pluginId }}" @selected($chosenTransport === $transport->pluginId)>{{ $transport->name }}{{ isset($tiedAt[$transport->pluginId]) ? ', replacing '.$tiedAt[$transport->pluginId] : '' }}</option>
                                        @endforeach
                                    </select>
                                    @if ($faults->fieldFor('chatAccount', 'pluginId') !== null)
                                        <div class="invalid-feedback" id="chatAccount-pluginId-error">{{ $faults->fieldFor('chatAccount', 'pluginId') }}</div>
                                    @endif
                                </div>
                                @foreach ($takingTies as $transport)
                                    @if (isset($tiedAt[$transport->pluginId]))
                                        <p class="text-secondary" data-testid="tieReplaces">On {{ $transport->name }} the person is linked to {{ $tiedAt[$transport->pluginId] }}. Linking another account replaces it.</p>
                                    @endif
                                @endforeach
                                @include('admin.shared.field', ['form' => 'chatAccount', 'field' => 'account', 'name' => 'account', 'label' => 'Their account ID on the chat service', 'required' => true, 'autocomplete' => 'off', 'value' => ''])
                                <button type="submit" class="btn btn-primary">Link the account</button>
                            </form>
                        @endif
                        @if (! $chatTransports instanceof ShownRefusal && $notTakingTies !== [])
                            <p class="text-secondary mt-3 mb-0" data-testid="noTiesAt">Cannot link accounts right now: {{ implode(', ', array_map(static fn ($transport): string => $transport->name, $notTakingTies)) }}.</p>
                        @endif
                    </x-card>
                @endif

                @if ($may['members.person.refresh'] && ($imported || $membershipImported))
                    <x-card title="Import" id="importTitle" testid="importRefresh">
                        @include('admin.shared.formRefusal', ['form' => 'refresh'])
                        @if ($refreshRun instanceof ShownRefusal)
                            <x-refusal :refusal="$refreshRun" />
                        @elseif ($refreshRun !== null)
                            <div @class(['alert', 'alert-danger' => $refreshRun->state === ImportRunState::Failed, 'alert-info' => $refreshRun->state !== ImportRunState::Failed]) role="status" data-testid="refreshRun">
                                @switch ($refreshRun->state)
                                    @case (ImportRunState::Waiting)
                                        The import is waiting to start.
                                        @break
                                    @case (ImportRunState::Running)
                                        The import is running.
                                        @break
                                    @case (ImportRunState::Finished)
                                        The import finished <x-moment :at="$refreshRun->finishedAt" />: {{ $refreshRun->changedCount }} changed, {{ $refreshRun->madeCount }} added, {{ $refreshRun->unchangedCount }} already up to date.
                                        @break
                                    @case (ImportRunState::Failed)
                                        The import failed: {{ $refreshRun->failure ?? 'no reason was given.' }}
                                        @break
                                    @default
                                        The import is {{ strtolower(Words::of($refreshRun->state)) }}.
                                @endswitch
                            </div>
                        @endif
                        @if ($imported && $person->importedAt !== null)
                            <p data-testid="importedAt">Their details were last imported <x-moment :at="$person->importedAt" />.</p>
                        @elseif ($imported)
                            <p data-testid="importedAt">Their details have not been imported yet.</p>
                        @endif
                        @foreach ($importedMemberships as $membership)
                            <p data-testid="membershipBroughtAt">
                                @if ($membership->lastBroughtAt !== null)
                                    Their {{ $membership->plan->name }} membership was last imported <x-moment :at="$membership->lastBroughtAt" />.
                                @else
                                    Their {{ $membership->plan->name }} membership is managed in the system you are importing from. It has not been imported yet.
                                @endif
                            </p>
                        @endforeach
                        <p>Changes made in the other system show here after the next import. You can also import this person now.</p>
                        <form method="post" action="{{ route('admin.people.importRefresh', ['personId' => $person->id]) }}">
                            @csrf
                            <button type="submit" class="btn btn-primary">Import this person now</button>
                        </form>
                    </x-card>
                @endif

                @if ($may['members.person.list'] && ($may['members.guardian.manage'] || $mayMerge))
                    <x-card title="Find another person" id="findTitle" testid="findPerson">
                        <form method="get" action="{{ route('admin.people.show', ['personId' => $person->id]) }}" class="mb-3" role="search" aria-label="Find another person">
                            <label class="form-label" for="find">Name or email</label>
                            <div class="input-group">
                                <input type="search" class="form-control" id="find" name="find" value="{{ $find ?? '' }}" autocomplete="off">
                                <button type="submit" class="btn btn-secondary">Find</button>
                            </div>
                            <div class="form-hint">Find a person to add as a guardian or to merge into this one.</div>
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
                                                <x-confirm-action :id="'addGuardian-'.$other->id" label="Add as guardian" confirm="Add as guardian" tone="primary" small level="3"
                                                                  :title="'Add '.$other->name.' as '.$person->name.'\'s guardian?'"
                                                                  :action="route('admin.people.guardians.add', ['personId' => $person->id])">
                                                    <x-slot:fields><input type="hidden" name="guardianPersonId" value="{{ $other->id }}"></x-slot:fields>
                                                    <p class="mb-0">{{ $other->name }}@if (is_string($other->email)) ({{ $other->email }})@endif becomes {{ $person->name }}'s guardian and can see and manage {{ $person->name }}'s record.</p>
                                                </x-confirm-action>
                                            @endif
                                            @if ($mayMerge)
                                                <a class="btn btn-sm btn-outline-secondary" href="{{ route('admin.people.merge', ['personId' => $person->id, 'mergedPersonId' => $other->id]) }}">Review a merge</a>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                                <x-admin.pager :first="$findCursor !== null ? route('admin.people.show', ['personId' => $person->id, 'find' => $find]) : null" :next="$found->nextCursor !== null ? route('admin.people.show', ['personId' => $person->id, 'find' => $find, ShowPerson::FIND_CURSOR => $found->nextCursor]) : null" label="Pages of the people found" />
                            @endif
                        @endif
                    </x-card>
                @endif

                @if ($duplicates !== null)
                    <x-card title="Possible duplicates" id="duplicatesTitle" testid="duplicates">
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
                    </x-card>
                @endif
            </x-grid>

            @if ($messages !== null)
                <section class="card" aria-labelledby="messagesTitle" data-testid="messages">
                    <div class="card-header"><h2 class="card-title" id="messagesTitle">Messages</h2></div>
                    @if ($messages instanceof ShownRefusal)
                        <div class="card-body"><x-refusal :refusal="$messages" /></div>
                    @elseif ($messages->items === [])
                        <x-empty testid="noMessages">No message was sent.</x-empty>
                    @else
                        <x-table label="Messages" :headings="['Notification', 'Sent by', 'Sent', 'Status']">
                            @foreach ($messages->items as $message)
                                <tr>
                                    <td>
                                        {{ $message->notificationKey !== null ? $noticeWords($message->notificationKey) : '—' }}
                                        @if ($message->test)
                                            <span class="badge bg-info-lt" data-testid="testMessage">An admin's test</span>
                                        @endif
                                    </td>
                                    <td>{{ $channelWords($message->channel) }}</td>
                                    <td><x-moment :at="$message->sentAt" /></td>
                                    <td>{{ $stateWords($message->state) }}</td>
                                </tr>
                            @endforeach
                        </x-table>
                    @endif
                    @if (! $messages instanceof ShownRefusal)
                        <x-admin.pager footer :first="$cursors['messages'] !== null ? route('admin.people.show', $pageQuery('messages', null)) : null" :next="$messages->nextCursor !== null ? route('admin.people.show', $pageQuery('messages', $messages->nextCursor)) : null" label="Pages of the messages" />
                    @endif
                </section>
            @endif

            @if ($history !== null)
                <section class="card" aria-labelledby="historyTitle" data-testid="history">
                    <div class="card-header">
                        <h2 class="card-title" id="historyTitle">History</h2>
                        <div class="card-actions btn-list">
                            <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.audit', ['aboutPersonId' => $person->id]) }}">The whole history</a>
                            <a class="btn btn-outline-secondary btn-sm" href="{{ route('admin.audit', ['actorPersonId' => $person->id]) }}">What they did</a>
                        </div>
                    </div>
                    @if ($history instanceof ShownRefusal)
                        <div class="card-body"><x-refusal :refusal="$history" /></div>
                    @elseif ($history->items === [])
                        <x-empty testid="noHistory">Nothing is recorded about this person yet.</x-empty>
                    @else
                        <ul class="list-group list-group-flush">
                            @foreach ($history->items as $entry)
                                <li class="list-group-item" data-testid="historyEntry">
                                    <div>{{ $entry->operationId !== null ? Words::of($entry->operationId) : Words::of($entry->record->kind).': '.strtolower(Words::of($entry->kind)) }}</div>
                                    <div class="text-secondary small">
                                        <span data-testid="historyActed">{{ $entry->actor->personId === $person->id ? 'By this person' : 'By someone else' }}</span> ·
                                        <x-moment :at="$entry->at" />
                                        @if ($entry->changes !== [])
                                            · Changed: {{ implode(', ', array_map(static fn ($change): string => strtolower(Words::of($change->field)), $entry->changes)) }}
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            @endif
        </div>
    </x-split>
</x-layouts.admin>
