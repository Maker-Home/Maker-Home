{{--
    The people on a plan that covers more than one person (docs/design.md MEM-2, D271, D273), on the member's
    Billing page and on the admin's membership page: drawn only where the API gives the membership's people,
    which it gives to the payer and to an admin who may add people. "People on this plan (2 of 4)" counts the
    payer, each other person and each invitation that waits. Each row has a name, an age group and a status:
    "Added", "Link sent" or "Signed in", or for an adult not yet on it "Invited", "Declined" or "Expired". A child
    who has not signed in also reads that they come in with the payer. A row offers "Send again", with an email
    field only while no link was ever sent, since an address is given once, and "Remove". "Add a person" asks a legal
    name, in one field, an email and an age group, from the organization's age groups, and is drawn only while the
    plan has a place free. A plan that covers one person, with nobody else on it, draws no card.

    $planPeople holds: `own` (the payer reads it, or an admin), `routes` (the prefix of the presses' route names),
    `covers` (how many people the plan covers), `bands` (the age each group starts at) and `keys` (the idempotency
    key of each form, by its name).

    Every press acts in place (public/assets/parts.js), on either page: Send again, Remove, behind its "are
    you sure", and Add a person redraw the card, the part PlanPeoplePages::PART, with the refusal of a
    press, or a field at fault, inside it.
--}}
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\PersonNames')
@use('App\Support\Portal\PlanPeoplePages')
@use('App\Support\Portal\PlanPeopleWords')
@use('App\ApiClient\MembershipPersonState')
@php
    $others = $membership->people === null ? 0 : count($membership->people) + count($membership->invitations ?? []);
@endphp
@if ($membership->people !== null && ($planPeople['covers'] > 1 || $others > 0))
    @php
        $routes = $planPeople['routes'];
        $bands = $planPeople['bands'];
        $groups = PlanPeopleWords::groups($bands);
        $refusal = PlanPeoplePages::refusalOf($faults);
        $entered = static fn (string $field): string => $faults->form === PlanPeoplePages::FORM && is_string(old($field)) ? (string) old($field) : '';
    @endphp
    <x-card :title="PlanPeopleWords::heading($membership, $planPeople['covers'])" id="planPeopleTitle" part="planPeople" testid="planPeople">
        @if ($refusal !== null)
            <x-refusal :refusal="$refusal" />
        @endif
        @if ($membership->people === [] && ($membership->invitations ?? []) === [])
            <p class="text-secondary" data-testid="planPeopleNone">Nobody else is on this plan yet.</p>
        @else
            <ul class="list-unstyled mb-4" data-testid="planPeopleRows">
                @foreach ($membership->people as $person)
                    <li class="py-2 border-bottom" data-testid="planPerson">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <strong>{{ $person->person->name }}</strong>
                            @if ($person->ageBand !== null)
                                <span class="text-secondary">{{ PlanPeopleWords::group($person->ageBand, $bands) }}</span>
                            @endif
                            <span class="badge bg-secondary-lt" data-testid="planPersonStatus">{{ PlanPeopleWords::personStatus($person) }}</span>
                        </div>
                        @if (PlanPeopleWords::isChild($person->ageBand, $bands) && $person->state !== MembershipPersonState::SignedIn)
                            <p class="text-secondary small mb-1" data-testid="planPersonComesIn">{{ PlanPeopleWords::comesIn($planPeople['own']) }}</p>
                        @endif
                        <div class="d-flex flex-wrap align-items-end gap-2 mt-1">
                            @if (PlanPeopleWords::maySendAgain($person))
                                <form method="post" action="{{ route($routes.'.people.sendAgain', ['membershipId' => $membership->id, 'personId' => $person->person->id]) }}" class="d-flex flex-wrap align-items-end gap-2" data-testid="sendAgainForm" data-mh-target="{{ \App\Support\Portal\PlanPeoplePages::PART }}">
                                    @csrf
                                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $planPeople['keys']['person.'.$person->person->id] ?? '' }}">
                                    @if ($person->state === MembershipPersonState::Added)
                                        <div>
                                            <label class="form-label small mb-0" for="sendAgain-{{ $person->person->id }}">Email</label>
                                            <input type="email" class="form-control form-control-sm" id="sendAgain-{{ $person->person->id }}" name="email" autocomplete="off" aria-describedby="sendAgain-{{ $person->person->id }}-hint">
                                            <div class="form-hint small" id="sendAgain-{{ $person->person->id }}-hint">A child's email is given once. To change it later, remove them and add them again.</div>
                                        </div>
                                    @endif
                                    <button type="submit" class="btn btn-outline-primary btn-sm">Send again</button>
                                </form>
                            @endif
                            <x-confirm-action :id="'removePerson'.$person->person->id" testid="removePerson" label="Remove" :title="'Remove '.$person->person->name.' from the plan?'" confirm="Remove" small :target="\App\Support\Portal\PlanPeoplePages::PART"
                                              :action="route($routes.'.people.remove', ['membershipId' => $membership->id, 'personId' => $person->person->id])">
                                <p class="text-secondary">Today is their last day on the plan, and they are told. Nothing is refunded or charged.</p>
                            </x-confirm-action>
                        </div>
                    </li>
                @endforeach
                @foreach ($membership->invitations ?? [] as $invitation)
                    <li class="py-2 border-bottom" data-testid="planInvitation">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <strong>{{ $invitation->legalName }}</strong>
                            <span class="text-secondary">{{ PlanPeopleWords::group($invitation->ageBand, $bands) }}</span>
                            <span class="badge bg-secondary-lt" data-testid="planInvitationStatus">{{ PlanPeopleWords::invitationStatus($invitation) }}</span>
                            <span class="text-secondary small">{{ $invitation->email }}</span>
                        </div>
                        <div class="d-flex flex-wrap align-items-end gap-2 mt-1">
                            <form method="post" action="{{ route($routes.'.people.add', ['membershipId' => $membership->id]) }}" data-testid="inviteAgainForm" data-mh-target="{{ \App\Support\Portal\PlanPeoplePages::PART }}">
                                @csrf
                                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $planPeople['keys']['invitation.'.$invitation->id] ?? '' }}">
                                <input type="hidden" name="legalName" value="{{ $invitation->legalName }}">
                                <input type="hidden" name="email" value="{{ $invitation->email }}">
                                <input type="hidden" name="ageBand" value="{{ $invitation->ageBand }}">
                                <input type="hidden" name="again" value="1">
                                <input type="hidden" name="{{ PlanPeoplePages::INVITATION_FIELD }}" value="{{ $invitation->id }}">
                                <button type="submit" class="btn btn-outline-primary btn-sm">Send again</button>
                            </form>
                            <x-confirm-action :id="'removeInvitation'.$invitation->id" testid="removeInvitation" label="Remove" :title="'Remove the invitation to '.$invitation->legalName.'?'" confirm="Remove" small :target="\App\Support\Portal\PlanPeoplePages::PART"
                                              :action="route($routes.'.invitations.cancel', ['membershipId' => $membership->id, 'membershipInvitationId' => $invitation->id])"
                                              :etag="\App\Support\Admin\RecordTags::forForm(request(), null, $invitation->etag)">
                                <p class="text-secondary">Its link stops working, and its place on the plan is free again.</p>
                            </x-confirm-action>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
        @if (1 + $others < $planPeople['covers'])
        <div class="row">
        <div class="col-lg-8 col-xl-6">
        <h3 class="h4">Add a person</h3>
        <form method="post" action="{{ route($routes.'.people.add', ['membershipId' => $membership->id]) }}" autocomplete="off" data-testid="addPersonForm" data-mh-target="{{ \App\Support\Portal\PlanPeoplePages::PART }}">
            @csrf
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $planPeople['keys']['add'] ?? '' }}">
            @include('admin.shared.field', ['form' => PlanPeoplePages::FORM, 'field' => 'legalName', 'name' => 'legalName', 'label' => PersonNames::LEGAL_LABEL, 'required' => true, 'maxlength' => PersonNames::MAX_LENGTH, 'hint' => PersonNames::LEGAL_HINT_OTHER])
            @include('admin.shared.field', ['form' => PlanPeoplePages::FORM, 'field' => 'email', 'name' => 'email', 'label' => 'Email', 'type' => 'email', 'hint' => 'Their own address. An adult is sent an invitation to it. A child may be added without one, and is sent a link to set up their own sign-in where one is given.'])
            @php($bandFault = $faults->fieldFor(PlanPeoplePages::FORM, 'ageBand'))
            <div class="mb-3">
                <label class="form-label required" for="addPerson-ageBand">Age group</label>
                <select @class(['form-select', 'is-invalid' => $bandFault !== null]) id="addPerson-ageBand" name="ageBand" required @if ($bandFault !== null) aria-invalid="true" aria-describedby="addPerson-ageBand-error" @endif>
                    @foreach ($groups as $from => $words)
                        <option value="{{ $from }}" @selected($entered('ageBand') === (string) $from)>{{ $words }}</option>
                    @endforeach
                </select>
                @if ($bandFault !== null)
                    <div class="invalid-feedback" id="addPerson-ageBand-error">{{ $bandFault }}</div>
                @endif
            </div>
            <button type="submit" class="btn btn-primary">Add a person</button>
        </form>
        </div>
        </div>
        @endif
    </x-card>
@endif
