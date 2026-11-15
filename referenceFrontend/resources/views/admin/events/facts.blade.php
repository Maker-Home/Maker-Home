{{--
    An event's facts, as the form that makes an event and the form that changes one both ask them
    (App\Http\Controllers\Admin\Events\EventInput): its title, its course or none, its text, its
    categories as boxes that can each be ticked, who it is for, how a person comes, and, where people
    register here, its prices and its seats; and whether it asks the waiver. A field left empty is sent as
    no value, so the server fills it.

    $form is the form's name, which its refusal names; $values the value of each field as the page is
    drawn, by its dotted name (empty for none chosen); $courses and $categories the lists the API gave, or
    a ShownRefusal; $keptCourse and $keptCategories the course and categories the event names already,
    offered even where they were retired since; $courseLeftLabel, where not null, is what the course's
    empty choice says (the event started from is kept); $audiences the audiences offered; $fromLabel, where
    not null, says under each choice that one left unchosen is the event's it starts from; $currency the
    organization's currency, in which prices are typed, or null where it could not be read.

    Fields that do not fit a choice are marked data-mh-shown-when, which assets/formFits.js reads: with
    script they are hidden, and with script off they show and the frontend sends nothing that does not fit.
--}}
@use('App\ApiClient\EventAudience')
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
    $noCourse = $courseLeftLabel !== null || $form !== 'event' ? EventInput::NO_COURSE : '';
    $fault = static fn (string $field): ?string => $faults->fieldFor($form, $field);
    $audienceWords = [
        EventAudience::Everyone->value => 'Everyone',
        EventAudience::Members->value => 'Members',
        EventAudience::Private->value => 'Private',
    ];
    $registrationWords = [
        EventRegistration::Here->value => 'Registers here',
        EventRegistration::None->value => 'Just comes',
        EventRegistration::Elsewhere->value => 'Signs up elsewhere',
    ];
@endphp
@include('admin.shared.field', ['form' => $form, 'field' => 'title', 'name' => 'title', 'label' => 'Title', 'required' => true, 'value' => $values['title'] ?? ''])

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
        @if ($form === 'event')
            A class takes what you leave empty from its course: the text, the prices, how long it lasts, the seats and the age lines. You see what it took on the event's page.
        @else
            Changing the course takes nothing from it: the event keeps its own facts.
        @endif
    </div>
    @if ($courses instanceof ShownRefusal)
        <x-refusal :refusal="$courses" />
    @endif
</div>

@include('admin.shared.field', ['form' => $form, 'field' => 'description', 'name' => 'description', 'label' => 'What it is', 'type' => 'textarea', 'value' => $values['description'] ?? '', 'hint' => $form === 'event' ? 'Plain text. Left empty, it is the course\'s text'.($fromLabel !== null ? ', or the text of the event it starts from' : '').'.' : 'Plain text.'])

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

<div class="mb-3">
    <x-choices name="audience" id="{{ $form }}-audience" label="Who it is for" :value="$now('audience')"
               :choices="array_intersect_key($audienceWords, array_flip(array_map(static fn (EventAudience $audience): string => $audience->value, $audiences)))" />
    @if ($fault('audience') !== null)
        <div class="invalid-feedback d-block">{{ $fault('audience') }}</div>
    @endif
    <div class="form-hint">
        Members are the people whose membership is in good standing or in its grace period.
        @if (in_array(EventAudience::Private, $audiences, true))
            Private holds its room and only admins see it: it is on no calendar and is never published. It is how a room is held for a private use.
        @else
            A published event is never made private: cancel it instead.
        @endif
        {{ $fromLabel }}
    </div>
</div>

<div class="mb-3">
    <x-choices name="registration" id="{{ $form }}-registration" label="How a person comes" :value="$now('registration')" :choices="$registrationWords" />
    @if ($fault('registration') !== null)
        <div class="invalid-feedback d-block">{{ $fault('registration') }}</div>
    @endif
    <div class="form-hint">
        Just comes: nobody signs up, and it is free. Signs up elsewhere: for an event run by others, whose text says how.
        {{ $fromLabel }}
    </div>
</div>

<fieldset class="mb-3" data-mh-shown-when="registration:{{ EventRegistration::Here->value }}" data-testid="pricesAndSeats">
    <legend class="form-label">Prices and seats, where people register here</legend>
    <p class="form-hint mt-0">
        Each before tax{{ $currency !== null ? ', in '.$currency : '' }}. Give zero where it is free. Left empty, it is the course's{{ $fromLabel !== null ? ', or the price of the event it starts from' : '' }}.
        Where people just come or sign up elsewhere, none is sent.
    </p>
    @include('admin.shared.field', ['form' => $form, 'field' => 'prices.member', 'name' => 'prices[member]', 'label' => 'A member\'s price', 'value' => $values['prices.member'] ?? '', 'autocomplete' => 'off'])
    <div data-mh-shown-when="audience:{{ EventAudience::Everyone->value }}">
        @include('admin.shared.field', ['form' => $form, 'field' => 'prices.nonmember', 'name' => 'prices[nonmember]', 'label' => 'A nonmember\'s price', 'value' => $values['prices.nonmember'] ?? '', 'autocomplete' => 'off', 'hint' => 'Only for an event for everyone.'])
    </div>
    @include('admin.shared.field', ['form' => $form, 'field' => 'prices.materialsFee', 'name' => 'prices[materialsFee]', 'label' => 'A materials fee', 'value' => $values['prices.materialsFee'] ?? '', 'autocomplete' => 'off', 'hint' => 'Beside either price, where one is charged.'])
    @include('admin.shared.field', ['form' => $form, 'field' => 'seats', 'name' => 'seats', 'label' => 'Seats', 'type' => 'number', 'value' => $values['seats'] ?? '', 'hint' => 'How many people may come. An instructor never takes a seat. '.($form === 'event' ? 'Left empty, it is the course\'s, or no limit.' : 'Empty is no limit.')])
</fieldset>

<div class="mb-3">
    <x-choices name="waiverAsked" id="{{ $form }}-waiverAsked" label="Asks the liability waiver" :value="$now('waiverAsked')" :choices="['1' => 'Yes', '0' => 'No']" />
    @if ($fault('waiverAsked') !== null)
        <div class="invalid-feedback d-block">{{ $fault('waiverAsked') }}</div>
    @endif
    @if ($fromLabel !== null)
        <div class="form-hint">{{ $fromLabel }}</div>
    @endif
</div>
