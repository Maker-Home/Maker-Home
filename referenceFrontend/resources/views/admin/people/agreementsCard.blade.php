{{--
    A person's agreements, on their page (App\Http\Controllers\Admin\People\ShowPerson, AGR-2, AGR-3, AGR-7):
    $agreements is the include `agreements` of the person's read, the first page of where they stand in
    each agreement: null where the admin may not be given it, which draws the card's head alone where
    they may still record a paper signature, and no card otherwise ($shown says which); an IncludeStatus where it waits or could not
    be read, and otherwise the page. Each agreement is a row with its status, and each of its signatures a
    row under it, the newest first, with its version, the day it was signed, where, and a paper one's
    scan to download; one made at a check-in tablet says, with its place, the type of credential the person
    was checked in by as the server recorded it, or that none was shown, and, where the read gives the person
    who pointed the tablet at the class, names them as a link to their page; an agreement never signed says so. An
    agreement no longer asked of the person (`asked`), listed because they signed it, reads the day it was signed in
    place of its status. A signature is never changed or removed, so no
    row offers either. For a person under 18 ($personName), the first row of an agreement says who has
    signed its two parts (App\Support\Portal\MinorSignatures). Record a paper signature leads to its page, carrying the list the person's page was opened from ($fromList), and, for a paper signature without
    its scan, Attach the scan opens its own; each is drawn disabled where the caller may not make its call (recordPaperSignature, setSignatureScan). A scan the API refused when the paper was recorded
    is shown here, in its words. $zone is the organization's time zone, which the days are in. The card
    is the part personAgreements, drawn empty and hidden where there is no card, and each save redraws it
    (ShowPerson::AGREEMENTS).
--}}
@use('App\ApiClient\AccessCredentialType')
@use('App\ApiClient\AgreementSignature')
@use('App\ApiClient\AgreementSigningPlace')
@use('App\Enums\Tone')
@use('App\Http\Controllers\Admin\People\RecordPaperSignature')
@use('App\Support\Admin\IncludeStatus')
@use('App\Support\Admin\Words')
@use('App\Support\Portal\OnboardingWords')
@php
    $place = static fn (AgreementSigningPlace|string $where): string => match ($where instanceof AgreementSigningPlace ? $where->value : $where) {
        'joining' => 'Joining',
        'portal' => 'Portal',
        'handOver' => 'Handed over',
        'registering' => 'Registering',
        'paper' => 'Paper',
        'checkInTablet' => ucfirst(OnboardingWords::CHECK_IN_TABLET),
        default => Words::of($where),
    };
    $credential = static fn (AccessCredentialType|string|null $type): string => match ($type instanceof AccessCredentialType ? $type->value : $type) {
        null => 'no credential shown',
        'badge' => 'badge shown',
        'classPass' => 'class pass shown',
        default => strtolower(Words::of($type)).' shown',
    };
    $where = static fn (AgreementSignature $signature): string => $place($signature->place)
        .($signature->place === AgreementSigningPlace::CheckInTablet ? ', '.$credential($signature->credentialType) : '')
        .($signature->guardianPersonId !== null ? ', by a guardian' : '');
    $scanRefused = $faults->refusalFor(RecordPaperSignature::CARD);
@endphp
@if ($shown)
    <section id="personAgreements" data-mh-part class="card" aria-labelledby="agreementsTitle" data-testid="agreements">
        <div class="card-header">
            <h2 class="card-title" id="agreementsTitle">Agreements</h2>
            <div class="card-actions"><x-button :href="route('admin.people.paperSignatures.create', ['personId' => $personId, ...$fromList])" testid="recordPaper" operation="recordPaperSignature">Record a paper signature</x-button></div>
        </div>
        @if ($scanRefused !== null)
            <div class="card-body" data-testid="scanNotAttached">
                <p>The paper signature was recorded, but its scan was not attached. Attach it below.</p>
                <x-refusal :refusal="$scanRefused" />
            </div>
        @endif
        @if ($agreements instanceof IncludeStatus)
            <div class="card-body"><p class="mb-0" data-testid="agreementsNotShown">{{ $agreements->sentence() }}</p></div>
        @elseif ($agreements !== null && $agreements->items === [])
            <x-empty testid="noAgreements">No agreement is set up.</x-empty>
        @elseif ($agreements !== null)
            <x-table label="Agreements" :headings="['Agreement', 'Status', 'Version', 'Signed', 'Where', 'Scan']">
                @foreach ($agreements->items as $agreement)
                    @forelse ($agreement->signatures as $signature)
                        <tr data-testid="signature">
                            <td>{{ $loop->first ? $agreement->title : '' }}</td>
                            <td>
                                @if ($loop->first && ! $agreement->asked)
                                    @php($signedOn = \App\Support\Portal\AgreementDays::lastSignedOn($agreement, $zone))
                                    <x-status tone="neutral" data-testid="notAsked">{{ $signedOn === null ? 'Signed' : 'Signed on '.$signedOn }}</x-status>
                                @elseif ($loop->first)
                                    <x-status :tone="$agreement->current ? Tone::Success : Tone::Warning">{{ $agreement->current ? 'Current' : 'Not current' }}</x-status>
                                    @if (\App\Support\Portal\MinorSignatures::sentence($agreement, $personName) !== null)
                                        <div class="small" data-testid="minorSignedBy">{{ \App\Support\Portal\MinorSignatures::sentence($agreement, $personName) }}</div>
                                    @endif
                                @endif
                                @if ($signature->voided)
                                    <x-status tone="neutral" data-testid="signatureVoided">Not counted</x-status>
                                @endif
                            </td>
                            <td>{{ $signature->versionNumber }}</td>
                            <td>{{ $signature->signedAt->setTimezone($zone)->format('j M Y') }}</td>
                            <td data-testid="signaturePlace">{{ $where($signature) }}@if ($signature->place === AgreementSigningPlace::CheckInTablet && $signature->pointedBy !== null), pointed by <x-person-link :id="$signature->pointedBy->id" :name="$signature->pointedBy->name" data-testid="tabletPointedBy" />@endif</td>
                            <td>
                                @if ($signature->hasScan)
                                    <a href="{{ route('admin.people.signatureScan', ['personId' => $personId, 'agreementSignatureId' => $signature->id]) }}" data-testid="downloadScan">Download</a>
                                @elseif ($signature->place === AgreementSigningPlace::Paper)
                                    <x-permitted-action operation="setSignatureScan" label="Attach the scan" testid="attachScan" small><a href="{{ route('admin.people.signatureScan.create', ['personId' => $personId, 'agreementSignatureId' => $signature->id, ...$fromList]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\People\ShowPerson::AGREEMENTS }}" data-testid="attachScan">Attach the scan</a></x-permitted-action>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr data-testid="notSigned">
                            <td>{{ $agreement->title }}</td>
                            <td><x-status tone="warning">Not signed</x-status></td>
                            <td>—</td>
                            <td>—</td>
                            <td>—</td>
                            <td>—</td>
                        </tr>
                    @endforelse
                @endforeach
            </x-table>
        @endif
    </section>
@else
    <div id="personAgreements" data-mh-part hidden></div>
@endif
