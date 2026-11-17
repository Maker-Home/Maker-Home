{{--
    One person's entry in the member directory (App\Http\Controllers\Portal\Directory\ShowDirectoryEntry):
    their name, their photo where they chose to show it ($photo, a data: address the page's policy
    allows), each value of the organization's fields they chose to show, their pronouns among them where
    the organization offers such a field, and the courses they have completed, under a heading drawn only
    where there is one. Nothing else of them, and never an email address.
--}}
<x-layouts.portal :title="$entry->name" width="reading">
    <x-page-header :title="$entry->name" :back="$back" back-label="Directory" />
    <x-card title="What they show" id="entryTitle" testid="directoryEntry">
        @if ($photo !== null)
            <img class="img-fluid rounded mb-3" src="{{ $photo }}" alt="Photo of {{ $entry->name }}" data-testid="directoryPhoto">
        @endif
        @if ($entry->fields !== [])
            <dl class="row mb-0">
                @foreach ($entry->fields as $field)
                    <dt class="col-12 col-sm-5">{{ $field->name }}</dt>
                    <dd class="col-12 col-sm-7" data-testid="entryField">{{ $field->value }}</dd>
                @endforeach
            </dl>
        @elseif ($photo === null && ($entry->completedCourses ?? []) === [])
            <p class="mb-0" data-testid="entryNameOnly">They show their name alone.</p>
        @endif
        @if (($entry->completedCourses ?? []) !== [])
            <h3 class="h4 mt-3" id="completedCoursesTitle">Completed courses</h3>
            <ul class="mb-0" aria-labelledby="completedCoursesTitle" data-testid="completedCourses">
                @foreach ($entry->completedCourses as $course)
                    <li>{{ $course->name }}</li>
                @endforeach
            </ul>
        @endif
    </x-card>
</x-layouts.portal>
