{{--
    The Certifications card of a person's Access tab (App\Http\Controllers\Admin\People\ShowPersonAccess,
    CERT-4, CERT-6, CERT-9), drawn by admin.people.access with one line: $holdings is the first page of
    listPersonCertificationHoldings, by the certification's name, a refusal where it was refused, or null
    where the admin may not see holdings, which draws nothing. Each holding is the kit's card
    (<x-certification>): its state, its last day, how its last grant was made and when, and what it was
    granted without where it was granted by hand past requirements the person did not meet, the grant's
    note where it has one, its refresher
    course with that course's next class where it is not current, and for one revoked when and the reason,
    as plain text. Revoke is drawn on each one not revoked, and Grant in the head; each opens its form in a
    modal, and is drawn disabled, with the kit's sentence, where $mayRevoke or $mayGrant says the admin
    lacks its permission. $zone is the organization's time zone, which the day of a grant is
    told in. The card is a part of the Access tab (personCertifications), which the save of either
    form redraws in place; it is drawn empty where nothing is drawn, so that a press can redraw it.
--}}
@use('App\Support\Admin\CertificationWords')
@use('App\Support\Admin\RequirementWords')
@use('App\Support\Api\ShownRefusal')
@if ($holdings !== null)
    <section id="personCertifications" data-mh-part class="card" aria-labelledby="personCertificationsTitle" data-testid="certifications">
        <div class="card-header">
            <h2 class="card-title" id="personCertificationsTitle">Certifications</h2>
            <div class="card-actions">
                <x-permitted-action operation="grantCertification" label="Grant" testid="grantCertification">
                    <a class="btn btn-outline-primary" href="{{ route('admin.people.certifications.create', ['personId' => $personId]) }}" data-mh-modal data-mh-target="personCertifications" data-testid="grantCertification">Grant</a>
                </x-permitted-action>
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
                                    <a class="btn btn-sm btn-outline-danger" href="{{ route('admin.certificationHoldings.revoke', ['certificationHoldingId' => $holding->id]) }}" data-mh-modal data-mh-target="personCertifications" data-testid="revokeCertification">Revoke<span class="visually-hidden"> {{ $holding->certification->name }}</span></a>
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
