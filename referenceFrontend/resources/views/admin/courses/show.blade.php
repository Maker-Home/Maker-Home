{{--
    One course (App\Http\Controllers\Admin\Courses\ShowCourse, EVT-1, EVT-5, AGE-4, R570), as readCourse
    answers it, retired or not. It leads with its actions: Edit, whose form opens in a modal and holds every fact of it and how its
    instructors are paid, enabled for a person who may call changeCourse or set the pay ($editEnabled), and
    Delete (retireCourse), behind a box that asks first, which a retired course does not draw; each drawn
    disabled for a person who may not use it.
    Beside it, its prices and seats, which every class of it takes, a price not set told apart from zero.
    Its picture, which every class of it shows as its own, stands at the head of its description, drawn
    small from the admin's own address; Edit's form sets and removes it. $pictureNotSaved is the notice
    that stays, where the course was just created and its picture refused; $taxClassesNotSaved the one where a
    tax class of its lines was refused. Under its description, its rules, which every class of it follows from the moment they change:
    its categories, who can come (<x-who-can-come>, read only here), whether agreements are required and its roster type
    ($roster: "Roster: Onboarding", or the sentence for a type that is not installed), and under it its
    roster scope and the fields its instructors can edit ($editableFields, or "None"). Then its certifications:
    what completing a class of it grants, what it refreshes and what a person must hold to register, each
    a link to the certification's page, of those the admin may see. Above its rules, where the API gives
    it, its demand (admin/courses/demand.blade.php). Then its instructors ($instructors,
    App\Http\Controllers\Admin\Courses\CourseInstructorCard): each name a link to the person's page where the
    card gives one, its Status, Active or Not active, and its actions: Mark not active or Mark active,
    one press that asks nothing, and Remove behind a box that asks first. Add an instructor heads the card,
    except on a retired course, which takes none. Each is drawn disabled, with the kit's sentence, where the
    admin may not make its call (<x-permitted-action>: addCourseInstructor, changeCourseInstructor, removeCourseInstructor); "No instructors yet" for none. The header says
    "Needs more instructors" where the API says the course does, which a retired course never does. Then
    its documents (#courseDocuments, admin/documents/carriedList.blade.php), in their order, each a link to
    the document's page with "Must be signed" beside each that must be, or, with none, a sentence
    of what the card is for; they are chosen in Edit, and the card draws no press of its own. The page
    loads public/assets/orderRows.js, which orders the documents ticked in Edit's modal. Then
    its Synced course directory ($channel, App\Http\Controllers\Admin\Courses\CourseDirectorySyncCard), whose
    line under the title follows the syncs' removesPeople: each directory sync of the people who completed
    it, its channel as "{chat service}: {channel}" with Private where it is, Last synced and Status, and
    Stop syncing, the Directory sync page's confirm, which redraws the card; with none, "Not synced." and,
    on a course not retired, a button named for the one chat service that syncs channels ("Sync to a
    channel" for several, and drawn disabled, saying why, for none), which opens the Directory sync form in
    a modal with its directory fixed to this course and redraws the card on its save. Both are drawn
    disabled where the admin may not make their call (createDirectorySync, removeDirectorySync), and the card says "You can't see directory
    syncs." in place of its rows where they may not see them. Then,
    where $pay is given, how they are paid (admin/instructorPay/card.blade.php), set in Edit. Then its coming classes
    ($classes: the list, a ShownRefusal, or null for a person who may not see every event), each a link to
    its page, and, on a course not retired, Schedule a class, which opens the event form with the course
    chosen, drawn disabled where the person may not call createEvent.

    Every press acts in place (public/assets/parts.js). The page's parts: its head (#courseHead) and
    everything under it (#courseBody), which holds the instructors (#instructorsList), its directory syncs
    (#courseDirectorySync) and how they are paid (#instructorPay). Edit's save and Delete redraw the head and
    the body (ShowCourse::WHOLE), Delete's refusal drawn at the top of the body; a row's Mark active, Mark
    not active and Remove redraw the instructors and the head (ShowCourse::INSTRUCTORS), their refusal
    drawn in the card. Add an instructor opens the page that finds a person in a modal, whose Add redraws
    the same parts. Schedule a class opens the event form in a modal, and its save goes on to the new
    event's page. The card's button's save and a row's Stop syncing redraw the card
    (CourseDirectorySyncCard::PART), a Stop syncing's refusal drawn in the card.
--}}
@use('App\ApiClient\PeopleSetKey')
@use('App\ApiClient\PeopleSetRecordType')
@use('App\ApiClient\Relationship')
@use('App\Http\Controllers\Admin\DirectorySyncs\RemoveDirectorySync')
@use('App\Http\Controllers\Admin\Courses\ChangeCourseInstructor')
@use('App\Http\Controllers\Admin\Courses\CourseDirectorySyncCard')
@use('App\Http\Controllers\Admin\Courses\CourseInstructorCard')
@use('App\Http\Controllers\Admin\Courses\CourseWords')
@use('App\Http\Controllers\Admin\MailingLists\MailingListInput')
@use('App\Support\Admin\DirectorySyncWords')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Admin\Events\EventWords')
@use('App\Support\Api\ShownRefusal')
@use('App\Support\Kit\NoPermission')
@php
    $description = rtrim($course->description, "\n");
@endphp
<x-layouts.admin :title="$course->name">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/orderRows.js?v={{ (int) filemtime(public_path('assets/orderRows.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="$course->name" :back="route('admin.courses.index')" back-label="Courses" id="courseHead" data-mh-part>
        @if ($course->retiredAt !== null)
            <span class="badge bg-secondary-lt" data-testid="retired">Deleted</span> It is offered to no new class. The classes created from it keep its name.
        @else
            @if ($course->needsMoreInstructors)
                <span class="badge bg-warning-lt" data-testid="needsMoreInstructors">Needs more instructors</span>
            @endif
            What it is, who can attend, its prices, its duration and its seats apply to every class of it, those on the calendar included. A person already registered keeps their seat and what they paid.
        @endif
        <x-slot:actions>
            @if ($editEnabled)
                <a class="btn btn-primary" href="{{ route('admin.courses.edit', ['courseId' => $course->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Courses\ShowCourse::WHOLE }}" data-testid="editCourse">Edit</a>
            @else
                <button type="button" class="btn btn-outline-secondary" disabled title="{{ NoPermission::WORDS }}" data-testid="editCourse">Edit<span class="visually-hidden">, {{ NoPermission::WORDS }}</span></button>
            @endif
            @if ($course->retiredAt === null)
                <x-permitted-action operation="retireCourse" label="Delete" testid="retireCourse">
                    <x-confirm-action id="retireCourse" testid="retireCourse" label="Delete" title="Delete this course?" confirm="Delete it" method="delete"
                                      :action="route('admin.courses.retire', ['courseId' => $course->id])" :target="\App\Http\Controllers\Admin\Courses\ShowCourse::WHOLE"
                                      :etag="RecordTags::forForm(request(), \App\Http\Controllers\Admin\Courses\RetireCourse::FORM, $course->etag)">
                        <p class="mb-0">It is kept in the history and can no longer be used. It leaves the list of courses. The classes already created from it keep its name and everything they took from it.</p>
                    </x-confirm-action>
                </x-permitted-action>
            @endif
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    @if ($pictureNotSaved !== null)
        <div class="alert alert-danger" role="alert" data-mh-notice data-testid="pictureNotSaved">{{ $pictureNotSaved }}</div>
    @endif
    @if ($taxClassesNotSaved !== null)
        <div class="alert alert-danger" role="alert" data-mh-notice data-testid="taxClassesNotSaved">{{ $taxClassesNotSaved }}</div>
    @endif
    <div id="courseBody" data-mh-part>
        @include('admin.shared.formRefusal', ['form' => 'retire'])
        <x-split>
            <x-slot:side>
                <x-card title="Prices and seats, for every class of it" id="defaultsTitle" testid="defaults">
                    <dl class="row mb-0">
                        <dt class="col-7">A member's price</dt><dd class="col-5" data-testid="memberPrice">{{ CourseWords::price($course->memberPrice) }}</dd>
                        <dt class="col-7">A nonmember's price</dt><dd class="col-5" data-testid="nonmemberPrice">{{ CourseWords::price($course->nonmemberPrice) }}</dd>
                        <dt class="col-7">Materials fee</dt><dd class="col-5" data-testid="materialsFee">{{ CourseWords::fee($course->materialsFee) }}</dd>
                        <dt class="col-7">Duration of a meeting</dt><dd class="col-5" data-testid="length">{{ CourseWords::length($course->lengthSeconds) }}</dd>
                        <dt class="col-7">Seats</dt><dd class="col-5" data-testid="seats">{{ CourseWords::seats($course->seats) }}</dd>
                        <dt class="col-7">Created</dt><dd class="col-5"><x-moment :at="$course->createdAt" /></dd>
                        <dt class="col-7">Last updated</dt><dd class="col-5"><x-moment :at="$course->updatedAt" /></dd>
                        @if ($course->retiredAt !== null)
                            <dt class="col-7">Deleted</dt><dd class="col-5"><x-moment :at="$course->retiredAt" /></dd>
                        @endif
                    </dl>
                </x-card>
            </x-slot:side>
            <x-card title="About it" id="aboutTitle" testid="description">
                @if ($course->picture !== null)
                    <img class="mh-event-picture mh-event-picture--small mb-3" src="{{ route('admin.courses.picture', ['courseId' => $course->id, 'coursePictureId' => $course->picture->id]) }}" width="{{ $course->picture->width }}" height="{{ $course->picture->height }}" alt="{{ $course->name }}" data-testid="coursePictureImage">
                @endif
                @if ($description === '')
                    <p class="text-secondary mb-0">No description yet.</p>
                @else
                    <p class="mb-0">
                        @foreach (explode("\n", $description) as $line)
                            {{ $line }}@if (! $loop->last)<br>@endif
                        @endforeach
                    </p>
                @endif
            </x-card>
            @if ($course->demand !== null)
                @include('admin.courses.demand', ['demand' => $course->demand, 'lastClass' => $course->lastClass])
            @endif
            <x-card title="Its rules, for every class of it" id="rulesTitle" testid="rules" class="mt-3">
                <dl class="row">
                    <dt class="col-6">Categories</dt>
                    <dd class="col-6" data-testid="categories">{{ $course->categories === [] ? 'None' : implode(', ', array_map(static fn (\App\ApiClient\CalendarNamed $category): string => $category->name, $course->categories)) }}</dd>
                    <dt class="col-6">Agreements required</dt>
                    <dd class="col-6" data-testid="agreementsAsked">{{ $course->agreementsAsked ? 'Yes' : 'No' }}</dd>
                </dl>
                <p data-testid="rosterType">{{ $roster }}</p>
                <dl class="row">
                    <dt class="col-6">Roster scope</dt>
                    <dd class="col-6" data-testid="rosterScope">{{ \App\Support\Events\RosterScopeWords::name($course->rosterScope) }}</dd>
                    <dt class="col-6">Fields instructors can edit</dt>
                    <dd class="col-6" data-testid="editableFields">{{ $editableFields }}</dd>
                </dl>
                <x-who-can-come form="course" :faults="$faults" :group="$course->whoCanCome" :read-only="true" class="mb-0" testid="courseWhoCanCome" />
            </x-card>
            <x-card title="Certifications" id="certificationsTitle" testid="certifications" class="mt-3">
                <dl class="row mb-0">
                    @foreach (['Grants' => [$course->grantedCertifications, 'grants'], 'Refreshes' => [$course->refreshedCertifications, 'refreshes'], 'Required before registering' => [$course->requiredCertifications, 'requires']] as $label => [$named, $testid])
                        <dt class="col-6">{{ $label }}</dt>
                        <dd @class(['col-6', 'mb-0' => $loop->last]) data-testid="{{ $testid }}">{!! $named === [] ? 'None' : implode(', ', array_map(static fn (\App\ApiClient\CertificationSummary $certification): string => '<a href="'.e(route('admin.certifications.show', ['certificationId' => $certification->id])).'">'.e($certification->name).'</a>', $named)) !!}</dd>
                    @endforeach
                </dl>
            </x-card>
            <section id="instructorsList" data-mh-part class="card mt-3" aria-labelledby="instructorsTitle" data-testid="instructors">
                <div class="card-header">
                    <h2 class="card-title" id="instructorsTitle">Instructors</h2>
                    @if ($course->retiredAt === null)
                        <div class="card-actions">
                            <x-permitted-action operation="addCourseInstructor" label="Add an instructor" testid="addInstructor">
                                <a class="btn btn-outline-primary" href="{{ route('admin.courses.instructors.find', ['courseId' => $course->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Courses\ShowCourse::INSTRUCTORS }}" data-testid="addInstructor">Add an instructor</a>
                            </x-permitted-action>
                        </div>
                    @endif
                </div>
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
                                        <span class="badge bg-success-lt" data-testid="instructorActive">Active</span>
                                    @else
                                        <span class="badge bg-secondary-lt" data-testid="instructorNotActive">Not active</span>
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
                                                <button type="submit" class="btn btn-sm btn-outline-secondary" data-testid="{{ $mark[1] }}">{{ $mark[0] }}<span class="visually-hidden"> {{ $instructor->name }}</span></button>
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
            </section>
            <section id="courseDocuments" data-mh-part class="card mt-3" aria-labelledby="courseDocumentsTitle" data-testid="courseDocuments">
                <div class="card-header">
                    <h2 class="card-title" id="courseDocumentsTitle">Documents</h2>
                </div>
                <div class="card-body">
                    @include('admin.documents.carriedList', ['documents' => $course->documents, 'empty' => 'No documents. Documents people get with this course, such as handouts or an agreement to sign, are listed here.'])
                </div>
            </section>
            @php($syncs = $channel['list'] instanceof \App\ApiClient\DirectorySyncList ? $channel['list']->items : [])
            <section id="courseDirectorySync" data-mh-part class="card mt-3" aria-labelledby="courseDirectorySyncTitle" data-testid="courseDirectorySync">
                <div class="card-header">
                    <div>
                        <h2 class="card-title" id="courseDirectorySyncTitle">{{ DirectorySyncWords::COURSE_TITLE }}</h2>
                        <p class="card-subtitle mb-0">{{ DirectorySyncWords::courseLine($syncs) }}</p>
                    </div>
                </div>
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
                                    <a class="btn btn-outline-primary" href="{{ route('admin.directorySyncs.new', [MailingListInput::SET => PeopleSetKey::CompletedCourse->value, MailingListInput::recordField(PeopleSetRecordType::Course) => $course->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Courses\CourseDirectorySyncCard::PART }}" data-testid="addCourseDirectorySync">{{ $addLabel }}</a>
                                </x-permitted-action>
                            </x-slot:action>
                        @endif
                    </x-empty>
                @else
                    <x-table :label="DirectorySyncWords::COURSE_TITLE" :headings="['Channel', 'Last synced', 'Status', 'Actions']" :actions="true">
                        @foreach ($syncs as $row)
                            <tr data-testid="courseDirectorySyncRow">
                                <td>{{ DirectorySyncWords::channel($row) }}@if ($row->channelPrivate) <span class="badge bg-secondary-lt ms-1" data-testid="courseChannelPrivate">Private</span>@endif</td>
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
            </section>
            <div id="instructorPay" data-mh-part>
                @if ($pay !== null)
                    @include('admin.instructorPay.card')
                @endif
            </div>
            @if ($classes !== null)
                <x-card title="Upcoming classes" id="classesTitle" testid="classes" class="mt-3">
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
                            <x-permitted-action operation="createEvent" label="Schedule a class" testid="scheduleClass"><a class="btn btn-primary" href="{{ route('admin.events.new', ['course' => $course->id]) }}" data-mh-modal data-mh-page data-testid="scheduleClass">Schedule a class</a></x-permitted-action>
                        </p>
                    @endif
                </x-card>
            @endif
        </x-split>
    </div>
</x-layouts.admin>
