{{--
    The Certifications card of the Access section of a person's page (App\Http\Controllers\Admin\People\PersonAccessReader,
    CERT-4, CERT-6, CERT-9), drawn by admin.people.show with one line: $holdings is the first page of
    listPersonCertificationHoldings, by the certification's name, a refusal where it was refused, or null
    where the admin may not see holdings, which draws nothing. Each holding is the kit's card
    (<x-certification>): its state, its last day, how its last grant was made and when, and what it was
    granted without where it was granted by hand past requirements the person did not meet, the grant's
    note where it has one, its refresher
    course with that course's next class where it is not current, and for one revoked when and the reason,
    as plain text. Revoke is drawn on each one not revoked, and Grant in the head; each opens its form in a
    modal, and is drawn disabled, with the kit's sentence, where $mayRevoke or $mayGrant says the admin
    lacks its permission. $zone is the organization's time zone, which the day of a grant is
    told in. The card is a part of the person's page (personCertifications), which the save of either
    form redraws in place with the Summary of the At a glance column (personSummary), which counts the
    current certifications; it is drawn empty where nothing is drawn, so that a press can redraw it.
--}}
@use('App\Support\Admin\CertificationWords')
@use('App\Support\Admin\RequirementWords')
@use('App\Support\Api\ShownRefusal')
@if ($holdings !== null)
    <section id="personCertifications" data-mh-part class="card" aria-labelledby="personCertificationsTitle" data-testid="certifications">
        <div class="card-header">
            <h2 class="card-title" id="personCertificationsTitle">Certifications</h2>
            <div class="card-actions">
                <x-button :href="route('admin.people.certifications.create', ['personId' => $personId, ...($fromList ?? [])])" modal target="personCertifications personSummary personGettingStarted" testid="grantCertification" operation="grantCertification">Grant</x-button>
            </div>
        </div>
        @if ($holdings instanceof ShownRefusal)
            <div class="card-body"><x-refusal :refusal="$holdings" /></div>
        @elseif ($holdings->items === [])
            <x-empty testid="noCertificationsHeld">No certifications, now or before.</x-empty>
        @else
            <div class="card-body space-y">
                @foreach ($holdings->items as $holding)
                    <x-certification :name="$holding->certification->name" :state="CertificationWords::state($holding->state)"
                                     :valid-until="$holding->validUntil" :renewable-until="$holding->renewableUntil"
                                     :revoked-at="$holding->revocation?->revokedAt" :reason="$holding->revocation?->reason"
                                     :grant-method="CertificationWords::method($holding->lastGrant)" :granted-on="CertificationWords::grantedOn($holding->lastGrant, $zone)"
                                     :granted-without="RequirementWords::grantedWithout($holding->lastGrant->unmetRequirements)"
                                     :note="$holding->lastGrant->note"
                                     :course="$holding->refresher?->course->name" :next-class="$holding->refresher?->nextClass?->startsAt"
                                     :testid="'personCertification'.$loop->index">
                        @if (CertificationWords::revocable($holding))
                            <x-slot:actions>
                                <x-permitted-action operation="revokeCertificationHolding" label="Revoke" testid="revokeCertification" small>
                                    <x-button variant="danger" small :href="route('admin.certificationHoldings.revoke', ['certificationHoldingId' => $holding->id, ...($fromList ?? [])])" :of="$holding->certification->name" modal target="personCertifications personSummary personGettingStarted" testid="revokeCertification">Revoke</x-button>
                                </x-permitted-action>
                            </x-slot:actions>
                        @endif
                    </x-certification>
                @endforeach
            </div>
        @endif
    </section>
@else
    <div id="personCertifications" data-mh-part></div>
@endif
