{{--
    The Certifications card of the Access section of a person's page
    (App\Http\Controllers\Admin\People\PersonAccessReader, CERT-4, CERT-6, CERT-9). $holdings is the first
    page of listPersonCertificationHoldings, a refusal where the list was refused, or null where the admin may
    not see holdings, which draws nothing; $zone is the organization's time zone, which the day of a grant is
    told in. A grant's note and what it was granted without are one line, cut short, its whole as the line's
    title (App\Support\Admin\CertificationWords::note()). Revoke is drawn on each holding not revoked and
    Grant in the head, each opening its form in a modal and drawn disabled, with the kit's sentence, where the
    admin lacks its permission. The card is the part personCertifications, which the save of either form
    redraws in place with the Getting started card (personGettingStarted), so it is drawn empty where nothing
    is drawn, so that a press can redraw it.
--}}
@use('App\Enums\CertificationState')
@use('App\Support\Admin\CertificationWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Api\ShownRefusal')
@if ($holdings !== null)
    <section id="personCertifications" data-mh-part class="card" aria-labelledby="personCertificationsTitle" data-testid="certifications">
        <div class="card-header">
            <h2 class="card-title" id="personCertificationsTitle">Certifications</h2>
            <div class="card-actions">
                <x-button :href="route('admin.people.certifications.create', ['personId' => $personId, ...($fromList ?? [])])" modal target="personCertifications personGettingStarted" testid="grantCertification" operation="grantCertification">Grant</x-button>
            </div>
        </div>
        @if ($holdings instanceof ShownRefusal)
            <div class="card-body"><x-refusal :refusal="$holdings" /></div>
        @elseif ($holdings->items === [])
            <x-empty testid="noCertificationsHeld">No certifications, now or before.</x-empty>
        @else
            <x-table label="Certifications" :headings="['Certification', 'Status', 'Valid until', 'Granted', 'Note', 'Revoke']" actions>
                @foreach ($holdings->items as $holding)
                    @php($note = CertificationWords::note($holding->lastGrant))
                    <tr data-testid="personCertification">
                        <td><a href="{{ route('admin.certifications.show', ['certificationId' => $holding->certification->id]) }}" data-testid="personCertificationName">{{ $holding->certification->name }}</a></td>
                        <td data-testid="personCertificationState">
                            <x-status :tone="CertificationWords::stateTone($holding->state)">{{ CertificationWords::stateWord($holding->state) }}</x-status>
                            @if ($holding->revocation !== null)
                                <div class="small" data-testid="personCertificationReason">Reason: {{ $holding->revocation->reason }}</div>
                            @elseif ($holding->refresher !== null && CertificationWords::state($holding->state) !== CertificationState::Current)
                                <div class="small" data-testid="personCertificationRefresher">Refresher due: {{ $holding->refresher->program->name }}, @if ($holding->refresher->nextSession !== null)next class <x-moment :at="$holding->refresher->nextSession->startsAt" />@else{{ 'no class scheduled' }}@endif</div>
                            @endif
                        </td>
                        <td data-testid="personCertificationUntil">
                            @if ($holding->revocation !== null)
                                <x-moment :at="$holding->revocation->revokedAt" />
                            @else
                                {{ MembershipWords::day($holding->validUntil, 'Does not expire') }}
                            @endif
                        </td>
                        <td data-testid="personCertificationGranted">{{ CertificationWords::methodWords($holding->lastGrant) }}, {{ MembershipWords::day(CertificationWords::grantedOn($holding->lastGrant, $zone)) }}</td>
                        <td data-testid="personCertificationNote">@if ($note !== null)<span title="{{ $note }}">{{ CertificationWords::noteShown($holding->lastGrant) }}</span>@else—@endif</td>
                        <td>
                            @if (CertificationWords::revocable($holding))
                                <x-permitted-action operation="revokeCertificationHolding" label="Revoke" testid="revokeCertification" small>
                                    <x-button variant="danger" small :href="route('admin.certificationHoldings.revoke', ['certificationHoldingId' => $holding->id, ...($fromList ?? [])])" :of="$holding->certification->name" modal target="personCertifications personGettingStarted" testid="revokeCertification">Revoke</x-button>
                                </x-permitted-action>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
    </section>
@else
    <div id="personCertifications" data-mh-part></div>
@endif
