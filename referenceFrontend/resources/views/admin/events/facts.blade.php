{{--
    An event's section Details, as the event's page asks it, a new event's among them
    (App\Http\Controllers\Admin\Events\EventInput; docs/design.md EVT-1, R570). First its course or none.
    A general event, which has no course, then states what it is: its title, its text and its categories
    as boxes that can each be ticked. Its text is Markdown, written in the documents' editor (the text area
    marked data-mh-document-editor with no files; the event's page loads admin.documents.editorAssets), and
    a class's course's text is drawn as a document's text is. A class states none of those, since they are its course's: where the
    course is known as the form is drawn they are drawn read only, with a link to the course where they are
    changed, from $class, the class as the API answered it, or, on Schedule a class, from $classCourse; and
    none is asked. Then whether it is a private use of an area, and a note for this one event. A field left
    empty is sent as no value, so the server fills it.

    It is drawn in parts, each where `parts` names it: `course`, the course or none, with the line that
    another course's facts are its own; `facts`, a class's course's facts or a general event's own; `private`;
    and `note`. The page draws the sections Who can attend (admin.events.whoCanAttend) and Registration and
    prices (admin.events.registrationAndPrices) itself, with what they share from
    App\Support\Admin\Events\EventDetailsDrawn.

    $form is the form's name, which its refusal names; $values the value of each field as the page is
    drawn, by its dotted name (empty for none chosen); $courses and $categories the lists the API gave, or
    a ShownRefusal; $keptCourse and $keptCategories the course and categories the event names already,
    offered even where they were retired since; $courseLeftLabel, where not null, is what the course's
    empty choice says (the event started from is kept); $courseFixed, where true, draws the course as words,
    since a published event's course does not change; $courseKnown, where true, draws the course as words
    and sends it in a hidden field, since Schedule a class and Duplicate of a class are for the course they
    were opened for, and only New event chooses one; $class the class drawn or started from, as the API
    answered it, or null; $classCourse its course or the course scheduled, as readCourse answered it, or a
    ShownRefusal, or null; $type what type the event drawn for or started from is (EventInput::TYPE), or
    empty; $privateOffered whether private is offered, which it is not on a published event; and
    $fromLabel, where not null, says under each choice that one left unchosen is the event's it starts from.

    Fields that do not fit a choice stand in <x-fits>, drawn by the course the form is drawn with, and the
    frontend sends nothing that does not fit. A general event's facts hide while a course is chosen, the course's read
    only facts and prices while another is, and one line stands in their place while a course is chosen
    whose facts are not drawn. None of the general event's facts is sent for a class.

    After a refusal of the form, each field is drawn as it was typed, unless $typedKept is false: the
    refusal kept nothing typed, and the fields are drawn from $values, the record as it now stands.
--}}
@use('App\ApiClient\Course')
@use('App\Http\Controllers\Admin\Events\EventInput')
@use('App\Support\Api\ShownRefusal')
@php
    $drawsPart = static fn (string $part): bool => in_array($part, $parts, true);
    $refused = $faults->form === $form && ($typedKept ?? true);
    $now = \App\Support\Admin\Events\EventDetailsDrawn::now(request(), $faults, $form, $typedKept ?? true, $values);
    $ticked = $refused ? (is_array(old('categoryIds')) ? array_filter(old('categoryIds'), 'is_string') : []) : explode(' ', $values['categoryIds'] ?? '');
    $courseList = $courses instanceof ShownRefusal ? [] : $courses;
    $categoryList = $categories instanceof ShownRefusal ? [] : $categories;
    $offeredCategories = [];
    foreach ($categoryList as $category) {
        $offeredCategories[$category->id] = $category->name;
    }
    foreach ($keptCategories as $category) {
        $offeredCategories[$category->id] ??= $category->name;
    }
    $offeredCourses = [];
    foreach ($courseList as $course) {
        $offeredCourses[$course->id] = $course->name;
    }
    if ($keptCourse !== null) {
        $offeredCourses[$keptCourse->id] ??= $keptCourse->name;
    }
    $noCourse = EventInput::NO_COURSE;
    $fault = static fn (string $field): ?string => $faults->fieldFor($form, $field);
    $isClass = $class !== null;
    $choice = \App\Support\Admin\Events\EventDetailsDrawn::courseChoice($class, $classCourse, $keptCourse, $courseFixed, $courseKnown, $courseLeftLabel, $type, array_map('strval', array_keys($offeredCourses)));
    $classCourseId = $choice['classCourseId'];
    $classPricesWhen = $choice['classPricesWhen'];
    $ownPricesWhen = $choice['ownPricesWhen'];
    $courseLineWhen = $choice['courseLineWhen'];
    $courseNow = \App\Support\Admin\Events\EventDetailsDrawn::courseNow($now('courseId'), $courseLeftLabel, array_map('strval', array_keys($offeredCourses)));
    $scheduledCourse = ! $isClass ? $classCourse : null;
    $knownCourseName = $classCourse instanceof Course ? $classCourse->name : $class?->course?->name;
@endphp
@if ($drawsPart('course'))
<input type="hidden" name="{{ EventInput::TYPE }}" value="{{ $type }}">
@if ($courseFixed && $keptCourse !== null)
    <div class="mb-3" data-testid="courseFixed">
        <span class="form-label d-block">Course</span>
        <p class="mb-0">A class of <a href="{{ route('admin.courses.show', ['courseId' => $keptCourse->id]) }}">{{ $keptCourse->name }}</a>. A published event keeps its course.</p>
    </div>
