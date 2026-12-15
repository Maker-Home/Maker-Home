{{--
    One person's page (App\Http\Controllers\Admin\People\ShowPerson, ADM-2, PAY-32), laid out as a record's page
    is (D317): eight tabs under its head (<x-record-head>, the part #personHead), which stays in view, the
    sections taking the page's whole width. Everything the page shows is on it when it opens: no tab is read later, one section is shown at a time, and the open tab is
    kept in the address's fragment (public/assets/recordHead.js); with script off every section stands on the
    page and each tab jumps to it. The page is the person's form: the Details section
    (admin.people.detailsSection) is the form the head's Save sends (ShowPerson::FORM_ID), and Discard reads
    the page again to put every field back. $saveWhyOff is the kit's sentence where the caller may change
    nothing of the person: Save is then drawn disabled with it. A form sent back with a refusal starts with
    its changes not saved, and the head opens the tab of the first field at fault.

    The head: the stepping ($steps, <x-stepping>, the page's one way back: opened from the list of people it
    draws Back with the way to step through it; opened from another page of the admin screens, Back alone to
    that page; otherwise Back alone to People with nothing set); the person's photo at the left of the name
    ($personPhoto, a data: address, where the page read it, and otherwise the kit's mark for a person); the
    display name, and under it in small type their email address, a link to write to it, marked "Email not
    confirmed" where the read says it is not, and their phone, a link to call it, each left out where the read
    gave none; and beside the name, which a narrow screen keeps behind the mark in the tone of the person's standing, red
    while they are suspended: "Legal name:" and the legal name where the read gave it and the two differ
    (MEM-13), whose ID check stands on the ID check card of the Overview tab and not in the head; the standing; "Suspended" while they are; the
    plan with the day it is paid through; and while they are suspended, when and why, and who suspended them,
    a link to their page, where the read names them (MEM-10). Message stands before More: it opens the form
    that writes to the person (App\Http\Controllers\Admin\People\ShowSendAdminMessage) in a modal, as the
    Messages card's does, and redraws that card, drawn disabled for a caller who may not send it
    (sendAdminMessage); below the kit's small breakpoint it is the first line of More. More holds Merge, which opens Merge records, the
    search for the record to merge into this one, in a modal, whose Review leads on to the page that compares
    the two; Reset second factor, where the read answered that one is set up, whose box says that the
    person's personal access tokens keep working and, for a caller who may revoke them ($signInsRevocable),
    that they are revoked on the Sign-ins and tokens card; Set temporary password (SEC-69), drawn disabled
    with why on the caller's own page and where they have no sign-in address (a system admin's record is the
    server's to refuse, since the page reads no one's roles but in the Roles card of the Account tab), whose form is marked shown once and answers with the page
    that shows the password once (admin.people.temporaryPassword), never in place; Resend confirmation email, which sends the link
    that confirms their email address again with the idempotency key $emailLinkKey (SEC-14), drawn disabled
    with why where they have no email address or it is confirmed; a divider; then Suspend or Reinstate where
    the read answered whether they are suspended. Each is drawn disabled for a caller who may not make its
    call (mergePeople or mergePeopleWithSignIn, resetSecondFactor, setTemporaryPassword, sendEmailConfirmationLink, suspendPerson,
    reinstatePerson), and each but Set temporary password acts in place (public/assets/parts.js), naming every part of the page that
    shows the same fact and the part that holds the form where it moves the person's version tag
    (ShowPerson::STANDING, ShowPerson::SECOND_FACTOR, ShowPerson::EMAIL). Suspend and Reinstate carry the
    person's version tag as the page read it (App\Support\Admin\RecordTags). The refusals of More's acts stand
    under the head, in the part #personActs. Each press that redraws the head carries the list the page was
    opened from ($fromList) and comes back to it, so the head keeps Previous, Next and the place.

    The tabs, by $sections (App\Support\Admin\PersonSections), in the order an admin opens them, Billing with
    "Overdue" beside its tab while the person's balance has an amount past its due day. A section the caller
    may not open stands with its heading and the kit's sentence for a part the person lacks the permission
    for, and none of its reads was made; it still draws, empty, each part a press of the page names, so every
    press redraws in place.
    - Overview, open by default: the Getting started card while a membership, the agreements, a sign-in or the
      orientation is still to do (admin.people.gettingStartedCard), then the memberships, the agreements, the ID
      check card, the Affiliations card, the Guardians card and the recurring items, one under another, with
      the Household card in the side column (admin.people.householdCard).
    - Billing: the account refused is drawn in the section in the server's words; otherwise the Balance card
      (admin.money.billing.balanceCard), its cards (admin.money.billing.payer), the Recovery cases and Credit
      paid out cards (admin.money.billing.casesCard, admin.money.billing.payoutsCard), with the saved card
      under them (admin.money.billing.payerSummary), and, for a person who may read the postings to the books,
      the card Books (admin.money.accounting.payeesCard).
    - Access: the Certifications and Access cards cards, with the Badge card and the Scans card, the way to
      the person's scans at doors and machines, under them.
    - Events (the id registrations): the Registrations card, with the No-shows card in the side column.
    - Violations: the Violations card, then the Tally and the Last review side by side
      (admin.violations.personSection); for a caller who may not read violations its tab is drawn disabled with
      the kit's sentence, and no section is drawn.
    - Messages: the Messages card, with the Channels card in the side column.
    - Details: the form (admin.people.detailsSection), with the Photo and Private photo cards beside it.
    - Account: the Sign-in, Sign-ins and tokens, Roles and Import cards.
    - Activity: the Activity card, with Confirm it's you where the server holds lines back until the caller
      confirms it is them, and the History card in the side column.

    Each card is a partial of its own, which reads only what the page's reads gave, and each is a part of the
    page, drawn always, empty where it shows nothing. Every list pages as it did on its own: each pager keeps
    the page's other cursors in its link (ShowPerson::KEPT) and redraws every paged card together
    (ShowPerson::PAGED), so the address describes the screen. $looksLike are the people a person just made
    looks like. The page loads public/assets/recordHead.js for the head.
--}}
@use('App\Http\Controllers\Admin\People\ShowPerson')
@use('App\Http\Controllers\Admin\People\SuspendPerson')
@use('App\Http\Controllers\Admin\People\ReinstatePerson')
@use('App\Support\Admin\PersonSections')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $paidThrough = $person->paidThrough === null ? null : \App\Support\Admin\MembershipWords::day($person->paidThrough);
    $standing = $person->status instanceof \BackedEnum ? (\App\ApiClient\MembershipStatus::tryFrom((string) $person->status->value) ?? (string) $person->status->value) : $person->status;
    $tone = $person->suspended === true ? \App\Enums\Tone::Danger : ($standing !== null ? \App\Support\Admin\MembershipWords::standingTone($standing) : \App\Enums\Tone::Neutral);
    $pagedParts = ShowPerson::PAGED;
    // The list the page was opened from, which every act that redraws the head carries back, so its stepping stays.
    $fromList = \App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request());
    // Where the page was opened from, which a form opened in a modal carries back.
    $kept = \App\Support\Admin\Lists\OpenedFrom::keptOrSent(request());
    // Resend confirmation email applies where an address on record is not confirmed; it says why where not.
    $emailLinkWhyOff = match (true) {
        ! $currentPerson->mayCallAs('sendEmailConfirmationLink', $relationships) => \App\Support\Kit\NoPermission::WORDS,
        $person->email === null || $person->contactPoints === null => 'They have no email address.',
        $person->emailConfirmed !== false => 'Their email address is confirmed.',
        default => null,
    };
    // Set temporary password needs a sign-in address to sign in with; it says why where there is none.
    $temporaryWhyOff = match (true) {
        ! $currentPerson->mayCallAs('setTemporaryPassword', []) => \App\Support\Kit\NoPermission::WORDS,
        $ownRecord => 'This is you. Change your password under Sign-in and security.',
        $person->signInAddress === null => 'They have no sign-in address.',
        default => null,
    };
