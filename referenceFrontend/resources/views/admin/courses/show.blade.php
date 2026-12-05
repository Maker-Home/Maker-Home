{{--
    One course (App\Http\Controllers\Admin\Courses\ShowCourse, EVT-1, EVT-5, AGE-4, R570), as readCourse
    answers it, retired or not, drawn as its form: every field it has today filled in, saved by Save.

    With $course null it is a new course's page (App\Http\Controllers\Admin\Courses\ShowCreateCourse): the
    same head and sections, empty, with the fields the new course's form sends. Its head is "New course"
    with Back alone to the list and Create where Save stands, and no More and no Discard; its form is sent
    as a page (POST to admin.courses.store, data-mh-page) with its idempotency key ($idempotencyKey) and no
    version tag, and its button can be pressed from the start. It draws the first four sections, the
    fourth as Roster alone, and none of what only a course that exists has: when it was created, what
    refreshes it, its documents and store items, its instructor pay, and its classes and instructors.

    Its head (<x-record-head>, the part #courseHead) stays in view as the page scrolls: the way back to the
    list and stepping through it ($steps), the course's name with "Deleted" or "Needs more instructors"
    beside it where it is so (on a narrow screen a mark in the status's colour), then "Unsaved changes", Discard, More and Save, and under them the links to
    the six sections. More holds Delete (retireCourse), behind a box that asks first, drawn disabled for a
    person who may not call it, which a retired course does not draw; on a narrow screen it holds Discard
    changes too.
    $saveWhyOff is the kit's sentence where the person may change nothing of the course: the head then
    draws it in place of Save. Under the head a line says what the course's fields apply to, and
    $pictureNotSaved and $taxClassesNotSaved are the notices that stay where the course was just created
    and its picture or a tax class of its lines refused.

    The form (#courseForm, PATCH to admin.courses.change, sent as multipart for its picture, its address
    carrying the list the page was opened from) holds five sections, each laid out by <x-record-section>,
    of the fields the Edit form held, drawn by admin/courses/fields.blade.php one part at a time ($only),
    with the course's version tag ($etag) and, above them, the refusal of the form where it is not the
    picture's alone and the line that the other changes were saved ($othersSaved):
    1. Details: About it (name, description, categories, picture, and when it was created, last updated
       and deleted) beside Who can attend (who can come, required before registering, agreements).
    2. Prices and seats, the whole width: its pricing levels, the time for changing one, the materials
       fee kept, the tax classes of its lines ($taxChoices), its duration and its seats.
    3. What it gives, the whole width: Grants (what completing a class of it grants, and what it
       refreshes, which each certification sets on its own page and is read here) and Access, the doors
       and tools its classes' registrations open ($accessChoices).
    4. Roster and documents: Roster (its type, $rosterTypes, its scope and the fields its instructors can
       edit, $editableFields) beside Documents and store items (admin.documents.carriedFields from
       $documentRows and $documentsCarried, admin.store.listedFields from $itemRows, $itemsListed and
       $itemsWhyOff).
    5. Instructor pay (admin.instructorPay.fields), where $pay is given; otherwise the kit's sentence.
    The fields a person may not change are drawn disabled with the kit's sentence: its own fields,
    documents and picture where $mayManage is false, and the pay where $pay says why.

    Under the form, the sixth section, Classes and instructors, holds the cards that are records of their
    own and act in place apart from Save: Upcoming classes ($classes: the list, a ShownRefusal, or null for
    a person who may not see every event) with Schedule a class, which opens the event form in a modal and
    goes on to the new event's page, drawn disabled where the person may not call createEvent, and Demand
    (admin/courses/demand.blade.php) where the API gives it; beside them Instructors ($instructors,
    CourseInstructorCard: each name a link where the card gives one, its Status, Mark not active or Mark
    active, one press that asks nothing, and Remove behind a box that asks first, Add an instructor heading
    the card but on a retired course, each drawn disabled where the admin may not make its call; "No
    instructors yet" for none) and its Synced course directory ($channel, CourseDirectorySyncCard: each
    directory sync, its channel's name a link to its page, with Last synced, Status and Stop syncing, or "Not synced." with the button that leads
    to the page that adds a directory sync; "You can't see directory syncs." where the admin may not see them).

    Beside the sections, on a course that exists, the At a glance column (admin.courses.glance): whether a
    class of it is scheduled with the next one's day, and the Summary.

    Every press acts in place (public/assets/parts.js). The page's parts: its head (#courseHead) and
    everything under it (#courseBody), which holds the form, the instructors (#instructorsList) and its
    directory syncs (#courseDirectorySync). Save, Discard and Delete redraw the head and the body
    (ShowCourse::WHOLE), Delete's refusal drawn at the top of the body; a row's Mark active, Mark not active
    and Remove redraw the instructors and the head (ShowCourse::INSTRUCTORS), their refusal drawn in the
    card. Add an instructor opens the page that finds a person in a modal, whose Add redraws the same parts.
    The card's button's save and a row's Stop syncing redraw the card (CourseDirectorySyncCard::PART). The
    page loads public/assets/recordHead.js for its head, orderRows.js, which orders the documents and the
    items ticked, formFits.js and camera.js.
--}}
@use('App\ApiClient\PeopleSetKey')
@use('App\Enums\Tone')
@use('App\ApiClient\PeopleSetRecordType')
@use('App\ApiClient\Relationship')
@use('App\Http\Controllers\Admin\Courses\ChangeCourseInstructor')
@use('App\Http\Controllers\Admin\Courses\CourseInstructorCard')
@use('App\Http\Controllers\Admin\Courses\ShowCourse')
@use('App\Http\Controllers\Admin\DirectorySyncs\RemoveDirectorySync')
@use('App\Http\Controllers\Admin\Events\EventPictureInput')
@use('App\Http\Controllers\Admin\MailingLists\MailingListInput')
@use('App\Support\Admin\DirectorySyncWords')
@use('App\Support\Admin\Events\EventWords')
@use('App\Support\Admin\Lists\ListAddress')
@use('App\Support\Admin\Lists\Stepping')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Api\ShownRefusal')
@use('App\Support\Kit\NoPermission')
@php
    $formRefusal = $faults->refusalFor('course');
    $new = $course === null;
    $sections = $new ? [
        'courseDetails' => 'Details',
        'coursePrices' => 'Prices and seats',
        'courseGives' => 'What it gives',
        'courseRoster' => 'Roster',
    ] : [
        'courseDetails' => 'Details',
        'coursePrices' => 'Prices and seats',
        'courseGives' => 'What it gives',
        'courseRoster' => 'Roster and documents',
        'coursePay' => 'Instructor pay',
        'courseClasses' => 'Classes and instructors',
    ];
    $ownWhyOff = $mayManage ? null : NoPermission::WORDS;
    $pictureAddress = $course?->picture === null ? null : route('admin.courses.picture', ['courseId' => $course->id, 'coursePictureId' => $course->picture->id]);
    $fromList = array_filter(array_intersect_key(request()->query(), [ListAddress::FIELD => true, Stepping::AT => true]), 'is_string');
@endphp
<x-layouts.admin :title="$course?->name ?? 'New course'">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
        <script src="/assets/orderRows.js?v={{ (int) filemtime(public_path('assets/orderRows.js')) }}" defer></script>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    @if ($new)
        <x-record-head title="New course" :steps="$steps" :form="ShowCourse::FORM_ID" save="Create" :save-why-off="$saveWhyOff" :sections="$sections" part="courseHead" :changed="$faults->form === 'course'" />
    @else
    <x-record-head :title="$course->name" :steps="$steps" :form="ShowCourse::FORM_ID" :save-why-off="$saveWhyOff" :sections="$sections"
                   :discard="route('admin.courses.show', ['courseId' => $course->id, ...$fromList])" :redraw="ShowCourse::WHOLE" part="courseHead" :changed="$faults->form === 'course'"
                   :tone="$course->retiredAt === null && $course->needsMoreInstructors ? Tone::Warning : Tone::Neutral">
        <x-slot:line>
            @if ($course->retiredAt !== null)
                <x-status tone="neutral" data-testid="retired">Deleted</x-status>
            @elseif ($course->needsMoreInstructors)
                <x-status tone="warning" data-testid="needsMoreInstructors">Needs more instructors</x-status>
            @endif
        </x-slot:line>
        <x-slot:actions>
            @if ($course->retiredAt === null)
                <x-permitted-action item operation="retireCourse" label="Delete" testid="retireCourse">
                    <x-confirm-action item id="retireCourse" testid="retireCourse" label="Delete" title="Delete this course?" confirm="Delete" method="delete"
                                      :action="route('admin.courses.retire', ['courseId' => $course->id, ...$fromList])" :target="\App\Http\Controllers\Admin\Courses\ShowCourse::WHOLE"
                                      :etag="RecordTags::forForm(request(), \App\Http\Controllers\Admin\Courses\RetireCourse::FORM, $course->etag)">
                        <p class="mb-0">It is kept in the history and can no longer be used. It leaves the list of courses. The classes already created from it keep its name and everything they took from it.</p>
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
    <div id="courseBody" data-mh-part class="mh-record">
        @include('admin.shared.formRefusal', ['form' => 'retire'])
        <p class="text-secondary mh-record__line" data-testid="courseLine">
            @if ($new)
                What it is, who can attend, and what every class of it starts from.
            @elseif ($course->retiredAt !== null)
                It is offered to no new class. The classes created from it keep its name.
            @else
                What it is, who can attend, its prices, its duration and its seats apply to every class of it, those on the calendar included. A person already registered keeps their seat and what they paid.
            @endif
        </p>
        <form id="{{ ShowCourse::FORM_ID }}" class="mh-record__form" method="post" action="{{ $new ? route('admin.courses.store') : route('admin.courses.change', ['courseId' => $course->id, ...$fromList]) }}" enctype="multipart/form-data"
              data-mh-file-not-arrived="{{ app(\App\Support\Kit\FileUploads::class)->notArrived() }}" @if ($new) data-mh-page @else data-mh-target="{{ \App\Http\Controllers\Admin\Courses\ShowCourse::WHOLE }}" @endif data-testid="courseForm">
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
            @if ($formRefusal !== null && ! EventPictureInput::isOfThePicture($formRefusal))
                <div class="mh-record__refusal" data-testid="courseRefused"><x-refusal :refusal="$formRefusal" /></div>
            @endif
            @if ($othersSaved)
                <x-alert tone="info" data-testid="othersSaved">{{ $othersSaved }}</x-alert>
            @endif
            @if ($ownWhyOff !== null)
                <div class="form-hint mb-3" data-testid="courseNoPermission">{{ $ownWhyOff }}</div>
            @endif
            <fieldset @disabled($ownWhyOff !== null) data-testid="courseOwnFields" class="mh-record__fields">
                <x-record-section id="courseDetails" title="Details" testid="sectionDetails">
                    <x-card title="About it" id="aboutTitle" testid="description" :level="3">
                        @include('admin.courses.fields', ['only' => 'about'])
                        @include('admin.courses.pictureFields', ['form' => 'course', 'pictureAddress' => $pictureAddress])
                        @unless ($new)
                        <dl class="row mb-0 mt-3 text-secondary" data-testid="courseDates">
                            <dt class="col-5">Created</dt><dd class="col-7"><x-moment :at="$course->createdAt" /></dd>
                            <dt class="col-5">Last updated</dt><dd @class(['col-7', 'mb-0' => $course->retiredAt === null])><x-moment :at="$course->updatedAt" /></dd>
                            @if ($course->retiredAt !== null)
                                <dt class="col-5">Deleted</dt><dd class="col-7 mb-0"><x-moment :at="$course->retiredAt" /></dd>
                            @endif
                        </dl>
                        @endunless
                    </x-card>
                    <x-slot:side>
                        <x-card title="Who can attend" id="attendTitle" testid="attend" :level="3">
                            @include('admin.courses.fields', ['only' => 'attend'])
                        </x-card>
                    </x-slot:side>
                </x-record-section>
                <x-record-section id="coursePrices" title="Prices and seats" card testid="defaults">
                    @include('admin.courses.fields', ['only' => 'prices'])
                </x-record-section>
                <x-record-section id="courseGives" title="What it gives" testid="certifications">
                    <x-card title="Grants" id="grantsTitle" testid="grantsCard" :level="3">
                        @include('admin.courses.fields', ['only' => 'grants'])
                        @unless ($new)
                        <p class="mb-0" data-testid="refreshes">
                            <span class="fw-medium">Refreshes:</span>
                            @if ($course->refreshedCertifications === [])
                                None.
                            @else
                                @foreach ($course->refreshedCertifications as $certification)
                                    <a href="{{ route('admin.certifications.show', ['certificationId' => $certification->id]) }}">{{ $certification->name }}</a>@if (! $loop->last), @endif
                                @endforeach
                            @endif
                        </p>
                        @endunless
                        <div class="form-hint">Each certification sets the course that refreshes it, on its own page.</div>
                    </x-card>
                    <x-card title="Access" id="accessTitle" testid="accessCard" :level="3">
                        @include('admin.courses.fields', ['only' => 'access'])
                    </x-card>
                </x-record-section>
                <x-record-section id="courseRoster" :title="$sections['courseRoster']" testid="sectionRoster">
                    <x-card title="Roster" id="rosterTitle" testid="rules" :level="3">
                        @include('admin.courses.fields', ['only' => 'roster'])
                    </x-card>
                    @unless ($new)
                    <x-slot:side>
                        <x-card title="Documents and store items" id="courseDocumentsTitle" testid="courseDocuments" :level="3">
                            @include('admin.documents.carriedFields', ['rows' => $documentRows, 'carried' => $documentsCarried, 'form' => 'course', 'signedInOrder' => true])
                            @include('admin.store.listedFields', ['rows' => $itemRows, 'listed' => $itemsListed, 'form' => 'course', 'whyOff' => $itemsWhyOff])
                        </x-card>
                    </x-slot:side>
                    @endunless
                </x-record-section>
            </fieldset>
            @unless ($new)
            <x-record-section id="coursePay" title="Instructor pay" card testid="instructorPay">
                @if ($pay !== null)
                    @include('admin.instructorPay.fields', ['form' => 'course', 'pay' => $pay])
                @else
                    <p class="text-secondary mb-0" data-testid="payHidden">{{ NoPermission::WORDS }}</p>
                @endif
            </x-record-section>
            @endunless
        </form>
        @unless ($new)
        @php($syncs = $channel['list'] instanceof \App\ApiClient\DirectorySyncList ? $channel['list']->items : [])
        <x-record-section id="courseClasses" title="Classes and instructors" testid="sectionClasses">
            @if ($classes !== null)
                <x-card title="Upcoming classes" id="classesTitle" testid="classes" :level="3">
                    @if ($classes instanceof ShownRefusal)
                        <x-refusal :refusal="$classes" />
                    @elseif ($classes === [])
                        <p class="text-secondary mb-0">No upcoming class of it.</p>
                    @else
                        <ul class="mb-0" data-testid="classList">
                            @foreach ($classes as $class)
                                <li><a href="{{ route('admin.events.show', ['eventId' => $class->id]) }}">{{ $class->meetings === [] ? 'No meeting yet' : EventWords::day($class->meetings[0]->day) }}</a> · {{ EventWords::state($class->state) }}</li>
                            @endforeach
                        </ul>
                    @endif
                    @if ($course->retiredAt === null)
                        <p class="mb-0 mt-3">
                            <x-button :href="route('admin.events.new', ['course' => $course->id])" testid="scheduleClass" operation="createEvent">Schedule a class</x-button>
                        </p>
                    @endif
                </x-card>
            @endif
            @if ($course->demand !== null)
                @include('admin.courses.demand', ['demand' => $course->demand, 'lastClass' => $course->lastClass])
            @endif
            <x-slot:side>
                <x-card title="Instructors" id="instructorsTitle" :level="3" part="instructorsList" testid="instructors" flush>
                    @if ($course->retiredAt === null)
                        <x-slot:actions>
                            <x-button :href="route('admin.courses.instructors.find', ['courseId' => $course->id])" modal :target="\App\Http\Controllers\Admin\Courses\ShowCourse::INSTRUCTORS" testid="addInstructor" operation="addCourseInstructor">Add an instructor</x-button>
                        </x-slot:actions>
                    @endif
                    @if ($faults->refusalFor(CourseInstructorCard::FORM) !== null)
                        <div class="card-body pb-0" data-testid="instructorsRefused"><x-refusal :refusal="$faults->refusalFor(CourseInstructorCard::FORM)" /></div>
                    @endif
                    @if ($instructors['list'] instanceof ShownRefusal)
                        <div class="card-body"><x-refusal :refusal="$instructors['list']" /></div>
                    @elseif ($instructors['list']->items === [])
                        <x-empty icon="user" testid="noInstructors">No instructors yet</x-empty>
                    @else
                        <x-table label="Instructors" :headings="['Name', 'Status', 'Actions']" :actions="true">
                            @foreach ($instructors['list']->items as $row)
                                @php($instructor = $row->person)
                                <tr data-testid="instructor">
                                    <td>
                                        @if (isset($instructors['links'][$instructor->id]))
                                            <a href="{{ $instructors['links'][$instructor->id] }}">{{ $instructor->name }}</a>
                                        @else
                                            {{ $instructor->name }}
                                        @endif
                                    </td>
                                    <td>
                                        @if ($row->active)
                                            <x-status tone="success" data-testid="instructorActive">Active</x-status>
                                        @else
                                            <x-status tone="neutral" data-testid="instructorNotActive">Not active</x-status>
                                        @endif
                                    </td>
                                    <td>
                                        <div class="d-flex flex-wrap gap-2">
                                            @php($mark = $row->active ? ['Mark not active', 'markNotActive', '0'] : ['Mark active', 'markActive', '1'])
                                            <x-permitted-action operation="changeCourseInstructor" :relationships="$instructor->id === $viewerId ? [Relationship::CourseInstructor, Relationship::Own] : []" :label="$mark[0]" :testid="$mark[1]" small>
                                                <form method="post" action="{{ route('admin.courses.instructors.change', ['courseId' => $course->id, 'personId' => $instructor->id]) }}" class="m-0" data-mh-target="{{ \App\Http\Controllers\Admin\Courses\ShowCourse::INSTRUCTORS }}">
                                                    @csrf
                                                    @method('patch')
                                                    <x-record-tag :etag="RecordTags::forForm(request(), CourseInstructorCard::FORM, $row->etag)" />
                                                    <input type="hidden" name="{{ ChangeCourseInstructor::ACTIVE }}" value="{{ $mark[2] }}">
                                                    <x-button small :of="$instructor->name" :testid="$mark[1]">{{ $mark[0] }}</x-button>
                                                </form>
                                            </x-permitted-action>
                                            <x-permitted-action operation="removeCourseInstructor" label="Remove" testid="removeInstructor" small>
                                                <x-confirm-action :id="'removeInstructor'.$loop->index" testid="removeInstructor" label="Remove" small :title="'Remove '.$instructor->name.' from the instructors?'" confirm="Remove" method="delete"
                                                                  :action="route('admin.courses.instructors.remove', ['courseId' => $course->id, 'personId' => $instructor->id])" :target="\App\Http\Controllers\Admin\Courses\ShowCourse::INSTRUCTORS" />
                                            </x-permitted-action>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </x-table>
                        <x-admin.pager target="instructorsList" :list="$instructors['list']" :cursor="$instructors['list']->nextCursor" :name="CourseInstructorCard::CURSOR" :filters="[]" label="Pages of the instructors" :footer="true" />
                    @endif
                </x-card>
                <x-card :title="DirectorySyncWords::COURSE_TITLE" id="courseDirectorySyncTitle" :level="3" part="courseDirectorySync" testid="courseDirectorySync" :subtitle="DirectorySyncWords::courseLine($syncs)" flush>
                    @if ($faults->refusalFor(RemoveDirectorySync::FORM) !== null)
                        <div class="card-body pb-0" data-testid="courseDirectorySyncRefused"><x-refusal :refusal="$faults->refusalFor(RemoveDirectorySync::FORM)" /></div>
                    @endif
                    @if ($channel['list'] === null)
                        <x-empty testid="courseDirectorySyncHidden">{{ DirectorySyncWords::CANNOT_SEE }}</x-empty>
                    @elseif ($channel['list'] instanceof ShownRefusal)
                        <div class="card-body"><x-refusal :refusal="$channel['list']" /></div>
                    @elseif ($syncs === [])
                        <x-empty testid="noCourseDirectorySync">
                            {{ DirectorySyncWords::COURSE_EMPTY }}
                            @if ($course->retiredAt === null)
                                @php($addLabel = DirectorySyncWords::courseAdd($channel['services']))
                                <x-slot:action>
                                    <x-permitted-action operation="createDirectorySync" :when="$channel['services'] !== []" :label="$addLabel" testid="addCourseDirectorySync" :words="$channel['services'] === [] ? DirectorySyncWords::NO_SERVICE : NoPermission::WORDS">
                                        <x-button :href="route('admin.directorySyncs.new', [MailingListInput::SET => PeopleSetKey::CompletedCourse->value, MailingListInput::recordField(PeopleSetRecordType::Course) => $course->id])" testid="addCourseDirectorySync">{{ $addLabel }}</x-button>
                                    </x-permitted-action>
                                </x-slot:action>
                            @endif
                        </x-empty>
                    @else
                        <x-table :label="DirectorySyncWords::COURSE_TITLE" :headings="['Channel', 'Last synced', 'Status', 'Actions']" :actions="true">
                            @foreach ($syncs as $row)
                                <tr data-testid="courseDirectorySyncRow">
                                    <td>{{ $row->plugin->name }}: <a href="{{ route('admin.directorySyncs.show', ['directorySyncId' => $row->id]) }}" data-testid="courseDirectorySyncLink">{{ $row->channelName }}</a>@if ($row->channelPrivate) <span class="badge bg-secondary-lt ms-1" data-testid="courseChannelPrivate">Private</span>@endif</td>
                                    <td data-testid="courseDirectorySyncSynced">@if ($row->syncedAt !== null)<x-moment :at="$row->syncedAt" />@else {{ DirectorySyncWords::NOT_YET }} @endif</td>
                                    <td data-testid="courseDirectorySyncStatus">{{ DirectorySyncWords::status($row) }}</td>
                                    <td>
                                        <x-permitted-action operation="removeDirectorySync" :label="DirectorySyncWords::STOP" testid="stopCourseDirectorySync" small>
                                            <x-confirm-action :id="'stopCourseDirectorySync-'.$row->id" testid="stopCourseDirectorySync" :label="DirectorySyncWords::STOP" :title="DirectorySyncWords::stopTitle($row)" :confirm="DirectorySyncWords::STOP"
                                                              :action="route('admin.directorySyncs.remove', ['directorySyncId' => $row->id])" method="delete" small :target="\App\Http\Controllers\Admin\Courses\CourseDirectorySyncCard::PART"
                                                              :etag="old(RemoveDirectorySync::DIRECTORY_SYNC) === $row->id ? RecordTags::forForm(request(), RemoveDirectorySync::FORM, $row->etag) : $row->etag">
                                                <x-slot:fields><input type="hidden" name="{{ RemoveDirectorySync::DIRECTORY_SYNC }}" value="{{ $row->id }}"><input type="hidden" name="{{ RemoveDirectorySync::CHANNEL_NAME }}" value="{{ $row->channelName }}"><input type="hidden" name="{{ MailingListInput::recordField(PeopleSetRecordType::Course) }}" value="{{ $course->id }}"></x-slot:fields>
                                                <p>{{ DirectorySyncWords::stopSays($row) }}</p>
                                            </x-confirm-action>
                                        </x-permitted-action>
                                    </td>
                                </tr>
                            @endforeach
                        </x-table>
                    @endif
                </x-card>
            </x-slot:side>
        </x-record-section>
        @include('admin.courses.glance')
        @endunless
    </div>
</x-layouts.admin>
