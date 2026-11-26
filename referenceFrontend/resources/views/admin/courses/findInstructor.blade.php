{{--
    Add an instructor, from a course's page (App\Http\Controllers\Admin\Courses\FindCourseInstructor,
    CERT-11): a search of the roll for the person to add to $course's instructors. The box is Name or email
    with Search, sent to this page; each person found ($found, a page of listPeople, null before a search)
    is named, with their email address where the API answers it, and Add, a form that adds them and goes
    back to the course's page. A refused search is shown under the box, and a refused addition at the top,
    each in the server's words.

    The course's page opens it in a modal that stays open while a search, or a page of the people found,
    is drawn in it (data-mh-modal-stays); Add closes it and redraws the instructors on the page under it.
    With script off it is a page of its own, and Cancel leads back to the course.
--}}
@use('App\Http\Controllers\Admin\Courses\FindCourseInstructor')
<x-layouts.admin :title="FindCourseInstructor::TITLE" width="reading">
    <section class="mh-modal-page" data-mh-modal-body data-mh-modal-stays data-mh-modal-title="{{ FindCourseInstructor::TITLE }}" data-mh-modal-title-id="findInstructorTitle" aria-labelledby="findInstructorTitle" data-testid="findInstructorBody">
        <header class="mh-modal__header">
            <h1 class="mh-modal__title" id="findInstructorTitle">{{ FindCourseInstructor::TITLE }}</h1>
        </header>
        @include('admin.shared.done')
        <x-card title="Find a person" id="findTitle">
            <form method="get" action="{{ route('admin.courses.instructors.find', ['courseId' => $course->id]) }}" role="search" aria-label="Find a person">
                <label class="form-label" for="find">Name or email</label>
                <div class="input-group">
                    <input type="search" class="form-control" id="find" name="{{ FindCourseInstructor::FIND }}" value="{{ $find ?? '' }}" autocomplete="off">
                    <button type="submit" class="btn btn-primary">Search</button>
                </div>
            </form>
        </x-card>
        @if ($refusal !== null)
            <x-refusal :refusal="$refusal" />
        @endif
        @if ($found !== null)
            <x-card title="Results" id="foundTitle" part="foundList" testid="found" flush>
                @if ($found->items === [])
                    <x-empty icon="user">No results.</x-empty>
                @else
                    <ul class="list-group list-group-flush">
                        @foreach ($found->items as $person)
                            <li class="list-group-item d-flex flex-wrap align-items-center gap-2" data-testid="foundPerson">
                                <span class="me-auto">
                                    {{ $person->displayName }}
                                    @if (is_string($person->email))
                                        <span class="text-secondary d-block">{{ $person->email }}</span>
                                    @endif
                                </span>
                                <form method="post" action="{{ route('admin.courses.instructors.add', ['courseId' => $course->id, 'personId' => $person->id]) }}" class="m-0" data-mh-page>
                                    @csrf
                                    @method('put')
                                    <button type="submit" class="btn btn-outline-primary btn-sm" data-testid="addThisInstructor">Add<span class="visually-hidden"> {{ $person->displayName }}</span></button>
                                </form>
                            </li>
                        @endforeach
                    </ul>
                @endif
                <x-admin.pager target="foundList" :list="$found" :cursor="$found->nextCursor" :name="FindCourseInstructor::CURSOR" :filters="[FindCourseInstructor::FIND]" label="Pages of the people found" :footer="true" />
            </x-card>
        @endif
        <footer class="mh-modal__actions">
            <a class="btn btn-link" href="{{ route('admin.courses.show', ['courseId' => $course->id]) }}" data-mh-modal-close>Cancel</a>
        </footer>
    </section>
</x-layouts.admin>