@endphp
<x-layouts.admin :title="$person->displayName">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$person->displayName" :steps="$steps" :sections="$sections->sections" :flags="$sections->flags" :disabled="$sections->disabled" part="personHead" :tone="$tone"
                   :form="ShowPerson::FORM_ID" :save-why-off="$saveWhyOff" :discard="route(ShowPerson::ROUTE, ['personId' => $person->id, ...$fromList])" :redraw="ShowPerson::DETAILS" :changed="$faults->form === 'details'">
        <x-slot:line>
            @if ($person->legalName !== null && $person->legalName !== $person->displayName)
                <span data-testid="legalNameLine">Legal name: {{ $person->legalName }}</span>
            @endif
            @if ($person->status !== null)
                @include('admin.people.standing', ['standing' => $person->status])
            @endif
            @if ($person->suspended === true)
                <x-status tone="danger" data-testid="suspendedBadge">Suspended</x-status>
            @endif
            @if ($person->plan !== null)
                <span data-testid="planLine">{{ $person->plan->name }}@if ($paidThrough !== null), paid through {{ $paidThrough }}@endif</span>
            @endif
            @if ($person->suspension !== null)
                <span data-testid="suspensionLine">Suspended <x-moment :at="$person->suspension->suspendedAt" />. Reason: {{ $person->suspension->reason }}@if ($person->suspension->suspendedBy !== null){{ preg_match('/[.!?]$/u', $person->suspension->reason) === 1 ? '' : '.' }} Suspended by <x-person-link :person="$person->suspension->suspendedBy" plain data-testid="suspendedBy" />.@endif</span>
            @endif
        </x-slot:line>
        <x-slot:picture>
            @if (is_string($personPhoto ?? null))
                <img class="mh-form-photo" src="{{ $personPhoto }}" alt="{{ $person->displayName }}'s photo" data-testid="headPhoto">
            @else
                <span class="mh-form-photo mh-form-photo--none" aria-hidden="true" data-testid="headPhotoNone"><x-icon name="user" /></span>
            @endif
        </x-slot:picture>
        <x-slot:facts>
            @if ($person->email !== null)
                <span data-testid="headEmail"><span class="visually-hidden">Email: </span><a href="mailto:{{ $person->email }}">{{ $person->email }}</a>@if ($person->emailConfirmed === false) <x-status tone="warning" data-testid="headEmailNotConfirmed">Email not confirmed</x-status>@endif</span>
            @endif
            @if ($person->phone !== null && $person->phone !== '')
                <span data-testid="headPhone"><span class="visually-hidden">Phone: </span><a href="tel:{{ $person->phone }}">{{ $person->phone }}</a></span>
            @endif
        </x-slot:facts>
        <x-slot:buttons>
            <x-button small :href="route('admin.people.adminMessages.create', ['personId' => $person->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\People\PersonMessagesReader::MESSAGES" operation="sendAdminMessage" testid="headMessage">Message</x-button>
        </x-slot:buttons>
        <x-slot:actions>
            <x-permitted-action item operation="sendAdminMessage" label="Message" testid="headMessageItem" class="mh-record-head__narrow">
                <x-dropdown.item :href="route('admin.people.adminMessages.create', ['personId' => $person->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\People\PersonMessagesReader::MESSAGES" class="mh-record-head__narrow" testid="headMessageItem">Message</x-dropdown.item>
            </x-permitted-action>
            <x-dropdown.divider class="mh-record-head__narrow" />
            <x-dropdown.item :href="route('admin.people.merges.find', ['personId' => $person->id, ...$fromList])" modal operation="mergePeople|mergePeopleWithSignIn" also="listPeople" testid="merge" data-mh-page>Merge</x-dropdown.item>
            @if ($person->secondFactorSetUp === true)
                <x-permitted-action item operation="resetSecondFactor" label="Reset second factor" testid="resetSecondFactor">
                    <x-confirm-action item id="resetSecondFactor" testid="resetSecondFactor" label="Reset second factor" confirm="Reset"
                                      :title="'Reset '.$person->displayName.'\'s second factor?'"
                                      :action="route('admin.signInSessions.reset', ['personId' => $person->id, ...$fromList])"
                                      :target="\App\Http\Controllers\Admin\People\ShowPerson::SECOND_FACTOR">
                        <x-slot:fields>@foreach ($fromList as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                        <p>They are signed out everywhere and set up a new one at their next sign-in.</p>
                        <p class="mb-0" data-testid="tokensKeepWorking">Their personal access tokens keep working.@if ($signInsRevocable) Revoke them on the Sign-ins and tokens card if this account may be in the wrong hands.@endif</p>
                    </x-confirm-action>
                </x-permitted-action>
            @endif
            <x-permitted-action item operation="setTemporaryPassword" :when="$temporaryWhyOff === null" :words="$temporaryWhyOff ?? ''" label="Set temporary password" testid="temporaryPassword">
                <x-confirm-action item id="temporaryPassword" testid="temporaryPassword" label="Set temporary password" confirm="Set password"
                                  :title="'Set a temporary password for '.$person->displayName.'?'"
                                  :action="route('admin.signInSessions.temporaryPassword', ['personId' => $person->id, ...$fromList])" page shown-once>
                    <x-slot:fields>@foreach ($fromList as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                    <p>Their password stops working and they are signed out everywhere. The next page shows the new one once, for you to give them.</p>
                    <p class="mb-0">They sign in with it once and choose a new password. You may be asked to confirm it is you.</p>
                </x-confirm-action>
            </x-permitted-action>
            <x-permitted-action item operation="sendEmailConfirmationLink" :relationships="$relationships" :when="$emailLinkWhyOff === null" :words="$emailLinkWhyOff ?? ''" label="Resend confirmation email" testid="emailLink">
                <form method="post" action="{{ route('admin.people.emailLink', ['personId' => $person->id, ...$fromList]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\People\ShowPerson::EMAIL }}" data-testid="emailLink">
                    @csrf
                    @foreach ($fromList as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $emailLinkKey }}">
                    <x-dropdown.item>Resend confirmation email</x-dropdown.item>
                </form>
            </x-permitted-action>
            @if ($person->suspended !== null)
                <x-dropdown.divider />
            @endif
            @if ($person->suspended === true)
                <x-permitted-action item operation="reinstatePerson" label="Reinstate" testid="reinstate">
                    <x-confirm-action item id="reinstate" testid="reinstate" label="Reinstate" tone="primary" confirm="Reinstate"
                                      :title="'Reinstate '.$person->displayName.'?'"
                                      :action="route('admin.people.reinstate', ['personId' => $person->id, ...$fromList])"
                                      :target="\App\Http\Controllers\Admin\People\ShowPerson::STANDING"
                                      :etag="RecordTags::forForm(request(), ReinstatePerson::FORM, $person->etag)">
                        <x-slot:fields>@foreach ($fromList as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                        <p class="mb-0">Their standing returns to what their payments give.</p>
                    </x-confirm-action>
                </x-permitted-action>
            @elseif ($person->suspended === false)
                <x-permitted-action item operation="suspendPerson" label="Suspend" testid="suspend">
                    <x-confirm-action item id="suspend" testid="suspend" label="Suspend" confirm="Suspend"
                                      :title="'Suspend '.$person->displayName.'?'"
                                      :action="route('admin.people.suspend', ['personId' => $person->id, ...$fromList])"
                                      :target="\App\Http\Controllers\Admin\People\ShowPerson::STANDING"
                                      :etag="RecordTags::forForm(request(), SuspendPerson::FORM, $person->etag)"
                                      :open="$faults->form === 'suspend'">
                        <x-slot:fields>@foreach ($fromList as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                        <p>They lose access now and are signed out everywhere.</p>
                        <x-field form="suspend" :faults="$faults" field="reason" label="Reason" type="textarea" value="" required />
                    </x-confirm-action>
                </x-permitted-action>
            @endif
        </x-slot:actions>
    </x-record-head>
    <div class="mh-record">
        <div id="personActs" data-mh-part>
            @include('admin.shared.formRefusal', ['form' => 'suspend'])
            @include('admin.shared.formRefusal', ['form' => 'reinstate'])
            @include('admin.shared.formRefusal', ['form' => 'emailLink'])
        </div>
        @if ($looksLike !== [])
            <x-alert tone="warning" title="This person looks like someone already on record" data-testid="looksLike">
                <ul class="mb-0">
                    @foreach ($looksLike as $other)
                        <li>
                            <x-person-link :person="$other" />
                            · <x-permitted-action operation="mergePeople|mergePeopleWithSignIn" label="Review a merge" testid="reviewMerge" small><a href="{{ route('admin.people.merge', ['personId' => $other->id, 'mergedPersonId' => $person->id]) }}" data-testid="reviewMerge">Review a merge</a></x-permitted-action>
                        </li>
                    @endforeach
                </ul>
            </x-alert>
        @endif

        <x-record-section :id="PersonSections::OVERVIEW" title="Overview" testid="sectionOverview">
            @include('admin.people.gettingStartedCard')
            @include('admin.people.membershipsCard')
            @include('admin.people.agreementsCard', ['agreements' => $agreements, 'personId' => $person->id, 'personName' => $person->displayName, 'shown' => $agreementsShown, 'zone' => $zone])
            @include('admin.people.identityChecksCard', ['checks' => $identityChecks, 'own' => $ownRecord, 'zone' => $zone])
            @include('admin.affiliations.card', ['affiliations' => $affiliations, 'own' => $ownRecord, 'zone' => $zone])
            @include('admin.people.guardiansCard')
            @include('admin.store.personCard', ['holdings' => $recurringItems, 'personId' => $person->id])
            <x-slot:side>
                @include('admin.people.householdCard')
            </x-slot:side>
        </x-record-section>

        <x-record-section :id="PersonSections::BILLING" title="Billing" testid="sectionBilling">
            @if (! $sections->opens(PersonSections::BILLING))
                <x-empty testid="noPermission">{{ $sections->closedWords(PersonSections::BILLING) }}</x-empty>
                @include('admin.money.billing.closedParts')
            @elseif ($accountRefused !== null)
                <x-card title="Account" id="personAccountTitle" testid="accountRefused"><x-refusal :refusal="$accountRefused" /></x-card>
                @include('admin.money.billing.closedParts')
            @else
                @include('admin.money.billing.balanceCard')
                @include('admin.money.billing.payer')
                @include('admin.money.billing.casesCard')
                @include('admin.money.billing.payoutsCard')
                @include('admin.money.billing.payerSummary')
                @if ($payees !== null || $payeesRefusal !== null)
                    @include('admin.money.accounting.payeesCard')
                @endif
            @endif
        </x-record-section>

        <x-record-section :id="PersonSections::ACCESS" title="Access" testid="sectionAccess">
            @if (! $sections->opens(PersonSections::ACCESS))
                <x-empty testid="noPermission">{{ $sections->closedWords(PersonSections::ACCESS) }}</x-empty>
                <div id="personCertifications" data-mh-part hidden></div>
                <div id="personAccessCards" data-mh-part hidden></div>
                <div id="personBadge" data-mh-part hidden></div>
            @else
                @include('admin.certifications.personCard', ['holdings' => $certifications, 'personId' => $person->id, 'mayGrant' => $mayGrant, 'mayRevoke' => $mayRevoke, 'zone' => $zone])
                @include('admin.people.accessCardsCard')
                @include('admin.people.badgeCard')
                <x-card title="Scans" id="personScansTitle" testid="scans">
                    <x-button :href="route('admin.accessRecords', ['personId' => $person->id, 'action' => \App\ApiClient\AccessAction::Start->value])" testid="scansLink" operation="listAccessRecords">Scans at doors and machines</x-button>
                </x-card>
            @endif
        </x-record-section>

        <x-record-section :id="PersonSections::REGISTRATIONS" title="Events" testid="sectionRegistrations">
            @if (! $sections->opens(PersonSections::REGISTRATIONS))
                <x-empty testid="noPermission">{{ $sections->closedWords(PersonSections::REGISTRATIONS) }}</x-empty>
                <div id="personRegistrations" data-mh-part hidden></div>
                <div id="noShowHistory" data-mh-part hidden></div>
            @else
                @include('admin.people.registrationsCard')
                <x-slot:side>
                    @include('admin.noShows.personCard', ['history' => $noShowHistory, 'personId' => $person->id, 'mayDecide' => $mayDecide, 'zone' => $zone, 'pagedParts' => ShowPerson::PAGED, 'pagerFilters' => ShowPerson::KEPT])
                </x-slot:side>
            @endif
        </x-record-section>

        @if ($sections->opens(PersonSections::VIOLATIONS))
            @include('admin.violations.personSection')
        @else
            <div id="personViolations" data-mh-part hidden></div>
        @endif

        <x-record-section :id="PersonSections::MESSAGES" title="Messages" testid="sectionMessages">
            @if (! $sections->opens(PersonSections::MESSAGES))
                <x-empty testid="noPermission">{{ $sections->closedWords(PersonSections::MESSAGES) }}</x-empty>
                <div id="messagesList" data-mh-part hidden></div>
                <div id="personChannels" data-mh-part hidden></div>
            @else
                @include('admin.people.messagesCard')
                <x-slot:side>
                    @include('admin.people.channelsCard')
                </x-slot:side>
            @endif
        </x-record-section>

        @include('admin.people.detailsSection')

        <x-record-section :id="PersonSections::ACCOUNT" title="Account" testid="sectionAccount">
            @include('admin.people.signInCard')
            @include('admin.people.signInsCard')
            @include('admin.people.rolesCard')
            @include('admin.people.importCard')
        </x-record-section>

        <x-record-section :id="PersonSections::ACTIVITY" title="Activity" testid="sectionActivity">
            @if (! $sections->opens(PersonSections::ACTIVITY))
                <x-empty testid="noPermission">{{ $sections->closedWords(PersonSections::ACTIVITY) }}</x-empty>
                <div id="personActivity" data-mh-part hidden></div>
            @else
                @include('admin.people.activityCard')
                <x-slot:side>
                    @include('admin.people.historyCard')
                </x-slot:side>
            @endif
        </x-record-section>

    </div>
</x-layouts.admin>
