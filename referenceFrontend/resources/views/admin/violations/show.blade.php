{{--
    One violation's page, which is its form (App\Http\Controllers\Admin\Violations\ShowViolation, VIO-2, VIO-7,
    VIO-8, VIO-10, D317), in three sections under its head (<x-record-head>, the part #violationHead), which
    stays in view: the way back and stepping ($steps), the type and the day it happened as the title ($title,
    the day in the organization's time zone), its status beside it, Save, which sends the form, with Discard and
    "Unsaved changes", drawn disabled with $saveWhyOff where the person may not change violations, and More,
    which holds Withdraw, opening its form's own page in a modal, drawn disabled where the person may not
    withdraw violations (withdrawViolation). The head links to What happened, Evidence and Review. A withdrawn
    violation has no Save and no Withdraw, and every field of it is drawn read-only.

    The part #violationDetails holds the form (#violationForm, PATCH to admin.violations.change, acting in place
    and redrawing ShowViolation::DETAILS), with $etag, the violation's version tag as the page read it, or the
    one it was sent with where it comes back refused, and the form's refusal; its one section, What happened:
    the card What happened, the type and the day as text, which are never changed, and the fields every
    violation form shares (admin.violations.fields): what happened, the words for the person, what follows,
    where ($places its options) and the links to evidence.

    The section Evidence: the card Files (the part #violationFiles), each file with its type, size and day, a
    link that reads it, and Remove, behind its "are you sure"; Add file in the card's head opens the file
    chooser (<x-choose-file>, public/assets/chooseFile.js) and sends the file as soon as it is chosen, with the
    key $fileKey, and with script off opens its form's own page. Add and Remove are drawn disabled where the
    person may not change violations, and left out for a withdrawn violation. Each redraws the files and the
    head (ShowViolation::FILES).

    The section Review (the part #violationReview): the board's words with who and when, or, for a violation
    that counts, Review in the card's head, which opens its form's own page in a modal, drawn disabled where the
    person may not review violations (reviewViolation).

    The aside (the part #violationAside): the status with the day it counts until in the kit's big line, the
    points and the person, a link to their page by their name ($personName, or "The person" where it could not
    be read); who recorded it and when; and for a withdrawn violation who withdrew it, when and
    why. Every press that comes back to the page carries the list it was opened from ($fromList).
--}}
@use('App\Http\Controllers\Admin\Violations\ShowViolation')
@use('App\Http\Controllers\Admin\Violations\ViolationInput')
@use('App\Http\Controllers\Admin\Violations\ViolationPlaces')
@use('App\Support\Admin\SystemWords')
@use('App\Support\Admin\ViolationWords')
@php
    $form = ShowViolation::FORM;
    $refusal = $faults->refusalFor($form);
    $withdrawn = ViolationWords::withdrawn($violation);
    $counts = ViolationWords::counts($violation);
    $off = $saveWhyOff !== null;
    $tone = ViolationWords::tone($violation->status);
    $refused = $faults->form === $form;
    $linkRows = $refused && is_array(old(ViolationInput::LINKS)) ? old(ViolationInput::LINKS) : ViolationInput::rows($violation->links);
    $here = ['violationId' => $violation->id, ...$fromList];
@endphp
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
        <script src="/assets/chooseFile.js?v={{ (int) filemtime(public_path('assets/chooseFile.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$title" :steps="$steps" :sections="['violationHappened' => 'What happened', 'violationEvidence' => 'Evidence', 'violationReviewSection' => 'Review']" part="violationHead" :tone="$tone"
                   :form="$withdrawn ? null : ShowViolation::FORM_ID" :save-why-off="$saveWhyOff" :discard="route('admin.violations.show', $here)"
                   :redraw="\App\Http\Controllers\Admin\Violations\ShowViolation::DETAILS" :changed="$refused">
        <x-slot:line>
            <x-status :tone="$tone" data-testid="violationStatus">{{ ViolationWords::status($violation->status) }}</x-status>
        </x-slot:line>
        @unless ($withdrawn)
            <x-slot:actions>
                <x-dropdown.item :href="route('admin.violations.withdraw', $here)" modal :target="\App\Http\Controllers\Admin\Violations\ShowViolation::WHOLE" operation="withdrawViolation" testid="withdrawViolation" tone="danger">Withdraw</x-dropdown.item>
            </x-slot:actions>
        @endunless
    </x-record-head>
    <div class="mh-record">
        <div id="violationDetails" data-mh-part>
            <form id="{{ ShowViolation::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.violations.change', $here) }}"
                  data-mh-target="{{ \App\Http\Controllers\Admin\Violations\ShowViolation::DETAILS }}" data-testid="violationForm">
                @csrf
                @method('PATCH')
                @foreach ($fromList as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
                <x-record-tag :etag="$etag" />
                @if ($refusal !== null)
                    <div class="mh-record__refusal" data-testid="violationRefused"><x-refusal :refusal="$refusal" /></div>
                @endif
                <x-record-section id="violationHappened" title="What happened" testid="sectionHappened">
                    <x-card title="What happened" id="violationHappenedTitle" testid="violationFields" :level="3">
                        @if ($withdrawn)
                            <p class="text-secondary" data-testid="withdrawnLine">It is withdrawn, so nothing of it changes again.</p>
                        @endif
                        <fieldset @disabled($withdrawn)>
                            <x-field-row>
                                <div class="mb-3"><div class="form-label">Type</div><div data-testid="violationTypeName">{{ $violation->violationType->name }}</div></div>
                                <div class="mb-3"><div class="form-label">When</div><div data-testid="violationOccurredAt"><x-moment :at="$violation->occurredAt" /></div></div>
                            </x-field-row>
                            <p class="form-hint">A wrong type or day is withdrawn and recorded again.</p>
                            @include('admin.violations.fields', [
                                'values' => ['happened' => $violation->happened ?? '', 'wordsForPerson' => $violation->wordsForPerson ?? '', 'consequence' => $violation->consequence ?? '', 'place' => ViolationPlaces::valueOf($violation)],
                                'links' => $linkRows,
                                'consequenceHint' => 'Such as A written warning. Leave it empty for none.',
                                'off' => $off,
                            ])
                        </fieldset>
                    </x-card>
                </x-record-section>
            </form>
        </div>

        <x-record-section id="violationEvidence" title="Evidence" testid="sectionEvidence">
            <x-card title="Files" id="violationFilesTitle" part="violationFiles" testid="violationFiles" :level="3">
                @unless ($withdrawn)
                    <x-slot:actions>
                        <x-button small :href="route('admin.violations.files.new', $here)" modal :target="\App\Http\Controllers\Admin\Violations\ShowViolation::FILES" operation="addViolationFile" testid="addViolationFile" data-mh-choose-file="violationFileChooser">Add file</x-button>
                        <x-choose-file id="violationFileChooser" :action="route('admin.violations.files.add', [...$here, \App\Http\Controllers\Admin\Violations\AddViolationFile::FROM_CARD => '1'])" :field="\App\Http\Controllers\Admin\Violations\AddViolationFile::FILE_FIELD" :key="$fileKey" accept="image/jpeg,image/png,image/webp,application/pdf" />
                    </x-slot:actions>
                @endunless
                @foreach ([ShowViolation::FILE_FORM, ShowViolation::REMOVE_FORM] as $fileForm)
                    @if ($faults->refusalFor($fileForm) !== null)
                        <div class="mb-2" data-testid="fileRefused"><x-refusal :refusal="$faults->refusalFor($fileForm)" /></div>
                    @endif
                @endforeach
                @if (($violation->files ?? []) === [])
                    <x-empty testid="noViolationFiles">No file. A picture or a PDF of what happened can be added, up to ten.</x-empty>
                @else
                    <ul class="list-unstyled mb-0" data-testid="violationFileList">
                        @foreach ($violation->files as $file)
                            <li class="d-flex flex-wrap align-items-center justify-content-between gap-2 py-2 border-bottom" data-testid="violationFile">
                                <span>
                                    <a href="{{ route('admin.violations.files.show', ['violationId' => $violation->id, 'violationFileId' => $file->id]) }}" data-testid="violationFileLink">File {{ $loop->iteration }}</a>
                                    <span class="text-secondary small">{{ \App\Support\Admin\Words::of($file->type) }}, {{ SystemWords::size($file->sizeBytes) }}, added <x-moment :at="$file->createdAt" day /></span>
                                </span>
                                @unless ($withdrawn)
                                    <x-permitted-action operation="removeViolationFile" label="Remove" testid="removeViolationFile" small>
                                        <x-confirm-action :id="'removeViolationFile'.$loop->iteration" testid="removeViolationFile" label="Remove" small :title="'Remove file '.$loop->iteration.'?'" confirm="Remove" method="delete"
                                                          :action="route('admin.violations.files.remove', ['violationId' => $violation->id, 'violationFileId' => $file->id, ...$fromList])" :level="3" :target="\App\Http\Controllers\Admin\Violations\ShowViolation::FILES">
                                            <p class="mb-0">It is deleted for good.</p>
                                        </x-confirm-action>
                                    </x-permitted-action>
                                @endunless
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-card>
        </x-record-section>

        <x-record-section id="violationReviewSection" title="Review" testid="sectionReview">
            <x-card title="Review" id="violationReviewTitle" part="violationReview" testid="violationReview" :level="3">
                @if ($violation->review === null && $counts)
                    <x-slot:actions>
                        <x-button small :href="route('admin.violations.review', $here)" modal :target="\App\Http\Controllers\Admin\Violations\ShowViolation::WHOLE" operation="reviewViolation" testid="reviewViolation">Review</x-button>
                    </x-slot:actions>
                @endif
                @if ($violation->review !== null)
                    <p class="mb-1" data-testid="reviewWords">{{ $violation->review->words }}</p>
                    <p class="text-secondary small mb-0" data-testid="reviewBy">{{ $violation->review->reviewedBy?->name ?? $violation->review->reviewedByIntegrationKey?->name ?? 'The board' }}, <x-moment :at="$violation->review->reviewedAt" day /></p>
                @elseif ($counts)
                    <x-empty testid="noReview">The board has not reviewed it. A review records its decision, as warned with no further act, and takes the person off Violations to review.</x-empty>
                @else
                    <x-empty testid="noReview">No review. Only a violation that counts can be reviewed.</x-empty>
                @endif
            </x-card>
        </x-record-section>

        <x-record-aside>
            <x-slot:lead>
                <x-card title="Status" id="violationGlanceTitle" part="violationAside" testid="violationGlance" :level="2">
                    <x-status :tone="$tone" data-testid="glanceStatus">{{ ViolationWords::status($violation->status) }}</x-status>
                    @if ($counts)
                        <p class="mh-record-aside__figure" data-testid="countsUntil">Until <x-moment :at="$violation->countsUntil" day /></p>
                    @endif
                    <dl class="mb-0 mt-2">
                        <dt>Person</dt><dd><a href="{{ route('admin.people.show', ['personId' => $violation->personId]) }}" data-testid="violationPerson">{{ $personName ?? 'The person' }}</a></dd>
                        @if ($violation->points !== null)
                            <dt>Points</dt><dd data-testid="violationPoints">{{ ViolationWords::points($violation->points) }}</dd>
                        @endif
                        @unless ($counts)
                            <dt>Counted until</dt><dd><x-moment :at="$violation->withdrawnAt !== null && $violation->withdrawnAt < $violation->countsUntil ? $violation->withdrawnAt : $violation->countsUntil" day /></dd>
                        @endunless
                        @if ($violation->personIsTold !== null)
                            <dt>Person told</dt><dd>{{ $violation->personIsTold ? 'Yes' : 'No' }}</dd>
                        @endif
                        <dt>Recorded</dt><dd data-testid="violationRecorded">{{ ViolationWords::recordedBy($violation) ?? 'Not shown' }}@if ($violation->recordedAt !== null), <x-moment :at="$violation->recordedAt" day />@endif</dd>
                        @if ($withdrawn)
                            <dt>Withdrawn</dt>
                            <dd data-testid="violationWithdrawn">{{ $violation->withdrawnBy?->name ?? $violation->withdrawnByIntegrationKey?->name ?? 'Not shown' }}@if ($violation->withdrawnAt !== null), <x-moment :at="$violation->withdrawnAt" day />@endif
                                @if ($violation->withdrawReason !== null)<span class="d-block text-secondary">{{ $violation->withdrawReason }}</span>@endif
                            </dd>
                        @endif
                    </dl>
                </x-card>
            </x-slot:lead>
        </x-record-aside>
    </div>
</x-layouts.admin>
