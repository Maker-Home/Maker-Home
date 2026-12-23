{{--
    A program's page, which is its form in the sections Details, Prices and seats, Roster and access, Documents
    and store items and Instructor pay, with the section Sessions of cards that act in place after it, and a new
    program's page with Create where Save stands, drawn by this one view (EVT-1, EVT-5, EVT-11, EVT-43, AGE-4).
    $program is the program as read, retired or not, or null for a new one, which draws the first four sections
    empty and none of what only a program that exists has; $steps the way back and the stepping; $saveWhyOff the
    kit's sentence drawn in place of Save where the person may change nothing; $etag the version tag;
    $othersSaved the line that the other changes were saved; $idempotencyKey the key a new program's form sends;
    $pictureNotSaved, $taxClassesNotSaved and $linksNotSaved the notices that stay where the program was just
    created and its picture, a tax class or its links refused; $rosterTypes, $editableFields, $taxChoices,
    $accessChoices, $documentRows, $documentsCarried, $links, $linksWhyOff, $itemRows, $itemsListed and
    $itemsWhyOff what the sections' fields are drawn from and why some are disabled; $pay the instructor pay, or
    why it is drawn disabled; $mayManage whether the person may change the program's own fields, documents and
    picture; $classes the coming sessions, $pastSessions the past ones with their counts and totals, and
    $instructors the instructors, each the list, its refusal or null for a person who may not see it,
    $instructors null on an Event program, which has none; $channel the program's directory syncs, or that the
    admin may not see them. The head says Scheduled while a session is coming, else Not scheduled, with "Needs
    more instructors" where so, and "Deleted" on a retired program, whose More draws no Delete. The form is sent
    as multipart for its picture, its address carrying the list the page was opened from, and each group carries
    what it was drawn with, so Save sends only what changed. Every press acts in place: Save, Discard and Delete
    redraw the head and everything under it, Delete's refusal at the top of the body; a row's Pause teaching,
    Resume teaching and Remove redraw the instructors and the head, their refusal in the card; Add an instructor
    opens the page that finds a person in a modal; Schedule a session opens the session form in a modal and goes
    on to the new session's page; the directory sync card's presses redraw that card.
--}}
@inject('organizationTime', 'App\Services\Admin\OrganizationTime')
@inject('clock', 'Psr\Clock\ClockInterface')
@use('App\ApiClient\PeopleSetKey')
@use('App\Enums\Tone')
@use('App\ApiClient\PeopleSetRecordType')
@use('App\ApiClient\Relationship')
@use('App\Http\Controllers\Admin\Programs\ChangeProgramInstructor')
@use('App\Http\Controllers\Admin\Programs\ProgramInstructorCard')
@use('App\Http\Controllers\Admin\Programs\ShowProgram')
@use('App\Http\Controllers\Admin\DirectorySyncs\RemoveDirectorySync')
@use('App\Http\Controllers\Admin\Programs\PictureInput')
@use('App\Http\Controllers\Admin\MailingLists\MailingListInput')
@use('App\Support\Admin\DirectorySyncWords')
@use('App\Support\Admin\Sessions\SessionWords')
@use('App\Support\Admin\Lists\ListUrl')
@use('App\Support\Admin\Lists\Stepping')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Api\ShownRefusal')
@use('App\Support\Kit\NoPermission')
@use('App\Http\Controllers\Admin\Programs\ProgramWords')
@php
    $formRefusal = $faults->refusalFor('program');
    $new = $program === null;
    $sections = $new ? [
        'programDetails' => 'Details',
        'programPrices' => 'Prices and seats',
        'programRoster' => 'Roster and access',
        'programDocumentsAndItems' => 'Documents and store items',
    ] : [
        'programDetails' => 'Details',
        'programPrices' => 'Prices and seats',
        'programRoster' => 'Roster and access',
        'programDocumentsAndItems' => 'Documents and store items',
        'programPay' => 'Instructor pay',
        'programSessions' => 'Sessions',
    ];
    $ownWhyOff = $mayManage ? null : NoPermission::WORDS;
    // A class's own controls are drawn disabled on an Event program, with the words of the refusal notAClass.
    $notAClass = $program !== null && $program->type === \App\ApiClient\ProgramType::Event;
    $fromList = array_filter(array_intersect_key(request()->query(), [ListUrl::FIELD => true, Stepping::AT => true]), 'is_string');
