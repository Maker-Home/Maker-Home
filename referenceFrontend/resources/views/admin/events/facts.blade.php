{{--
    An event's facts, as the form that makes an event and the form that changes one both ask them
    (App\Http\Controllers\Admin\Events\EventInput; docs/design.md EVT-1, R570). First its course or none.
    A general event, which has no course, then states what it is and its rules: its title, its text, its
    categories as boxes that can each be ticked, who can come (<x-who-can-come>) and the waiver. A class
    states none of those, since they are its course's: on a class's form they are drawn read only, from the
    course, with a link to the course where they are changed ($class, the class as the API answered it).
    Then what is the event's own: whether it is a private use of a room, its registration (required here,
    not needed, or on another site, each a radio button with a short line where it needs one), and, where
    people register here, its prices, its seats and the guests each person may bring; and a note for this
    one event. A field left empty is
    sent as no value, so the server fills it.

    $form is the form's name, which its refusal names; $values the value of each field as the page is
    drawn, by its dotted name (empty for none chosen); $courses and $categories the lists the API gave, or
    a ShownRefusal; $keptCourse and $keptCategories the course and categories the event names already,
    offered even where they were retired since; $courseLeftLabel, where not null, is what the course's
    empty choice says (the event started from is kept); $courseFixed, where true, draws the course as words,
    since a published event's course does not change; $group who can come as a general event's page drew it,
    or null for a new event; $type what type the event drawn for or started from is (EventInput::TYPE), or
    empty; $privateOffered whether private is offered, which it is not on a published event; $fromLabel,
    where not null, says under each choice that one left unchosen is the event's it starts from; $currency
    the organization's currency, in which prices are typed, or null where it could not be read.

    Fields that do not fit a choice are marked data-mh-shown-when, which assets/formFits.js reads: with
    script they are hidden, and with script off they show and the frontend sends nothing that does not fit.
    A general event's facts stand on a new event's form whatever course is chosen, and are not sent for a
    class.
--}}
@use('App\ApiClient\EventRegistration')
@use('App\Http\Controllers\Admin\Events\EventInput')
@use('App\Support\Api\ShownRefusal')
@php
    $refused = $faults->form === $form;
    $now = static function (string $field) use ($refused, $values): string {
        if (! $refused) {
            return $values[$field] ?? '';
        }
        $old = old($field);

        return is_scalar($old) ? (string) $old : '';
    };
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
    $registrationChoices = [
        EventRegistration::Here->value => ['Required: people register here', null],
        EventRegistration::None->value => ['Not needed: just show up', 'It is free.'],
        EventRegistration::Elsewhere->value => ['On another site: sign-up is elsewhere', 'Say where in the event\'s text.'],
    ];
    $isClass = $class !== null;
@endphp
<input type="hidden" name="{{ EventInput::TYPE }}" value="{{ $type }}">
@if ($courseFixed && $keptCourse !== null)
    <div class="mb-3" data-testid="courseFixed">
        <span class="form-label d-block">Course</span>
        <p class="mb-0">A class of <a href="{{ route('admin.courses.show', ['courseId' => $keptCourse->id]) }}">{{ $keptCourse->name }}</a>. A published event keeps its course.</p>
    </div>
@else
    <div class="mb-3">
        <label class="form-label" for="{{ $form }}-courseId">Course</label>
        <select @class(['form-select', 'is-invalid' => $fault('courseId') !== null]) id="{{ $form }}-courseId" name="courseId" aria-describedby="{{ $form }}-courseId-hint">
            @if ($courseLeftLabel !== null)
                <option value="" @selected($now('courseId') === '')>{{ $courseLeftLabel }}</option>
            @endif
            <option value="{{ $noCourse }}" @selected($now('courseId') === $noCourse)>None: a general event</option>
            @foreach ($offeredCourses as $courseId => $courseName)
                <option value="{{ $courseId }}" @selected($now('courseId') === $courseId)>A class of {{ $courseName }}</option>
            @endforeach
        </select>
        @if ($fault('courseId') !== null)
            <div class="invalid-feedback">{{ $fault('courseId') }}</div>
        @endif
        <div class="form-hint" id="{{ $form }}-courseId-hint">
            A class is what its course is: its name, text, categories, who can come and the waiver are the course's, and change on the course.
            @if ($form === 'event')
                It takes what you leave empty of the prices, the length and the seats from its course, and they are then its own.
            @else
                The course changes only until the event is published, and nothing of the new course's prices or seats is taken.
            @endif
        </div>
        @if ($courses instanceof ShownRefusal)
            <x-refusal :refusal="$courses" />
        @endif
    </div>
