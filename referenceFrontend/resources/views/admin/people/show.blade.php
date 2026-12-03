{{--
    One person's page (App\Http\Controllers\Admin\People\ShowPerson, ADM-2, PAY-32), one page in seven sections
    under its head (<x-record-head>, the part #personHead), which stays in view. Everything the page shows is
    on it when it opens: no section is read later, and each link of the head jumps to its section. The page
    is the person's form: the Details section (admin.people.detailsSection) is the form the head's Save sends
    (ShowPerson::FORM_ID), and Discard reads the page again to put every field back. $saveWhyOff is the kit's
    sentence where the caller may change nothing of the person: Save is then drawn disabled with it. A form
    sent back with a refusal starts with its changes not saved.

    The head: the stepping ($steps, <x-stepping>, the page's one way back: opened from the list of people it
    draws Back with the way to step through it; opened from another page of the admin screens, Back alone to
    that page; otherwise Back alone to People with nothing set); the display
    name; and beside it, which a narrow screen keeps behind the mark in the tone of the person's standing, red
    while they are suspended: "Legal name:" and the legal name where the read gave it and the two differ
    (MEM-13), marked "ID checked" where an ID check accepted it; the standing; "Suspended" while they are; the
    plan with the day it is paid through; and while they are suspended, when and why, and who suspended them,
    a link to their page, where the read names them (MEM-10). More holds Merge, which opens Merge records, the
    search for the record to merge into this one, in a modal, whose Review leads on to the page that compares
    the two; Reset second factor, where the read answered that one is set up, whose box says that the
    person's personal access tokens keep working and, for a caller who may revoke them ($signInsRevocable),
    that they are revoked on the Sign-ins and tokens card; Resend confirmation email, which sends the link
    that confirms their email address again with the idempotency key $emailLinkKey (SEC-14), drawn disabled
    with why where they have no email address or it is confirmed; a divider; then Suspend or Reinstate where
    the read answered whether they are suspended. Each is drawn disabled for a caller who may not make its
    call (mergePeople or mergePeopleWithSignIn, resetSecondFactor, sendEmailConfirmationLink, suspendPerson,
    reinstatePerson), and each acts in place (public/assets/parts.js), naming every part of the page that
    shows the same fact and the part that holds the form where it moves the person's version tag
    (ShowPerson::STANDING, ShowPerson::SECOND_FACTOR, ShowPerson::EMAIL). Suspend and Reinstate carry the
    person's version tag as the page read it (App\Support\Admin\RecordTags). The refusals of More's acts stand
    under the head, in the part #personActs. Each press that redraws the head carries the list the page was
    opened from ($fromList) and comes back to it, so the head keeps Previous, Next and the place.

    The sections, by $sections (App\Support\Admin\PersonSections), each a link of the head, Billing with
    "Overdue" beside its link while the person's balance has an amount past its due day. A section the caller
    may not open stands with its heading and the kit's sentence for a part the person lacks the permission
    for, and none of its reads was made; it still draws, empty, each part a press of the page names, so every
    press redraws in place.
    - Details: the form (admin.people.detailsSection), with the Photo and Private photo cards beside it.
    - Overview: the main column holds the memberships, the items and the agreements, then the Sign-in,
      Sign-ins and tokens, Roles, Household, Guardians and Import cards; the side holds the ID
      check card.
    - Billing: the account refused is drawn in the section in the server's words; otherwise its cards
      (admin.money.billing.payer), with the summary and the saved card in the side column
      (admin.money.billing.payerSummary).
    - Access: the Certifications, Access cards and Badge cards, and the Scans card, the way to the person's
      scans at doors and machines.
    - Registrations: the Registrations and No-shows cards.
    - Messages: the Messages and Channels cards.
    - Activity: the Activity card, with Confirm it's you where the server holds lines back until the caller
      confirms it is them, and the History card.

    Each card is a partial of its own, which reads only what the page's reads gave, and each is a part of the
    page, drawn always, empty where it shows nothing. Every list pages as it did on its own: each pager keeps
    the page's other cursors in its link (ShowPerson::KEPT) and redraws every paged card together
    (ShowPerson::PAGED), so the address describes the screen. $looksLike are the people a person just made
    looks like. The page loads public/assets/camera.js for the photo fields, and public/assets/recordHead.js
    for the head.
--}}
@use('App\Http\Controllers\Admin\People\ShowPerson')
@use('App\Http\Controllers\Admin\People\SuspendPerson')
@use('App\Http\Controllers\Admin\People\ReinstatePerson')
@use('App\Support\Admin\PersonSections')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $paidThrough = $person->paidThrough === null ? null : (\DateTimeImmutable::createFromFormat('!Y-m-d', $person->paidThrough)?->format('j M Y') ?? $person->paidThrough);
    $standing = $person->standing instanceof \BackedEnum ? (\App\ApiClient\Standing::tryFrom((string) $person->standing->value) ?? (string) $person->standing->value) : $person->standing;
    $tone = $person->suspended === true ? \App\Enums\Tone::Danger : ($standing !== null ? \App\Support\Admin\MembershipWords::standingTone($standing) : \App\Enums\Tone::Neutral);
    $pagedParts = ShowPerson::PAGED;
    // The list the page was opened from, which every act that redraws the head carries back, so its stepping stays.
    $fromList = \App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request());
    // Resend confirmation email applies where an address on record is not confirmed; it says why where not.
    $emailLinkWhyOff = match (true) {
        ! $currentPerson->mayCallAs('sendEmailConfirmationLink', $relationships) => \App\Support\Kit\NoPermission::WORDS,
        $person->email === null || $person->contactPoints === null => 'They have no email address.',
        $person->emailConfirmed !== false => 'Their email address is confirmed.',
        default => null,
    };
