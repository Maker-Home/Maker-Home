{{--
    "Courses you teach" on the page of classes (App\Services\Portal\TeachingBoard, CERT-11, POR-12), drawn
    where the person is on a course's list of instructors. $taught is the refusal of its read, drawn in its
    place, or its rows (App\Support\Portal\TaughtCourse): each course by name, which opens the course's page in
    the modal, where its instructors read its reviews (EVT-47), "Teaching" or "Paused",
    and one small button, Pause my teaching or Resume my teaching, one press with no "are you sure", which sends
    `active` as 0 or 1 (App\Http\Controllers\Portal\Teaching\ChangeActive), with an empty version tag: the
    person is given no row of the course's list of instructors, so the server asks none. Beside it, Edit the course,
    which opens the page of the course's description and picture in the modal and whose save redraws
    the board (App\Http\Controllers\Portal\Teaching\ShowCourseText), drawn disabled where the course
    answers that the person is not on its list of instructors. Under a course, each open offer of the
    person's to teach it (App\Support\Portal\OpenTeachingOffer, EVT-18), in one line with Withdraw behind
    the kit's "are you sure" (App\Http\Controllers\Portal\Teaching\WithdrawTeachingOffer); a refused
    read of the offers ($offersRefused) is drawn over the rows.
--}}
@use('App\Http\Controllers\Portal\Teaching\ChangeActive')
@use('App\Http\Controllers\Portal\Teaching\WithdrawTeachingOffer')
@use('App\Support\Api\ShownRefusal')
<x-card title="Courses you teach" id="coursesYouTeachTitle" testid="coursesYouTeach" level="3" flush>
    @if ($taught instanceof ShownRefusal)
        <div class="card-body" data-testid="coursesYouTeachRefused"><x-refusal :refusal="$taught" /></div>
    @else
        @if ($offersRefused !== null)
            <div class="card-body" data-testid="offersRefused"><x-refusal :refusal="$offersRefused" /></div>
        @endif
        <div class="list-group list-group-flush">
            @foreach ($taught as $course)
                <div class="list-group-item d-flex flex-wrap align-items-center gap-2" data-testid="taughtCourse">
                    <div class="flex-fill">
                        <a class="d-block fw-bold" href="{{ $course->page }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Classes\ShowClasses::BOARD }}" data-testid="taughtCoursePage">{{ $course->name }}</a>
                        @if ($course->active)
                            <x-status tone="success" data-testid="courseActive">Teaching</x-status>
                        @else
                            <x-status tone="neutral" data-testid="courseNotActive">Paused</x-status>
                        @endif
                    </div>
                    <form method="post" action="{{ $course->change }}" data-mh-target="{{ \App\Http\Controllers\Portal\Classes\ShowClasses::BOARD }}">
                        @csrf
                        <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), ChangeActive::FORM, null)" />
                        @method('PATCH')
                        <input type="hidden" name="{{ ChangeActive::ACTIVE }}" value="{{ $course->active ? '0' : '1' }}">
                        <x-button small :testid="$course->active ? 'markNotActive' : 'markActive'">{{ $course->active ? 'Pause my teaching' : 'Resume my teaching' }}</x-button>
                    </form>
                    <x-permitted-action :when="$course->editable" label="Edit the course" testid="editTaughtCourse" small :words="\App\Http\Controllers\Portal\Teaching\ShowCourseText::ONLY_INSTRUCTORS">
                        <x-button small :href="$course->edit" modal :target="\App\Http\Controllers\Portal\Classes\ShowClasses::BOARD" testid="editTaughtCourse">Edit the course</x-button>
                    </x-permitted-action>
                    @foreach ($course->offers as $offer)
                        <div class="w-100 d-flex flex-wrap align-items-center gap-2" data-testid="openOffer">
                            <span class="flex-fill text-secondary" data-testid="openOfferLine">{{ $offer->line }}</span>
                            <x-confirm-action :id="'withdrawOffer'.$offer->id" testid="withdrawOffer" label="Withdraw" title="Withdraw your offer?" confirm="Withdraw" method="delete"
                                              :action="$offer->withdraw" small :target="\App\Http\Controllers\Portal\Classes\ShowClasses::BOARD"
                                              :etag="old(WithdrawTeachingOffer::OFFER) === $offer->id ? \App\Support\Admin\RecordTags::forForm(request(), WithdrawTeachingOffer::FORM, $offer->etag) : $offer->etag">
                                <x-slot:fields><input type="hidden" name="{{ WithdrawTeachingOffer::OFFER }}" value="{{ $offer->id }}"></x-slot:fields>
                            </x-confirm-action>
                        </div>
                    @endforeach
                </div>
            @endforeach
        </div>
    @endif
</x-card>