@endif

@if ($isClass)
    <section class="mb-3" aria-labelledby="{{ $form }}-courseFacts" data-testid="classCourseFacts">
        <h3 class="h4" id="{{ $form }}-courseFacts">From its course</h3>
        <p class="mb-1"><strong>{{ $class->title }}</strong></p>
        @foreach (array_filter(explode("\n", (string) $class->description), static fn (string $line): bool => trim($line) !== '') as $line)
            <p class="text-secondary mb-1">{{ $line }}</p>
        @endforeach
        <p class="mb-2">Categories: {{ ($class->categories ?? []) === [] ? 'none' : implode(', ', array_map(static fn ($category): string => $category->name, $class->categories ?? [])) }}. Asks the liability waiver: {{ $class->waiverAsked ? 'yes' : 'no' }}.</p>
        <x-who-can-come :form="$form" :faults="$faults" :group="$class->whoCanCome" :read-only="true" :course="$class->course === null ? null : route('admin.courses.show', ['courseId' => $class->course->id])" testid="classWhoCanCome" />
    </section>
@else
    <div data-testid="generalFacts">
        @if (! $courseFixed && $keptCourse === null)
            <p class="form-hint mt-0">For a general event alone. A class is sent none of these: it takes them from its course.</p>
        @endif
        @include('admin.shared.field', ['form' => $form, 'field' => 'title', 'name' => 'title', 'label' => 'Title', 'value' => $values['title'] ?? '', 'hint' => 'A general event\'s name. A class is called by its course\'s name.'])

        @include('admin.shared.field', ['form' => $form, 'field' => 'description', 'name' => 'description', 'label' => 'What it is', 'type' => 'textarea', 'value' => $values['description'] ?? '', 'hint' => 'Plain text.'.($fromLabel !== null ? ' Left empty, it is the text of the event it starts from.' : '')])

        <fieldset class="mb-3">
            <legend class="form-label">Categories</legend>
            @forelse ($offeredCategories as $categoryId => $categoryName)
                <label class="form-check">
                    <input @class(['form-check-input', 'is-invalid' => $fault('categoryIds') !== null]) type="checkbox" name="categoryIds[]" value="{{ $categoryId }}" @checked(in_array($categoryId, $ticked, true))>
                    <span class="form-check-label">{{ $categoryName }}</span>
                </label>
            @empty
                <p class="text-secondary mb-1">No category is set up yet. An admin who keeps the categories makes one first.</p>
            @endforelse
            @if ($fault('categoryIds') !== null)
                <div class="invalid-feedback d-block">{{ $fault('categoryIds') }}</div>
            @endif
            <div class="form-hint">One or more, up to eight.{{ $fromLabel !== null ? ' None ticked keeps the categories of the event it starts from.' : '' }}</div>
            @if ($categories instanceof ShownRefusal)
                <x-refusal :refusal="$categories" />
            @endif
        </fieldset>

        <x-who-can-come :form="$form" :faults="$faults" :group="$group" testid="eventWhoCanCome" />

        <div class="mb-3">
            <x-choices name="waiverAsked" id="{{ $form }}-waiverAsked" label="Asks the liability waiver" :value="$now('waiverAsked')" :choices="['1' => 'Yes', '0' => 'No']" />
            @if ($fault('waiverAsked') !== null)
                <div class="invalid-feedback d-block">{{ $fault('waiverAsked') }}</div>
            @endif
            @if ($fromLabel !== null)
                <div class="form-hint">{{ $fromLabel }}</div>
            @endif
        </div>
    </div>