@endphp
<x-layouts.admin :title="$person->displayName">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$person->displayName" :steps="$steps" :sections="$sections->sections" :flags="$sections->flags" part="personHead" :tone="$tone"
                   :form="ShowPerson::FORM_ID" :save-why-off="$saveWhyOff" :discard="route(ShowPerson::ROUTE, ['personId' => $person->id, ...$fromList])" :redraw="ShowPerson::DETAILS" :changed="$faults->form === 'details'">
        <x-slot:line>
            @if ($person->legalName !== null && $person->legalName !== $person->displayName)
                <span data-testid="legalNameLine">Legal name: {{ $person->legalName }}@if ($person->legalNameLocked === true) <x-status tone="success" data-testid="legalNameChecked">ID checked</x-status>@endif</span>
            @endif
            @if ($person->standing !== null)
                @include('admin.people.standing', ['standing' => $person->standing])
            @endif
            @if ($person->suspended === true)
                <x-status tone="danger" data-testid="suspendedBadge">Suspended</x-status>
            @endif
            @if ($person->plan !== null)
                <span data-testid="planLine">{{ $person->plan->name }}@if ($paidThrough !== null), paid through {{ $paidThrough }}@endif</span>
            @endif
            @if ($person->suspension !== null)
                <span data-testid="suspensionLine">Suspended <x-moment :at="$person->suspension->suspendedAt" />. Reason: {{ $person->suspension->reason }}@if ($person->suspension->suspendedBy !== null){{ preg_match('/[.!?]$/u', $person->suspension->reason) === 1 ? '' : '.' }} Suspended by <x-person-link :id="$person->suspension->suspendedBy->id" :name="$person->suspension->suspendedBy->name" data-testid="suspendedBy" />.@endif</span>
            @endif
        </x-slot:line>
        <x-slot:actions>
            <x-dropdown.item :href="route('admin.people.merges.find', ['personId' => $person->id, ...$fromList])" modal operation="mergePeople|mergePeopleWithSignIn" also="listPeople" testid="merge" data-mh-page>Merge</x-dropdown.item>
            @if ($person->secondFactorSetUp === true)
                <x-permitted-action item operation="resetSecondFactor" label="Reset second factor" testid="resetSecondFactor">
                    <x-confirm-action item id="resetSecondFactor" testid="resetSecondFactor" label="Reset second factor" confirm="Reset"
                                      :title="'Reset '.$person->displayName.'\'s second factor?'"
                                      :action="route('admin.sessions.reset', ['personId' => $person->id, ...$fromList])"
                                      :target="\App\Http\Controllers\Admin\People\ShowPerson::SECOND_FACTOR">
                        <x-slot:fields>@foreach ($fromList as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                        <p>They are signed out everywhere and set up a new one at their next sign-in.</p>
                        <p class="mb-0" data-testid="tokensKeepWorking">Their personal access tokens keep working.@if ($signInsRevocable) Revoke them on the Sign-ins and tokens card if this account may be in the wrong hands.@endif</p>
                    </x-confirm-action>
                </x-permitted-action>
            @endif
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
                            <x-person-link :id="$other->id" :name="$other->name" />
                            · <x-permitted-action operation="mergePeople|mergePeopleWithSignIn" label="Review a merge" testid="reviewMerge" small><a href="{{ route('admin.people.merge', ['personId' => $other->id, 'mergedPersonId' => $person->id]) }}" data-testid="reviewMerge">Review a merge</a></x-permitted-action>
                        </li>
                    @endforeach
                </ul>
            </x-alert>
        @endif

        @include('admin.people.detailsSection')

        <x-record-section :id="PersonSections::OVERVIEW" title="Overview" testid="sectionOverview">
            @include('admin.people.membershipsCard')
            @include('admin.store.personCard', ['holdings' => $recurringItems, 'personId' => $person->id])
            @include('admin.people.agreementsCard', ['agreements' => $agreements, 'personId' => $person->id, 'personName' => $person->displayName, 'shown' => $agreementsShown, 'zone' => $zone])
            <x-grid>
                @include('admin.people.signInCard')
                @include('admin.people.signInsCard')
                @include('admin.people.rolesCard')
                @include('admin.people.householdCard')
                @include('admin.people.guardiansCard')
                @include('admin.people.importCard')
            </x-grid>
            <x-slot:side>
                @include('admin.people.identityChecksCard', ['checks' => $identityChecks, 'own' => $ownRecord, 'zone' => $zone])
                @include('admin.proofs.card', ['proofs' => $proofs, 'own' => $ownRecord, 'zone' => $zone])
            </x-slot:side>
        </x-record-section>

        <x-record-section :id="PersonSections::BILLING" title="Billing" testid="sectionBilling">
            @if (! $sections->opens(PersonSections::BILLING))
                <x-empty testid="noPermission">{{ $sections->closedWords(PersonSections::BILLING) }}</x-empty>
                <div id="billedList" data-mh-part hidden></div>
                <div id="billingSummary" data-mh-part hidden></div>
            @elseif ($accountRefused !== null)
                <x-card title="Account" id="personAccountTitle" testid="accountRefused"><x-refusal :refusal="$accountRefused" /></x-card>
                <div id="billedList" data-mh-part hidden></div>
                <div id="billingSummary" data-mh-part hidden></div>
            @else
                @include('admin.money.billing.payer')
                <x-slot:side>
                    @include('admin.money.billing.payerSummary')
                </x-slot:side>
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

        <x-record-section :id="PersonSections::REGISTRATIONS" title="Registrations" testid="sectionRegistrations">
            @if (! $sections->opens(PersonSections::REGISTRATIONS))
                <x-empty testid="noPermission">{{ $sections->closedWords(PersonSections::REGISTRATIONS) }}</x-empty>
                <div id="personRegistrations" data-mh-part hidden></div>
                <div id="noShowHistory" data-mh-part hidden></div>
            @else
                @include('admin.people.registrationsCard')
                @include('admin.noShows.personCard', ['history' => $noShowHistory, 'personId' => $person->id, 'mayDecide' => $mayDecide, 'zone' => $zone, 'pagedParts' => ShowPerson::PAGED, 'pagerFilters' => ShowPerson::KEPT])
            @endif
        </x-record-section>

        <x-record-section :id="PersonSections::MESSAGES" title="Messages" testid="sectionMessages">
            @if (! $sections->opens(PersonSections::MESSAGES))
                <x-empty testid="noPermission">{{ $sections->closedWords(PersonSections::MESSAGES) }}</x-empty>
                <div id="messagesList" data-mh-part hidden></div>
                <div id="personChannels" data-mh-part hidden></div>
            @else
                @include('admin.people.messagesCard', ['cursor' => $messagesCursor])
                @include('admin.people.channelsCard')
            @endif
        </x-record-section>

        <x-record-section :id="PersonSections::ACTIVITY" title="Activity" testid="sectionActivity">
            @if (! $sections->opens(PersonSections::ACTIVITY))
                <x-empty testid="noPermission">{{ $sections->closedWords(PersonSections::ACTIVITY) }}</x-empty>
                <div id="personActivity" data-mh-part hidden></div>
            @else
                @include('admin.people.activityCard')
                @include('admin.people.historyCard')
            @endif
        </x-record-section>
    </div>
</x-layouts.admin>