@elseif ($courseKnown && $classCourseId !== null)
    <div class="mb-3" data-testid="courseKnown">
        <input type="hidden" name="courseId" value="{{ $classCourseId }}">
        <span class="form-label d-block">Course</span>
        <p class="mb-0">A class of <a href="{{ route('admin.courses.show', ['courseId' => $classCourseId]) }}">{{ $knownCourseName ?? 'its course' }}</a>.</p>
    </div>
@else
    <x-field :form="$form" :faults="$faults" field="courseId" label="Course" type="select"
             :hint="'A class is what its course is: its name, text, categories, who can attend, its prices, its duration and its seats are the course\'s, and change on the course.'.($form !== 'event' ? ' The course changes only until the event is published.' : '')">
        @if ($courseLeftLabel !== null)
            <option value="" @selected($now('courseId') === '')>{{ $courseLeftLabel }}</option>
        @endif
        <option value="{{ $noCourse }}" @selected($now('courseId') === $noCourse)>None: a general event</option>
        @foreach ($offeredCourses as $courseId => $courseName)
            <option value="{{ $courseId }}" @selected($now('courseId') === $courseId)>A class of {{ $courseName }}</option>
        @endforeach
    </x-field>
    @if ($courses instanceof ShownRefusal)
        <div class="mb-3"><x-refusal :refusal="$courses" /></div>
    @endif
@endif

@if ($courseLineWhen !== null)
    <x-fits as="p" class="form-hint mb-3" data-testid="courseFactsLine" :when="$courseLineWhen" :current="$courseNow">Its name, description, categories, who can attend, prices, duration and seats are the course's.</x-fits>
@endif
@endif
@if ($drawsPart('facts'))
@if ($isClass || $scheduledCourse !== null)
    @php
        $facts = $scheduledCourse instanceof Course ? $scheduledCourse : $class;
    @endphp
    <x-fits as="section" class="mb-3" :aria-labelledby="$form.'-courseFacts'" data-testid="classCourseFacts" :when="$classPricesWhen" :current="$courseNow">
        <h3 class="h4" id="{{ $form }}-courseFacts">From its course</h3>
        @if ($scheduledCourse instanceof ShownRefusal)
            <x-refusal :refusal="$scheduledCourse" />
        @else
            <p class="mb-1"><strong>{{ $facts instanceof Course ? $facts->name : $facts->title }}</strong></p>
            @php
                $factsText = \App\Support\Portal\VersionBody::description($facts->description);
            @endphp
            @if (! $factsText->isEmpty())
                <div class="text-secondary mb-1" data-testid="classCourseDescription"><x-feature::documents.version-body :body="$factsText" :level="3" /></div>
            @endif
            <p class="mb-2">Categories: {{ ($facts->categories ?? []) === [] ? 'none' : implode(', ', array_map(static fn ($category): string => $category->name, $facts->categories ?? [])) }}.</p>
        @endif
    </x-fits>
@else
    <x-fits data-testid="generalFacts" :when="$ownPricesWhen" :current="$courseNow">
        @if (! $courseFixed && $keptCourse === null)
            <p class="form-hint mt-0">For a general event alone. A class is sent none of these: it takes them from its course.</p>
        @endif
        <x-field :form="$form" :faults="$faults" field="title" label="Title" width="long" :value="$values['title'] ?? ''" hint="A general event's name. A class is called by its course's name." />

        <x-field :form="$form" :faults="$faults" field="description" label="What it is" type="textarea" :value="$values['description'] ?? ''" :hint="'What a person reads about it before they come.'.($fromLabel !== null ? ' Left empty, it is the text of the event it starts from.' : '')" rows="8" data-mh-document-editor data-mh-document-files="[]" />

        <fieldset class="mb-3">
            <legend class="form-label">Categories</legend>
            @forelse ($offeredCategories as $categoryId => $categoryName)
                <label class="form-check">
                    <input @class(['form-check-input', 'is-invalid' => $fault('categoryIds') !== null]) type="checkbox" name="categoryIds[]" value="{{ $categoryId }}" @checked(in_array($categoryId, $ticked, true))>
                    <span class="form-check-label">{{ $categoryName }}</span>
                </label>
            @empty
                <p class="text-secondary mb-1">No category is set up yet. An admin who keeps the categories creates one first.</p>
            @endforelse
            @if ($fault('categoryIds') !== null)
                <div class="invalid-feedback d-block">{{ $fault('categoryIds') }}</div>
            @endif
            <div class="form-hint">One or more, up to eight.{{ $fromLabel !== null ? ' None ticked keeps the categories of the event it starts from.' : '' }}</div>
            @if ($categories instanceof ShownRefusal)
                <x-refusal :refusal="$categories" />
            @endif
        </fieldset>
    </x-fits>
@endif
@endif

@if ($privateOffered && $drawsPart('private'))
    <div class="mb-3">
        <x-choices name="private" id="{{ $form }}-private" label="A private use of an area" :value="$now('private')" :choices="['0' => 'No', '1' => 'Yes']" />
        @if ($fault('private') !== null)
            <div class="invalid-feedback d-block">{{ $fault('private') }}</div>
        @endif
        <div class="form-hint">A private event books its area and only admins see it: it is on no calendar and is never published.</div>
    </div>
@endif

@if ($drawsPart('note'))
<x-field :form="$form" :faults="$faults" field="note" label="A note for this one" type="textarea" :value="$values['note'] ?? ''" hint="Plain text, shown with this event alone, such as what to bring this time. Left empty, there is none." />
@endif