@endif

@if ($privateOffered)
    <div class="mb-3">
        <x-choices name="private" id="{{ $form }}-private" label="A private use of a room" :value="$now('private')" :choices="['0' => 'No', '1' => 'Yes']" />
        @if ($fault('private') !== null)
            <div class="invalid-feedback d-block">{{ $fault('private') }}</div>
        @endif
        <div class="form-hint">A private event holds its room and only admins see it: it is on no calendar and is never published.</div>
    </div>
@endif

<fieldset class="mb-3" data-testid="registrationChoices">
    <legend class="form-label">Registration</legend>
    @foreach ($registrationChoices as $choiceValue => [$choiceLabel, $choiceLine])
        <label class="form-check" for="{{ $form }}-registration-{{ $loop->index }}">
            <input class="form-check-input" type="radio" id="{{ $form }}-registration-{{ $loop->index }}" name="registration" value="{{ $choiceValue }}" @checked($choiceValue === $now('registration'))>
            <span class="form-check-label">{{ $choiceLabel }}</span>
            @if ($choiceLine !== null)
                <span class="form-hint d-block mt-0">{{ $choiceLine }}</span>
            @endif
        </label>
    @endforeach
    @if ($fault('registration') !== null)
        <div class="invalid-feedback d-block">{{ $fault('registration') }}</div>
    @endif
    @if ($fromLabel !== null)
        <div class="form-hint">{{ $fromLabel }}</div>
    @endif
</fieldset>

<fieldset class="mb-3" data-mh-shown-when="registration:{{ EventRegistration::Here->value }}" data-testid="pricesAndSeats">
    <legend class="form-label">Prices and seats, where people register here</legend>
    <p class="form-hint mt-0">
        Each before tax{{ $currency !== null ? ', in '.$currency : '' }}. Give zero where it is free. Left empty, it is the course's{{ $fromLabel !== null ? ', or the price of the event it starts from' : '' }}.
        Where registration is not needed or is on another site, none is sent. An event for members takes no nonmember's price.
    </p>
    @include('admin.shared.field', ['form' => $form, 'field' => 'prices.member', 'name' => 'prices[member]', 'label' => 'A member\'s price', 'value' => $values['prices.member'] ?? '', 'autocomplete' => 'off'])
    @include('admin.shared.field', ['form' => $form, 'field' => 'prices.nonmember', 'name' => 'prices[nonmember]', 'label' => 'A nonmember\'s price', 'value' => $values['prices.nonmember'] ?? '', 'autocomplete' => 'off', 'hint' => 'Only for an event for members and nonmembers.'])
    @include('admin.shared.field', ['form' => $form, 'field' => 'prices.materialsFee', 'name' => 'prices[materialsFee]', 'label' => 'A materials fee', 'value' => $values['prices.materialsFee'] ?? '', 'autocomplete' => 'off', 'hint' => 'Beside either price, where one is charged.'])
    @include('admin.shared.field', ['form' => $form, 'field' => 'seats', 'name' => 'seats', 'label' => 'Seats', 'type' => 'number', 'value' => $values['seats'] ?? '', 'hint' => 'How many people may come. An instructor never takes a seat. '.($form === 'event' ? 'Left empty, it is the course\'s, or no limit.' : 'Empty is no limit.')])
    @include('admin.shared.field', ['form' => $form, 'field' => 'guestLimit', 'name' => 'guestLimit', 'label' => 'Guests each person may bring', 'type' => 'number', 'value' => $values['guestLimit'] ?? '', 'hint' => 'From 0 to 8. Each guest takes a seat and is not named. Only an event that is free, asks no waiver and is open to every age alone takes guests.'])
</fieldset>

@include('admin.shared.field', ['form' => $form, 'field' => 'note', 'name' => 'note', 'label' => 'A note for this one', 'type' => 'textarea', 'value' => $values['note'] ?? '', 'hint' => 'Plain text, shown with this event alone, such as what to bring this time. Left empty, there is none.'])
