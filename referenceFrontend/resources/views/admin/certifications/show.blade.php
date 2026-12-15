{{--
    A certification's page, which is its form (App\Http\Controllers\Admin\Certifications\ShowCertification,
    CERT-1, CERT-2, CERT-4, CERT-6, CERT-7, CERT-9, CERT-13, CERT-15, PRM-3, PRM-7, ADM-1, D317), and a new
    certification's page ($certification null, App\Http\Controllers\Admin\Certifications\ShowNewCertification),
    drawn by this one view from the same field views in the same sections.

    Under its head (<x-record-head>, the part #certificationHead), which stays in view: the way back and
    stepping ($steps), the certification's name with "Deleted" beside it where it is, Save, which sends the
    form, with Discard and "Unsaved changes", drawn disabled with $saveWhyOff where the person may change
    nothing of it, and More with Delete, behind its box, drawn disabled for a person who may not delete it. A
    deleted certification takes no change: its head draws no Save and no Delete, and its fields are disabled.
    The head links to the sections: Details, Requirements, Documents, App permissions granted and Holders.

    The part #certificationFields holds the form (#certificationForm, PATCH to admin.certifications.change,
    acting in place and redrawing ShowCertification::DETAILS), with $etag, the certification's version tag as
    the page read it, $idempotencyKey, the key the save of what it carries sends (the one sent before where that
    sending's outcome was not known) or the one it was sent with where it comes back refused, the form's refusal, and what a
    save of two calls saved before the second was refused ($othersSaved), outside its sections. Its groups,
    each open as $open says (App\Http\Controllers\Admin\Certifications\CertificationScreen), each drawn
    disabled with the kit's sentence where closed:
    - Details: its own fields (admin.certifications.fields), with $fieldsDrawn, the digest of them as drawn,
      and beside them, as text, when its validity last changed, the channels of its program's directory syncs
      the caller may see ($programChannels, "{chat service}: {channel}") with whether people are removed from
      them, its status, and the tools and areas that require it, each a link to its page;
    - Requirements (admin.certifications.requirementsFields), from $agreements;
    - Documents, those it carries (admin.documents.carriedFields, $documentRows, or the list's refusal), with
      New document in its head, which opens the page that writes one for it, drawn disabled where the person
      may not;
    - App permissions granted (admin.certifications.permissionsFields), a group of its own, open to a system admin alone
      ($open['grid']). Its section is marked so that a Save where it holds a change sends the form as a page,
      and its answer is the review (admin.certifications.review), before anything is saved.
    Save and Discard redraw the head and the form, drawn again from the certification as it stands. Every
    address of the page keeps the list it was opened from ($fromList).

    After the form, the section Holders, drawn where $holders is given (the caller may see holdings): a page of
    who holds it, by name, under the list's bar ($bar, <x-list-bar>: Views and Status) with a refusal of a saved
    view's form above the bar, or a refusal in the server's words; Apply, a view, Clear all and the list's pages
    redraw the bar and the rows in place ($holdersKept is the certification and the list's filters, $cursor the
    list's page). Each row with its state, its last day, its last grant with who made it, what it was granted
    without, and its note, the reason where it was revoked, and Revoke on each one that can be revoked; Grant in
    the card's head where it is not deleted, which opens the search for the person in a
    modal. A grant and a revoke redraw the holders alone, and leave the form as typed. $zone is the
    organization's time zone. Delete's refusal is drawn above the form, in a part of its own.

    A new certification's page has the head with Back alone to the list, Create where Save stands, and no More
    and no Discard, and every section but Holders: Details without its facts, Requirements, Documents with
    none chosen and without New document, which writes one for a certification that exists, and App
    permissions granted, which carries nothing yet and has no review, since nobody holds it. Its form is sent
    as a page (data-mh-page) to admin.certifications.add with the idempotency key ($idempotencyKey), and
    Create can be pressed from the start. Create leads to the new certification's page. The page loads public/assets/recordHead.js,
    permissions.js, orderRows.js and formFits.js.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@use('App\Http\Controllers\Admin\Certifications\CertificationInput')
@use('App\Http\Controllers\Admin\Certifications\CreateCertification')
@use('App\Http\Controllers\Admin\Certifications\DeleteCertification')
@use('App\Http\Controllers\Admin\Certifications\ShowCertification')
@use('App\Http\Controllers\Admin\Certifications\ShowRevokeCertification')
@use('App\Support\Admin\CertificationWords')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Admin\RequirementWords')
@use('App\Support\Api\ShownRefusal')
@use('App\Support\Kit\NoPermission')
@php
    $form = CreateCertification::FORM;
    $new = $certification === null;
    $deleted = ! $new && $certification->retiredAt !== null;
    $refusal = $faults->refusalFor($form);
    $typed = $faults->form === $form;
    $title = $new ? 'New certification' : $certification->name;
    $sections = ['certificationDetailsSection' => 'Details', 'certificationRequirementsSection' => 'Requirements', 'certificationDocumentsSection' => 'Documents', 'certificationGivesSection' => 'App permissions granted'] + ($holders !== null ? ['certificationHoldersSection' => 'Holders'] : []);
    $groupData = ['form' => $form, 'faults' => $faults, 'certification' => $certification, 'typed' => $typed];
@endphp
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        <script src="/assets/permissions.js?v={{ (int) filemtime(public_path('assets/permissions.js')) }}" defer></script>
        <script src="/assets/orderRows.js?v={{ (int) filemtime(public_path('assets/orderRows.js')) }}" defer></script>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    @if ($new)
        <x-record-head :title="$title" :steps="$steps" :form="ShowCertification::FORM_ID" save="Create" :save-why-off="$saveWhyOff" :part="ShowCertification::HEAD" :sections="$sections" :changed="$typed" />
    @else
        <x-record-head :title="$title" :steps="$steps" :form="$deleted ? null : ShowCertification::FORM_ID" :save-why-off="$saveWhyOff" :part="ShowCertification::HEAD" :sections="$sections"
                       :discard="route('admin.certifications.show', ['certificationId' => $certification->id, ...$fromList])" :redraw="ShowCertification::DETAILS" :changed="$typed">
            @if ($deleted)
                <x-slot:line><x-status tone="neutral" data-testid="certificationDeleted">Deleted {{ $moments->show($certification->retiredAt) }}</x-status></x-slot:line>
            @else
                <x-slot:actions>
                    <x-permitted-action item operation="deleteCertification" label="Delete" testid="deleteCertification">
                        <x-confirm-action item id="deleteCertification" testid="deleteCertification" label="Delete" :title="'Delete '.$certification->name.'?'" confirm="Delete" method="delete" target="certificationDeleteRefusal"
                                          :action="route('admin.certifications.delete', ['certificationId' => $certification->id, ...$fromList])"
                                          :etag="RecordTags::forForm(request(), DeleteCertification::FORM, $certification->etag)">
                            <p class="mb-0">It is kept on record with its holdings, and is granted to nobody. One still required by a tool or an area cannot be deleted.</p>
                        </x-confirm-action>
                    </x-permitted-action>
                </x-slot:actions>
            @endif
        </x-record-head>
    @endif
    <div class="mh-record">
        <div id="certificationDeleteRefusal" data-mh-part>
            @include('admin.shared.formRefusal', ['form' => DeleteCertification::FORM])
        </div>
        <div id="{{ ShowCertification::FORM_PART }}" data-mh-part>
            <form id="{{ ShowCertification::FORM_ID }}" class="mh-record__form" method="post" data-testid="certificationForm"
                  @if ($new) action="{{ route('admin.certifications.add') }}" data-mh-page @else action="{{ route('admin.certifications.change', ['certificationId' => $certification->id, ...$fromList]) }}" data-mh-target="{{ ShowCertification::DETAILS }}" @endif>
                @csrf
                @if ($new)
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                @else
                    @method('PATCH')
                    <x-record-tag :etag="$etag" />
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                    @foreach ($fromList as $field => $value)
                        <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                    @endforeach
                @endif
                @if ($refusal !== null)
                    <div class="mh-record__refusal" data-testid="certificationRefused">
                        <x-refusal :refusal="$refusal" />
                        @unless ($new)
                            <x-changed-since :refusal="$refusal" :current="route('admin.certifications.show', ['certificationId' => $certification->id])" />
                        @endunless
                    </div>
                @endif
                @if ($othersSaved !== null)
                    <x-alert tone="info" data-testid="othersSaved">{{ $othersSaved }}</x-alert>
                @endif
                @if (! $open['fields'] && ! $deleted)
                    <div class="form-hint mb-3" data-testid="certificationNoPermission">{{ NoPermission::WORDS }}</div>
                @endif
                <fieldset @disabled(! $open['fields']) class="mh-record__fields" data-testid="certificationOwnFields">
                    <x-record-section id="certificationDetailsSection" title="Details" testid="sectionDetails">
                        <x-card title="Details" id="certificationDetailsTitle" testid="certificationDetailsCard" :level="3">
                            @if (! $new)
                                <input type="hidden" name="{{ CertificationInput::DRAWN }}" value="{{ $fieldsDrawn }}">
                            @endif
                            @include('admin.certifications.fields', [...$groupData, 'areas' => $areas, 'areasRefused' => $areasRefused])
                        </x-card>
                        @unless ($new)
                            <x-slot:side>
                                <x-card title="About it" id="certificationFactsTitle" testid="certificationFacts" :level="3">
                                    <dl class="row mb-0">
                                        @if ($certification->validityDays !== null && $certification->validityAppliesFrom !== null)
                                            <dt class="col-5">Validity changed</dt><dd class="col-7">{{ MembershipWords::day($certification->validityAppliesFrom) }}</dd>
                                        @endif
                                        @if ($programChannels !== [])
                                            <dt class="col-5">Program directory synced to</dt>
                                            <dd class="col-7" data-testid="certificationProgramChannel">
                                                {{ implode(', ', $programChannels) }}
                                                @if ($certification->removesFromProgramChannel)
                                                    <div class="text-secondary small">People are removed from the channel when this certification expires or is revoked.</div>
                                                @endif
                                            </dd>
                                        @endif
                                        <dt class="col-5">Status</dt><dd class="col-7" data-testid="certificationStatus">{{ $deleted ? 'Deleted '.$moments->show($certification->retiredAt) : 'Active' }}</dd>
                                        <dt class="col-5">Required by</dt>
                                        <dd class="col-7" data-testid="certificationRequiredBy">
                                            @php($requiring = [...array_map(static fn ($tool): array => [route('admin.tools.show', ['placeId' => $tool->id]), $tool->name], $certification->requiredBy?->tools ?? []), ...array_map(static fn ($area): array => [route('admin.areas.show', ['placeId' => $area->id]), $area->name], $certification->requiredBy?->areas ?? [])])
                                            @forelse ($requiring as [$href, $name])
                                                <a href="{{ $href }}">{{ $name }}</a>@if (! $loop->last), @endif
                                            @empty
                                                <span data-testid="certificationRequiredByNone">None</span>
                                            @endforelse
                                        </dd>
                                    </dl>
                                </x-card>
                            </x-slot:side>
                        @endunless
                    </x-record-section>
                    <x-record-section id="certificationRequirementsSection" title="Requirements" card testid="sectionRequirements">
                        @include('admin.certifications.requirementsFields', [...$groupData, 'agreements' => $agreements, 'agreementsRefused' => $agreementsRefused])
                    </x-record-section>
                    <x-record-section id="certificationDocumentsSection" title="Documents" card testid="sectionDocuments">
                            @if (! $new && ! $deleted)
                                <div class="mb-3">
                                    <x-button :href="route('admin.certifications.documents.create', ['certificationId' => $certification->id])" testid="newCertificationDocument" data-mh-page operation="createCertificationDocument">New document</x-button>
                                </div>
                            @endif
                            @if ($documentRows !== null)
                                @include('admin.documents.carriedFields', ['rows' => $documentRows, 'carried' => \App\Http\Controllers\Admin\Documents\CarriedDocuments::carried($new ? [] : $certification->documents), 'form' => $form, 'signedInOrder' => false, 'opens' => true])
                            @else
                                @include('admin.documents.carriedList', ['documents' => $new ? [] : $certification->documents, 'empty' => 'No documents. Documents people get with this certification, such as a tool\'s procedure, are listed here.'])
                            @endif
                    </x-record-section>
                </fieldset>
                <fieldset @disabled(! $open['grid']) class="mh-record__fields" data-testid="certificationGivesFields">
                    {{-- A new certification has no holders to review, so its Create sends what it carries without the review. --}}
                    <x-record-section id="certificationGivesSection" title="App permissions granted" card :reviewed="! $new" testid="sectionGives">
                        @include('admin.certifications.permissionsFields', [...$groupData, 'grid' => $grid, 'gridRefused' => $gridRefused, 'open' => $open])
                    </x-record-section>
                </fieldset>
            </form>
        </div>
        @if ($holders !== null)
            <x-record-section id="certificationHoldersSection" title="Holders" testid="sectionHolders">
                <section id="certificationHoldersList" data-mh-part class="card" aria-labelledby="certificationHoldersTitle" data-testid="certificationHolders">
                    <div class="card-header">
                        <h3 class="card-title" id="certificationHoldersTitle">Who holds it</h3>
                        <div class="card-actions d-flex gap-2">
                            @if (! $deleted)
                                <x-button :href="route('admin.certifications.holders.find', ['certificationId' => $certification->id])" modal :target="\App\Http\Controllers\Admin\Certifications\ShowCertification::HOLDERS" testid="grantCertification" operation="grantCertification">Grant</x-button>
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
                    @elseif ($holders->items === [] && $holdersKept === ['certificationId' => $certification->id])
                        <x-empty testid="noHolders">Nobody holds it yet.</x-empty>
                    @elseif ($holders->items === [])
                        <x-empty testid="noHoldersMatch">Nobody who holds it matches these filters.</x-empty>
                    @else
                        <x-table label="Holders" :headings="['Name', 'Status', 'Valid until', 'Last granted', 'Note', 'Revoke']" actions>
                            @foreach ($holders->items as $holding)
                                <tr data-testid="holderRow">
                                    <td><x-person-link :person="$holding->person" /></td>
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
                                                <x-button variant="danger" small :href="route('admin.certificationHoldings.revoke', ['certificationHoldingId' => $holding->id] + ShowRevokeCertification::FROM)" :of="'from '.($holding->person->name)" modal :target="\App\Http\Controllers\Admin\Certifications\ShowCertification::HOLDERS" testid="revokeHolding">Revoke</x-button>
                                            </x-permitted-action>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </x-table>
                    @endif
                    @if (! $holders instanceof ShownRefusal)
                        <x-pager :list="$holders" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.certifications.show', [...$holdersKept, ...$fromList]) : null"
                                       :previous="$holders->previousCursor !== null ? route('admin.certifications.show', [...$holdersKept, ...$fromList, 'cursor' => $holders->previousCursor]) : null"
                                       :next="$holders->nextCursor !== null ? route('admin.certifications.show', [...$holdersKept, ...$fromList, 'cursor' => $holders->nextCursor]) : null" label="Pages of the holders" />
                    @endif
                    </x-list-bar.results>
                </section>
            </x-record-section>
        @elseif (! $new)
            <div id="certificationHoldersList" data-mh-part></div>
        @endif
    </div>
</x-layouts.admin>
