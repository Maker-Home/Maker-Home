{{--
    Add an instructor, from a course's page (App\Http\Controllers\Admin\Courses\FindCourseInstructor,
    CERT-11): a search of the roll for the person to add to $course's instructors. The box is the kit's
    combobox, Name or email, whose source is this page: as a person types it asks the page by POST and
    shows the rows it draws under the box. Each person found ($found, a page of listPeople, null before a
    search) is a row with their name, their email address where the API answers it, and Add, a form that
    adds them and goes back to the course's page, carrying the words. A refused search is drawn in place of
    the rows, and a refused addition at the top, each in the server's words.

    The course's page opens it in a modal that stays open while a search, or a page of the people found,
    is drawn in it (data-mh-modal-stays); Add closes it and redraws the instructors on the page under it.
    With script off it is a page of its own, Search draws the rows under the box with their pages, and
    Cancel leads back to the course.
--}}
@use('App\Http\Controllers\Admin\Courses\FindCourseInstructor')
@use('App\Support\Search\TypedWords')
<x-layouts.admin :title="FindCourseInstructor::TITLE" width="reading">
    <section class="mh-modal-page" data-mh-modal-body data-mh-modal-stays data-mh-modal-title="{{ FindCourseInstructor::TITLE }}" data-mh-modal-title-id="findInstructorTitle" aria-labelledby="findInstructorTitle" data-testid="findInstructorBody">
        <x-notices />
        <x-modal-header :title="FindCourseInstructor::TITLE" id="findInstructorTitle" />
        <x-combobox :source="route('admin.courses.instructors.find', ['courseId' => $course->id])" label="Name or email" :words="$words" operation="listPeople" id="find" testid="findPerson" />
        <div id="findResults" data-mh-part>
            @if ($found !== null || $refusal !== null)
                <x-combobox.rows :words="$words" :refusal="$refusal" :more="$found?->nextCursor !== null" testid="found">
                    @foreach ($found->items ?? [] as $person)
                        <x-combobox.row :id="$person->id" :name="$person->displayName" :detail="$person->email" person :photo-url="$person->photoUrl" :href="false" testid="foundPerson">
                            <form method="post" action="{{ route('admin.courses.instructors.add', ['courseId' => $course->id, 'personId' => $person->id]) }}" class="m-0" data-mh-page>
                                @csrf
                                @method('put')
                                <input type="hidden" name="{{ TypedWords::FIELD }}" value="{{ $words }}">
                                <x-button small :of="$person->displayName" data-mh-combobox-act testid="addThisInstructor">Add</x-button>
                            </form>
                        </x-combobox.row>
                    @endforeach
                    @if ($found !== null)
                        <x-slot:pager><x-admin.pager target="findResults" :list="$found" :cursor="$found->nextCursor" :name="FindCourseInstructor::CURSOR" :filters="[TypedWords::FIELD]" label="Pages of the people found" /></x-slot:pager>
                    @endif
                </x-combobox.rows>
            @endif
        </div>
        <footer class="mh-modal__actions">
            <x-button variant="link" :href="route('admin.courses.show', ['courseId' => $course->id])" data-mh-modal-close>Cancel</x-button>
        </footer>
    </section>
</x-layouts.admin>