@endphp
<x-layouts.admin :title="$program?->name ?? 'New program'">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/orderRows.js?v={{ (int) filemtime(public_path('assets/orderRows.js')) }}" defer></script>
        <script src="/assets/seatLimits.js?v={{ (int) filemtime(public_path('assets/seatLimits.js')) }}" defer></script>
        <script src="/assets/pillsField.js?v={{ (int) filemtime(public_path('assets/pillsField.js')) }}" defer></script>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
        @include('admin.documents.editorAssets')
    </x-slot:scripts>
    @if ($new)
        <x-record-head title="New program" :steps="$steps" :form="ShowProgram::FORM_ID" save="Create" :save-why-off="$saveWhyOff" :sections="$sections" part="programHead" :changed="$faults->form === 'program'" />
    @else
    <x-record-head :title="$program->name" :steps="$steps" :form="ShowProgram::FORM_ID" :save-why-off="$saveWhyOff" :sections="$sections"
                   :discard="route('admin.programs.show', ['programId' => $program->id, ...$fromList])" :redraw="ShowProgram::WHOLE" part="programHead" :changed="$faults->form === 'program'"
                   :tone="$program->retiredAt === null && $program->needsMoreInstructors ? Tone::Warning : Tone::Neutral">
        <x-slot:line>
            @if ($program->retiredAt !== null)
                <x-status tone="neutral" data-testid="retired">Deleted</x-status>
            @else
                @if ($program->nextSession !== null)
                    <x-status tone="success" data-testid="scheduled">Scheduled</x-status>
                @else
                    <x-status tone="warning" data-testid="scheduled">Not scheduled</x-status>
                @endif
                @if ($program->needsMoreInstructors)
                    <x-status tone="warning" data-testid="needsMoreInstructors">Needs more instructors</x-status>
                @endif
            @endif
        </x-slot:line>
        <x-slot:facts>
            <span data-testid="programNext">{{ $program->nextSession?->startsAt !== null ? 'Next session '.SessionWords::shortDay($program->nextSession->startsAt, $organizationTime->zone(), $clock->now()) : 'No session scheduled' }}</span>
            @if (is_array($classes))
                <span data-testid="programComing">{{ count($classes) }} coming</span>
            @endif
        </x-slot:facts>
        <x-slot:actions>
            @if ($program->retiredAt === null)
                <x-permitted-action item operation="retireProgram" label="Delete" testid="retireProgram">
                    <x-confirm-action item id="retireProgram" testid="retireProgram" label="Delete" title="Delete this program?" confirm="Delete" method="delete"
                                      :action="route('admin.programs.retire', ['programId' => $program->id, ...$fromList])" :target="\App\Http\Controllers\Admin\Programs\ShowProgram::WHOLE"
                                      :etag="RecordTags::forForm(request(), \App\Http\Controllers\Admin\Programs\RetireProgram::FORM, $program->etag)">
                        <p class="mb-0">It is kept in the history and can no longer be used. It leaves the list of programs. The sessions already created from it keep its name and everything they took from it.</p>
                    </x-confirm-action>
                </x-permitted-action>
            @endif
        </x-slot:actions>
    </x-record-head>
    @endif
    @if ($pictureNotSaved !== null)
        <x-alert tone="danger" data-mh-notice data-testid="pictureNotSaved">{{ $pictureNotSaved }}</x-alert>
    @endif
    @if ($taxClassesNotSaved !== null)
        <x-alert tone="danger" data-mh-notice data-testid="taxClassesNotSaved">{{ $taxClassesNotSaved }}</x-alert>
    @endif
    @if ($linksNotSaved !== null)
        <x-alert tone="danger" data-mh-notice data-testid="programLinksNotSaved">{{ $linksNotSaved }}</x-alert>
    @endif
    <div id="programBody" data-mh-part class="mh-record">
        @include('admin.shared.formRefusal', ['form' => 'retire'])
        <p class="text-secondary mh-record__line" data-testid="programLine">
            @if ($new)
                What it is, who can attend, and what every session of it starts from.
            @elseif ($program->retiredAt !== null)
                It is offered to no new session. The sessions created from it keep its name.
            @else
                Changes reach every session of it, but scheduled sessions keep their access and registered people their seat and price.
            @endif
        </p>
        <form id="{{ ShowProgram::FORM_ID }}" class="mh-record__form" method="post" action="{{ $new ? route('admin.programs.store') : route('admin.programs.change', ['programId' => $program->id, ...$fromList]) }}" enctype="multipart/form-data"
              data-mh-file-not-arrived="{{ app(\App\Support\Kit\FileUploads::class)->notArrived() }}" @if ($new) data-mh-page @else data-mh-target="{{ \App\Http\Controllers\Admin\Programs\ShowProgram::WHOLE }}" @endif data-testid="programForm">
            @csrf
            @if ($new)
                <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            @else
                <x-record-tag :etag="$etag" />
                @method('PATCH')
                @foreach ($fromList as $field => $value)
                    <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                @endforeach
            @endif
            @if ($formRefusal !== null && ! PictureInput::isOfThePicture($formRefusal))
                <div class="mh-record__refusal" data-testid="programRefused"><x-refusal :refusal="$formRefusal" /></div>
            @endif
            @if ($othersSaved)
                <x-alert tone="info" data-testid="othersSaved">{{ $othersSaved }}</x-alert>
            @endif
            @if ($ownWhyOff !== null)
                <div class="form-hint mb-3" data-testid="programNoPermission">{{ $ownWhyOff }}</div>
            @endif
            <fieldset @disabled($ownWhyOff !== null) data-testid="programOwnFields" class="mh-record__fields">
                <x-record-section id="programDetails" title="Details" testid="sectionDetails">
                    <x-card title="About it" id="aboutTitle" testid="description" :level="3">
                        @include('admin.programs.fields', ['only' => 'about'])
                        @unless ($new)
                        <dl class="row mb-0 mt-3 text-secondary" data-testid="programDates">
                            <dt class="col-5">Created</dt><dd class="col-7"><x-moment :at="$program->createdAt" /></dd>
                            <dt class="col-5">Last updated</dt><dd @class(['col-7', 'mb-0' => $program->retiredAt === null])><x-moment :at="$program->updatedAt" /></dd>
                            @if ($program->retiredAt !== null)
                                <dt class="col-5">Deleted</dt><dd class="col-7 mb-0"><x-moment :at="$program->retiredAt" /></dd>
                            @endif
                        </dl>
                        @endunless
                    </x-card>
                        <x-card title="Picture" id="pictureTitle" testid="pictureCard" :level="3">
                            @include('admin.programs.pictureFields', ['form' => 'program'])
                        </x-card>
                        <x-card title="Who can attend" id="attendTitle" testid="attend" :level="3">
                            @include('admin.programs.fields', ['only' => 'attend'])
                        </x-card>
                        <x-card title="Reviews" id="reviewsTitle" testid="reviewsCard" :level="3">
                            @include('admin.programs.fields', ['only' => 'reviews'])
                        </x-card>
                </x-record-section>
                <x-record-section id="programPrices" title="Prices and seats" card testid="defaults">
                    @include('admin.programs.fields', ['only' => 'prices'])
                </x-record-section>
                <x-record-section id="programRoster" :title="$sections['programRoster']" testid="sectionRoster">
                    <x-card title="Roster" id="rosterTitle" testid="rules" :level="3">
                        @include('admin.programs.fields', ['only' => 'roster'])
                    </x-card>
                    <x-card title="Access overrides" id="accessTitle" testid="accessCard" :level="3">
                        @include('admin.programs.fields', ['only' => 'access'])
                    </x-card>
                </x-record-section>
                <x-record-section id="programDocumentsAndItems" :title="$sections['programDocumentsAndItems']" testid="sectionDocuments">
                    <x-card title="Documents" id="programDocumentsTitle" testid="programDocuments" :level="3">
                        @include('admin.documents.carriedFields', ['rows' => $documentRows, 'carried' => $documentsCarried, 'form' => 'program', 'signedInOrder' => true])
                    </x-card>
                    <x-card title="Links" id="programLinksTitle" testid="programLinks" :level="3">
                        <fieldset @disabled($linksWhyOff !== null) data-testid="programLinksGroup">
                            <legend class="visually-hidden">Links</legend>
                            <p class="form-hint mt-0">A video or a page to read, in this order. Every session of it shows them after its documents, to the people registered.</p>
                            <input type="hidden" name="{{ \App\Http\Controllers\Admin\Programs\ProgramLinksInput::DRAWN }}" value="{{ $links['drawn'] }}">
                            <x-repeater :name="\App\Support\Sessions\SessionLinkRows::FIELD" thing="link" :rows="$links['rows']" :blank="['title' => '', 'description' => '', 'url' => '', 'position' => '']" row="sessions.linkRow"
                                        :with="['form' => 'program', 'faults' => $faults]" testid="programLinkRow" ordered
                                        :disabled="$linksWhyOff === null ? null : 'programLinksNoPermission'" />
                            @if ($faults->fieldFor('program', \App\Support\Sessions\SessionLinkRows::FIELD) !== null)
                                <div class="invalid-feedback d-block" data-testid="programLinksFault">{{ $faults->fieldFor('program', \App\Support\Sessions\SessionLinkRows::FIELD) }}</div>
                            @endif
                            @if ($linksWhyOff !== null)
                                <div class="form-hint mb-0" id="programLinksNoPermission" data-testid="programLinksNoPermission">{{ $linksWhyOff }}</div>
                            @endif
                        </fieldset>
                    </x-card>
                    <x-card title="Store items" id="programStoreItemsTitle" testid="programStoreItems" :level="3">
                        @include('admin.store.listedFields', ['rows' => $itemRows, 'listed' => $itemsListed, 'form' => 'program', 'whyOff' => $itemsWhyOff])
                    </x-card>
                </x-record-section>
            </fieldset>
            @unless ($new)
            <x-record-section id="programPay" title="Instructor pay" card testid="instructorPay">
                @if ($notAClass)
                    <fieldset disabled data-testid="payNotAClass">
                        @if ($pay !== null)
                            @include('admin.instructorPay.fields', ['form' => 'program', 'pay' => $pay])
                        @endif
                        <p class="form-hint mb-0">{{ ProgramWords::NOT_A_CLASS }}</p>
                    </fieldset>
                @elseif ($pay !== null)
                    @include('admin.instructorPay.fields', ['form' => 'program', 'pay' => $pay])
                @else
                    <p class="text-secondary mb-0" data-testid="payHidden">{{ NoPermission::WORDS }}</p>
                @endif
            </x-record-section>
            @endunless
        </form>
        @unless ($new)
        @php($syncs = is_array($channel['list']) ? $channel['list'] : [])
        <x-record-section id="programSessions" title="Sessions" testid="sectionClasses">
            @if ($classes !== null)
                <x-card title="Coming sessions" id="classesTitle" testid="classes" :level="3">
                    @if ($classes instanceof ShownRefusal)
                        <x-refusal :refusal="$classes" />
                    @elseif ($classes === [])
                        <x-empty icon="calendar-event" testid="noClasses">No coming session of it.</x-empty>
                    @else
                        <ul class="mb-0" data-testid="classList">
                            @foreach ($classes as $class)
                                <li><a href="{{ route('admin.sessions.show', ['sessionId' => $class->id]) }}"><x-moment :at="$class->startsAt" /></a> · {{ SessionWords::state($class->state) }}</li>
                            @endforeach
                        </ul>
                    @endif
                    @if ($program->retiredAt === null)
                        <p class="mb-0 mt-3">
                            <x-button :href="route('admin.sessions.new', ['program' => $program->id])" testid="scheduleClass" operation="createSession">Schedule a session</x-button>
                        </p>
                    @endif
                </x-card>
            @endif
            @if ($program->demand !== null)
                @include('admin.programs.demand', ['demand' => $program->demand, 'lastSession' => $program->lastSession])
            @endif
            @if ($pastSessions !== null)
                <x-card title="Past sessions" id="pastTitle" testid="pastSessions" :level="3" subtitle="Newest first. Each row counts that session's own registrations, check-ins and completions." flush>
                    @if ($pastSessions instanceof ShownRefusal)
                        <div class="card-body"><x-refusal :refusal="$pastSessions" /></div>
                    @elseif ($pastSessions['rows'] === [])
                        <x-empty icon="calendar-event" testid="noPastSessions">No past session of it.</x-empty>
                    @else
                        <x-table label="Past sessions" :headings="['Day', 'Instructors', 'Registered', 'Checked in', 'Completed']">
                            @foreach ($pastSessions['rows'] as $past)
                                <tr data-testid="pastSession">
                                    <td><a href="{{ route('admin.sessions.show', ['sessionId' => $past['id']]) }}"><x-moment :at="$past['startsAt']" /></a></td>
                                    <td>{{ $past['instructors'] === '' ? 'None' : $past['instructors'] }}</td>
                                    <td>{{ $past['registered'] === null ? '—' : \App\Support\Admin\SystemWords::number($past['registered']) }}</td>
                                    <td>{{ $past['checkedIn'] === null ? '—' : \App\Support\Admin\SystemWords::number($past['checkedIn']) }}</td>
                                    <td>{{ $past['completed'] === null ? '—' : \App\Support\Admin\SystemWords::number($past['completed']) }}</td>
                                </tr>
                            @endforeach
                            <x-slot:foot>
                                <tr data-testid="pastSessionsTotals">
                                    <th scope="row" colspan="2">{{ $pastSessions['of'] !== null ? 'The latest '.\App\Support\Admin\SystemWords::number(count($pastSessions['rows'])).' of '.\App\Support\Admin\SystemWords::number($pastSessions['of']).' past sessions' : (count($pastSessions['rows']) === 1 ? 'The 1 past session' : 'All '.\App\Support\Admin\SystemWords::number(count($pastSessions['rows'])).' past sessions') }}</th>
                                    @foreach (['registered' => 'Registered', 'checkedIn' => 'Checked in', 'completed' => 'Completed'] as $count => $heading)
                                        <td>{{ $pastSessions['totals'][$count] === null ? '—' : \App\Support\Admin\SystemWords::number($pastSessions['totals'][$count]) }}</td>
                                    @endforeach
                                </tr>
                            </x-slot:foot>
                        </x-table>
                    @endif
                </x-card>
            @endif
                <x-card title="Instructors" id="instructorsTitle" :level="3" part="instructorsList" testid="instructors" flush>
                    @if ($program->retiredAt === null)
                        <x-slot:actions>
                            <x-permitted-action operation="addProgramInstructor" :when="! $notAClass" label="Add an instructor" testid="addInstructor" :words="$notAClass ? ProgramWords::NOT_A_CLASS : \App\Support\Kit\NoPermission::WORDS">
                                <x-button :href="route('admin.programs.instructors.find', ['programId' => $program->id])" modal :target="\App\Http\Controllers\Admin\Programs\ShowProgram::INSTRUCTORS" testid="addInstructor" operation="addProgramInstructor">Add an instructor</x-button>
                            </x-permitted-action>
                        </x-slot:actions>
                    @endif
                    @if ($faults->refusalFor(ProgramInstructorCard::FORM) !== null)
                        <div class="card-body pb-0" data-testid="instructorsRefused"><x-refusal :refusal="$faults->refusalFor(ProgramInstructorCard::FORM)" /></div>
                    @endif
                    @if ($instructors === null)
                        <x-empty icon="user" testid="noInstructors">{{ ProgramWords::NOT_A_CLASS }}</x-empty>
                    @elseif ($instructors['list'] instanceof ShownRefusal)
                        <div class="card-body"><x-refusal :refusal="$instructors['list']" /></div>
                    @elseif ($instructors['list']->items === [])
                        <x-empty icon="user" testid="noInstructors">No instructors yet</x-empty>
                    @else
                        <x-table label="Instructors" :headings="['Name', 'Status', 'Actions']" :actions="true">
                            @foreach ($instructors['list']->items as $row)
                                @php($instructor = $row->person)
                                <tr data-testid="instructor">
                                    <td>
                                        <x-person-link :person="$instructor" :href="$instructors['links'][$instructor->id] ?? false" />
                                    </td>
                                    <td>
                                        @if ($row->active)
                                            <x-status tone="success" data-testid="instructorActive">Teaching</x-status>
                                        @else
                                            <x-status tone="neutral" data-testid="instructorNotActive">Paused</x-status>
                                        @endif
                                    </td>
                                    <td>
                                        <div class="d-flex flex-wrap gap-2">
                                            @php($mark = $row->active ? ['Pause teaching', 'markNotActive', '0'] : ['Resume teaching', 'markActive', '1'])
                                            <x-permitted-action operation="changeProgramInstructor" :relationships="$instructor->id === $viewerId ? [Relationship::ProgramInstructor, Relationship::Own] : []" :label="$mark[0]" :testid="$mark[1]" small>
                                                <form method="post" action="{{ route('admin.programs.instructors.change', ['programId' => $program->id, 'personId' => $instructor->id]) }}" class="m-0" data-mh-target="{{ \App\Http\Controllers\Admin\Programs\ShowProgram::INSTRUCTORS }}">
                                                    @csrf
                                                    @method('patch')
                                                    <x-record-tag :etag="RecordTags::forForm(request(), ProgramInstructorCard::FORM, $row->etag)" />
                                                    <input type="hidden" name="{{ ChangeProgramInstructor::ACTIVE }}" value="{{ $mark[2] }}">
                                                    <x-button small :of="$instructor->name" :testid="$mark[1]">{{ $mark[0] }}</x-button>
                                                </form>
                                            </x-permitted-action>
                                            <x-permitted-action operation="removeProgramInstructor" label="Remove" testid="removeInstructor" small>
                                                <x-confirm-action :id="'removeInstructor'.$loop->index" testid="removeInstructor" label="Remove" small :title="'Remove '.$instructor->name.' from the instructors?'" confirm="Remove" method="delete"
                                                                  :action="route('admin.programs.instructors.remove', ['programId' => $program->id, 'personId' => $instructor->id])" :target="\App\Http\Controllers\Admin\Programs\ShowProgram::INSTRUCTORS" />
                                            </x-permitted-action>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </x-table>
                        <x-pager target="instructorsList" :list="$instructors['list']" :cursor="$instructors['list']->nextCursor" :name="ProgramInstructorCard::CURSOR" :filters="[]" label="Pages of the instructors" :footer="true" />
                    @endif
                </x-card>
                <x-card :title="DirectorySyncWords::PROGRAM_TITLE" id="programDirectorySyncTitle" :level="3" part="programDirectorySync" testid="programDirectorySync" :subtitle="DirectorySyncWords::PROGRAM_LINE" flush>
                    @if ($faults->refusalFor(RemoveDirectorySync::FORM) !== null)
                        <div class="card-body pb-0" data-testid="programDirectorySyncRefused"><x-refusal :refusal="$faults->refusalFor(RemoveDirectorySync::FORM)" /></div>
                    @endif
                    @if ($channel['list'] === null)
                        <x-empty testid="programDirectorySyncHidden">{{ DirectorySyncWords::CANNOT_SEE }}</x-empty>
                    @elseif ($channel['list'] instanceof ShownRefusal)
                        <div class="card-body"><x-refusal :refusal="$channel['list']" /></div>
                    @elseif ($syncs === [])
                        <x-empty testid="noProgramDirectorySync">
                            {{ DirectorySyncWords::PROGRAM_EMPTY }}
                            @if ($program->retiredAt === null)
                                @php($addLabel = DirectorySyncWords::programAdd($channel['services']))
                                <x-slot:action>
                                    <x-permitted-action operation="createDirectorySync" :when="$channel['services'] !== []" :label="$addLabel" testid="addProgramDirectorySync" :words="$channel['services'] === [] ? DirectorySyncWords::NO_SERVICE : NoPermission::WORDS">
                                        <x-button :href="route('admin.directorySyncs.new', [MailingListInput::SET => PeopleSetKey::CompletedProgram->value, MailingListInput::recordField(PeopleSetRecordType::Program) => $program->id])" testid="addProgramDirectorySync">{{ $addLabel }}</x-button>
                                    </x-permitted-action>
                                </x-slot:action>
                            @endif
                        </x-empty>
                    @else
                        <x-table :label="DirectorySyncWords::PROGRAM_TITLE" :headings="['Channel', 'Directory', 'Last synced', 'Status', 'Actions']" :actions="true">
                            @foreach ($syncs as $row)
                                <tr data-testid="programDirectorySyncRow">
                                    <td>{{ $row->plugin->name }}: <a href="{{ route('admin.directorySyncs.show', ['directorySyncId' => $row->id]) }}" data-testid="programDirectorySyncLink">{{ $row->channelName }}</a>@if ($row->channelPrivate) <span class="badge bg-secondary-lt ms-1" data-testid="programChannelPrivate">Private</span>@endif</td>
                                    <td data-testid="programDirectorySyncDirectory">{{ DirectorySyncWords::directory($row, []) }}</td>
                                    <td data-testid="programDirectorySyncSynced">@if ($row->syncedAt !== null)<x-moment :at="$row->syncedAt" />@else {{ DirectorySyncWords::NOT_YET }} @endif</td>
                                    <td data-testid="programDirectorySyncStatus">{{ DirectorySyncWords::status($row) }}</td>
                                    <td>
                                        <x-permitted-action operation="removeDirectorySync" :label="DirectorySyncWords::STOP" testid="stopProgramDirectorySync" small>
                                            <x-confirm-action :id="'stopProgramDirectorySync-'.$row->id" testid="stopProgramDirectorySync" :label="DirectorySyncWords::STOP" :title="DirectorySyncWords::stopTitle($row)" :confirm="DirectorySyncWords::STOP"
                                                              :action="route('admin.directorySyncs.remove', ['directorySyncId' => $row->id])" method="delete" small :target="\App\Http\Controllers\Admin\Programs\ProgramDirectorySyncCard::PART"
                                                              :etag="old(RemoveDirectorySync::DIRECTORY_SYNC) === $row->id ? RecordTags::forForm(request(), RemoveDirectorySync::FORM, $row->etag) : $row->etag">
                                                <x-slot:fields><input type="hidden" name="{{ RemoveDirectorySync::DIRECTORY_SYNC }}" value="{{ $row->id }}"><input type="hidden" name="{{ RemoveDirectorySync::CHANNEL_NAME }}" value="{{ $row->channelName }}"><input type="hidden" name="{{ MailingListInput::recordField(PeopleSetRecordType::Program) }}" value="{{ $program->id }}"></x-slot:fields>
                                                <p>{{ DirectorySyncWords::stopSays($row) }}</p>
                                            </x-confirm-action>
                                        </x-permitted-action>
                                    </td>
                                </tr>
                            @endforeach
                        </x-table>
                    @endif
                </x-card>
        </x-record-section>
        @endunless
    </div>
</x-layouts.admin>
