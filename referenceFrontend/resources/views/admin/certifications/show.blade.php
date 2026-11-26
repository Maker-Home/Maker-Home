{{--
    One certification's page (App\Http\Controllers\Admin\Certifications\ShowCertification, CERT-1, CERT-4,
    CERT-6, CERT-9, CERT-13): $certification as readCertification gives it. Facts: the area it is managed
    from, how long a period lasts, when renewal opens and how long after its end it can be renewed, the ways
    it renews, the course that grants it and the one that refreshes it, the channels of that course's directory
    syncs where $courseChannels names one the caller may see ("{chat service}: {channel}"), with whether people are removed from it when the
    certification expires or is revoked, whether it may be granted by hand,
    its description as plain text and its status. Requirements (CERT-15) lists what a person must have
    before it is granted, in order, each in a few words (App\Support\Admin\RequirementWords), or None. Required by names the tools and the areas that require it,
    each a link to its page, or None. Holders, drawn where $holders is given (the caller may see holdings): a page of who holds it,
    by name, under the list's bar ($bar, <x-list-bar>: Views and Status) with a refusal of a saved view's
    form above the bar, or a refusal in the server's words; Apply, a view, Clear all and the list's pages
    redraw the bar and the rows in place ($kept is the certification and the list's filters, $cursor the list's page). Each row with its state, its last day, its last grant with
    who made it, what it was granted without where it was granted by hand past requirements, and its note, the reason where it was revoked, and Revoke on each one that can be revoked;
    Grant in the card's head where it is granted by hand and not deleted; Edit and Delete where it is not
    deleted. Each is drawn disabled, with the kit's sentence, where the caller lacks its permission:
    $mayRevoke, $mayGrant and $mayManage. $zone is the organization's time zone.

    After the facts, what it gives (admin.certifications.givesCard), with Edit permissions, whose save
    redraws that card. Then its documents (#certificationDocuments, admin/documents/carriedList.blade.php),
    in their order, each a link to the document's page with "Must be signed" beside each that must be, or
    with none a sentence of what the card is for; they are chosen in Edit. On one not deleted, New
    document, which opens the page that writes a document for it and goes on to the new document's page,
    drawn disabled where the caller may not manage certifications ($mayManage), as an area's steward does
    for its own. The page loads public/assets/orderRows.js, which orders the documents ticked in Edit's
    modal, and public/assets/formFits.js, which shows each requirement's field for its type in Edit's modal.

    Each press acts in place (ShowCertification's parts): Edit's save redraws the title, the facts, the
    requirements, the documents and the holders; Revoke's save redraws the holders, and so does a grant made from Grant, which opens the
    search for the person in a modal; Delete's refusal is drawn in the title's part, beside
    it, and Delete done goes on to the list. The holders' part is always drawn, empty where the caller may
    not see holdings.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@use('App\Http\Controllers\Admin\Certifications\DeleteCertification')
@use('App\Http\Controllers\Admin\Certifications\ShowCertification')
@use('App\Http\Controllers\Admin\Certifications\ShowRevokeCertification')
@use('App\Support\Admin\CertificationWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\RequirementWords')
@use('App\Support\Api\ShownRefusal')
@php
    $deleted = $certification->retiredAt !== null;
    $description = MembershipWords::lines($certification->description);
@endphp
<x-layouts.admin :title="$certification->name">
    <x-slot:scripts>
        <script src="/assets/permissions.js?v={{ (int) filemtime(public_path('assets/permissions.js')) }}" defer></script>
        <script src="/assets/orderRows.js?v={{ (int) filemtime(public_path('assets/orderRows.js')) }}" defer></script>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <div id="certificationHead" data-mh-part>
        <x-page-header :title="$certification->name" :back="route('admin.certifications.index')" back-label="Certifications">
            Certification{{ $deleted ? ', deleted' : '' }}.
            @if (! $deleted)
                <x-slot:actions>
                    <x-permitted-action operation="changeCertification" label="Edit" testid="editCertification">
                        <a class="btn btn-outline-primary" href="{{ route('admin.certifications.edit', ['certificationId' => $certification->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Certifications\ShowCertification::EDITED }}" data-testid="editCertification">Edit</a>
                    </x-permitted-action>
                    <x-permitted-action operation="deleteCertification" label="Delete" testid="deleteCertification">
                        <x-confirm-action id="deleteCertification" testid="deleteCertification" label="Delete" :title="'Delete '.$certification->name.'?'" confirm="Delete it" method="delete" :target="\App\Http\Controllers\Admin\Certifications\ShowCertification::HEAD"
                                          :action="route('admin.certifications.delete', ['certificationId' => $certification->id])"
                                          :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Certifications\DeleteCertification::FORM, $certification->etag)">
                            <p class="mb-0">It is kept on record with its holdings, and is granted to nobody. One still required by a tool or an area cannot be deleted.</p>
                        </x-confirm-action>
                    </x-permitted-action>
                </x-slot:actions>
            @endif
        </x-page-header>
        @include('admin.shared.formRefusal', ['form' => DeleteCertification::FORM])
    </div>
    @include('admin.shared.done')
    <x-card title="Facts" id="certificationFacts" part="certificationFactsCard" testid="certificationFacts">
        <dl class="row mb-0">
            <dt class="col-5">Managed from</dt><dd class="col-7" data-testid="certificationArea">{{ CertificationWords::managedFrom($certification) }}</dd>
            <dt class="col-5">Valid for</dt><dd class="col-7" data-testid="certificationValidity">{{ CertificationWords::validity($certification->validityDays) }}</dd>
            @if ($certification->validityDays !== null)
                <dt class="col-5">Renewal opens</dt><dd class="col-7">{{ CertificationWords::days($certification->renewalOpensDays) }} before it expires</dd>
                <dt class="col-5">Can be renewed</dt><dd class="col-7">Up to {{ CertificationWords::days($certification->renewableDaysAfterExpiry) }} after it expires</dd>
                @if ($certification->validityAppliesFrom !== null)
                    <dt class="col-5">Validity changed</dt><dd class="col-7">{{ MembershipWords::day($certification->validityAppliesFrom) }}</dd>
                @endif
            @endif
            <dt class="col-5">Renews by</dt><dd class="col-7" data-testid="certificationRenewal">{{ CertificationWords::renewal($certification->renewalMethods) }}</dd>
            <dt class="col-5">Course</dt><dd class="col-7" data-testid="certificationCourse">{{ $certification->course?->name ?? 'None' }}</dd>
            @if ($courseChannels !== [])
                <dt class="col-5">Course directory synced to</dt>
                <dd class="col-7" data-testid="certificationCourseChannel">
                    {{ implode(', ', $courseChannels) }}
                    @if ($certification->removesFromCourseChannel)
                        <div class="text-secondary small">People are removed from the channel when this certification expires or is revoked.</div>
                    @endif
                </dd>
            @endif
            <dt class="col-5">Refresher course</dt><dd class="col-7" data-testid="certificationRefresher">{{ $certification->refresherCourse?->name ?? 'None' }}</dd>
            <dt class="col-5">Granted by hand</dt><dd class="col-7" data-testid="certificationByHand">{{ $certification->grantedByHand ? 'Yes, after a one-to-one check' : 'No' }}</dd>
            <dt class="col-5">Description</dt>
            <dd class="col-7" data-testid="certificationDescription">
                @forelse ($description as $line)
                    <p class="mb-1">{{ $line }}</p>
                @empty
                    None
                @endforelse
            </dd>
            <dt class="col-5">Status</dt><dd class="col-7" data-testid="certificationStatus">{{ $deleted ? 'Deleted '.$moments->show($certification->retiredAt) : 'Active' }}</dd>
        </dl>
    </x-card>
    <x-card title="Requirements" id="certificationRequirements" part="certificationRequirementsCard" testid="certificationRequirements">
        @if ($certification->requirements === [])
            <p class="mb-0" data-testid="certificationRequirementsNone">None</p>
        @else
            <ul class="list-unstyled mb-0">
                @foreach ($certification->requirements as $requirement)
                    <li data-testid="certificationRequirement">{{ RequirementWords::line($requirement) }}</li>
                @endforeach
            </ul>
        @endif
    </x-card>
    @include('admin.certifications.givesCard')
    <section id="certificationDocuments" data-mh-part class="card" aria-labelledby="certificationDocumentsTitle" data-testid="certificationDocuments">
        <div class="card-header">
            <h2 class="card-title" id="certificationDocumentsTitle">Documents</h2>
            @if (! $deleted)
                <div class="card-actions btn-list">
                    <x-permitted-action operation="createCertificationDocument" label="New document" testid="newCertificationDocument">
                        <a class="btn btn-outline-primary" href="{{ route('admin.certifications.documents.create', ['certificationId' => $certification->id]) }}" data-mh-page data-testid="newCertificationDocument">New document</a>
                    </x-permitted-action>
                </div>
            @endif
        </div>
        <div class="card-body">
            @include('admin.documents.carriedList', ['documents' => $certification->documents, 'empty' => 'No documents. Documents people get with this certification, such as a tool\'s procedure, are listed here.'])
        </div>
    </section>
    <x-card title="Required by" id="certificationRequiredBy" testid="certificationRequiredBy">
        @php
            $requiringTools = $certification->requiredBy === null ? [] : $certification->requiredBy->tools;
            $requiringAreas = $certification->requiredBy === null ? [] : $certification->requiredBy->areas;
        @endphp
        @if ($requiringTools === [] && $requiringAreas === [])
            <p class="mb-0" data-testid="certificationRequiredByNone">None</p>
        @else
            <dl class="row mb-0">
                @if ($requiringTools !== [])
                    <dt class="col-5">Tools</dt>
                    <dd class="col-7" data-testid="certificationRequiredByTools">
                        @foreach ($requiringTools as $tool)
                            <a href="{{ route('admin.tools.show', ['placeId' => $tool->id]) }}">{{ $tool->name }}</a>@if (! $loop->last), @endif
                        @endforeach
                    </dd>
                @endif
                @if ($requiringAreas !== [])
                    <dt class="col-5">Areas</dt>
                    <dd class="col-7" data-testid="certificationRequiredByAreas">
                        @foreach ($requiringAreas as $area)
                            <a href="{{ route('admin.areas.show', ['placeId' => $area->id]) }}">{{ $area->name }}</a>@if (! $loop->last), @endif
                        @endforeach
                    </dd>
                @endif
            </dl>
        @endif
    </x-card>
    @if ($holders !== null)
        <section id="certificationHoldersList" data-mh-part class="card" aria-labelledby="certificationHoldersTitle" data-testid="certificationHolders">
            <div class="card-header">
                <h2 class="card-title" id="certificationHoldersTitle">Holders</h2>
                <div class="card-actions d-flex gap-2">
                    @if ($certification->grantedByHand && ! $deleted)
                        <x-permitted-action operation="grantCertification" label="Grant" testid="grantCertification">
                            <a class="btn btn-outline-primary" href="{{ route('admin.certifications.holders.find', ['certificationId' => $certification->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Certifications\ShowCertification::HOLDERS }}" data-testid="grantCertification">Grant</a>
                        </x-permitted-action>
                    @endif
                </div>
            </div>
            <div class="card-body">
                @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Lists\ListViewForms::FORM, 'asNotice' => true])
                <x-list-bar :bar="$bar" label="Holders" />
            </div>
            <x-list-bar.results>
            @if ($holders instanceof ShownRefusal)
                <div class="card-body"><x-refusal :refusal="$holders" /></div>
            @elseif ($holders->items === [] && $kept === ['certificationId' => $certification->id])
                <x-empty testid="noHolders">Nobody holds it yet.</x-empty>
            @elseif ($holders->items === [])
                <x-empty testid="noHoldersMatch">Nobody who holds it matches these filters.</x-empty>
            @else
                <x-table label="Holders" :headings="['Name', 'Status', 'Valid until', 'Last granted', 'Note', 'Revoke']" actions>
                    @foreach ($holders->items as $holding)
                        <tr data-testid="holderRow">
                            <td><x-person-link :id="$holding->person->id" :name="$holding->person->name" /></td>
                            <td data-testid="holderState">
                                {{ CertificationWords::stateWord($holding->state) }}
                                @if ($holding->revocation !== null)
                                    <div class="form-hint" data-testid="holderReason">Reason: {{ $holding->revocation->reason }}</div>
                                @endif
                            </td>
                            <td>{{ MembershipWords::day($holding->validUntil, 'Does not expire') }}</td>
                            <td>
                                {{ CertificationWords::methodWords($holding->lastGrant) }}, {{ MembershipWords::day(CertificationWords::grantedOn($holding->lastGrant, $zone)) }}
                                @if ($holding->lastGrant->grantedBy !== null)
                                    <div class="form-hint">By {{ $holding->lastGrant->grantedBy->name }}</div>
                                @endif
                                @if (RequirementWords::grantedWithout($holding->lastGrant->unmetRequirements) !== null)
                                    <div class="form-hint" data-testid="holderGrantedWithout">{{ RequirementWords::grantedWithout($holding->lastGrant->unmetRequirements) }}</div>
                                @endif
                            </td>
                            <td data-testid="holderNote">{{ $holding->lastGrant->note ?? '—' }}</td>
                            <td>
                                @if (CertificationWords::revocable($holding))
                                    <x-permitted-action operation="revokeCertificationHolding" label="Revoke" testid="revokeHolding" small>
                                        <a class="btn btn-sm btn-outline-danger" href="{{ route('admin.certificationHoldings.revoke', ['certificationHoldingId' => $holding->id] + ShowRevokeCertification::FROM) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Certifications\ShowCertification::HOLDERS }}" data-testid="revokeHolding">Revoke<span class="visually-hidden"> from {{ $holding->person->name }}</span></a>
                                    </x-permitted-action>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            @if (! $holders instanceof ShownRefusal)
                <x-admin.pager :list="$holders" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.certifications.show', $kept) : null"
                               :previous="$holders->previousCursor !== null ? route('admin.certifications.show', [...$kept, 'cursor' => $holders->previousCursor]) : null"
                               :next="$holders->nextCursor !== null ? route('admin.certifications.show', [...$kept, 'cursor' => $holders->nextCursor]) : null" label="Pages of the holders" />
            @endif
            </x-list-bar.results>
        </section>
    @else
        <div id="certificationHoldersList" data-mh-part></div>
    @endif
</x-layouts.admin>
