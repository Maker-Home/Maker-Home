{{--
    An event's facts, as the form that makes an event and the form that changes one both ask them
    (App\Http\Controllers\Admin\Events\EventInput; docs/design.md EVT-1, R570). First its course or none.
    A general event, which has no course, then states what it is and its rules: its title, its text, its
    categories as boxes that can each be ticked, who can come (<x-who-can-come>) and whether agreements are required. A class
    states none of those, since they are its course's: where the course is known as the form is drawn they
    are drawn read only, with a link to the course where they are changed, from $class, the class as the API
    answered it, or, on Schedule a class, from $classCourse; and none is asked.
    Then what is the event's own: whether it is a private use of an area, its registration (required here,
    not needed, or on another site, each a radio button with a short line where it needs one), and, where
    people register here, the guests each person may bring, when a seat frees whether everyone on the
    waiting list is messaged or it is offered to the next in line (chosen as the event has it, or, for a new
    event, as the organization's default) and, for a general event, its pricing levels and seats;
    and a note for this one event. A class's prices, materials fee, seats and duration are its course's:
    they are drawn read only from $classCourse, the course as readCourse answered it (or a ShownRefusal, or
    null where no course is known yet), with a link to the course. A field left empty is sent as no value,
    so the server fills it.

    $form is the form's name, which its refusal names; $values the value of each field as the page is
    drawn, by its dotted name (empty for none chosen); $courses and $categories the lists the API gave, or
    a ShownRefusal; $keptCourse and $keptCategories the course and categories the event names already,
    offered even where they were retired since; $courseLeftLabel, where not null, is what the course's
    empty choice says (the event started from is kept); $courseFixed, where true, draws the course as words,
    since a published event's course does not change; $courseKnown, where true, draws the course as words
    and sends it in a hidden field, since Schedule a class and Duplicate of a class are for the course they
    were opened for, and only New event chooses one; $group who can come as a general event's page drew it,
    or null for a new event; $type what type the event drawn for or started from is (EventInput::TYPE), or
    empty; $privateOffered whether private is offered, which it is not on a published event; $fromLabel,
    where not null, says under each choice that one left unchosen is the event's it starts from; $currency
    the organization's currency, in which prices are typed, or null where it could not be read; $levels the
    general event's pricing levels as the API answered them, which admin.shared.pricingLevels edits, or
    null for a new event; $ownPrices
    whether the general event's price and seat fields are drawn, which they are not where the course is
    known as the form is drawn; $taxChoices, beside them, the tax classes of the tax table for the seat and
    the materials fee (App\Http\Controllers\Admin\Events\EventTaxClasses::choices()), or null where
    none is asked, as for a class. After the materials fee, the tax class of the seat and of the materials fee, each a
    select of the table's classes with the class of its type as its empty choice, and on whose advice,
    drawn as the Store item's form draws its own: only while at least one class is taxed, disabled with
    the kit's sentence for a person who may not set them, and the table's refusal in their place where it
    could not be read. A class's form draws none of them: its lines are its course's. It draws its course's
    two classes read only beside its course's prices instead, from $classTaxClasses
    (App\Http\Controllers\Admin\Courses\CourseTaxClasses::forClass()), null where the course's answer
    gives none.

    Fields that do not fit a choice are marked data-mh-shown-when, which assets/formFits.js reads: with
    script they are hidden, and with script off they show and the frontend sends nothing that does not fit.
    A general event's facts and its price and seat fields hide while a course is chosen, the course's read
    only facts and prices while another is, and one line stands in their place while a course is chosen
    whose facts are not drawn. None of the general event's facts is sent for a class.

    After a refusal of the form, each field is drawn as it was typed, unless $typedKept is false: the
    refusal kept nothing typed, and the fields are drawn from $values, the record as it now stands.
--}}
@use('App\ApiClient\Course')
@use('App\ApiClient\EventRegistration')
@use('App\ApiClient\InvoiceLineType')
@use('App\Http\Controllers\Admin\Courses\CourseWords')
@use('App\Support\Admin\Events\EventWords')
@use('App\Http\Controllers\Admin\Events\EventInput')
@use('App\Http\Controllers\Admin\Events\EventTaxClasses')
@use('App\Support\Api\ShownRefusal')
@use('App\Support\Kit\NoPermission')
@php
    $refused = $faults->form === $form && ($typedKept ?? true);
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
    ];
    $isClass = $class !== null;
    $courseChosen = ! ($courseFixed && $keptCourse !== null) && ! $courseKnown;
    $leftIsClass = $courseLeftLabel !== null && $type === EventInput::CLASS_TYPE;
    $leftIsGeneral = $courseLeftLabel !== null && $type !== EventInput::CLASS_TYPE;
    $classCourseId = $classCourse instanceof Course ? $classCourse->id : ($class?->course?->id ?? $keptCourse?->id);
    $classPricesWhen = $courseChosen && $classCourseId !== null ? 'courseId:'.($leftIsClass ? ' ' : '').$classCourseId : null;
    $ownPricesWhen = $courseChosen ? 'courseId:'.($leftIsGeneral ? ' ' : '').$noCourse : null;
    $scheduledCourse = ! $isClass ? $classCourse : null;
    $otherCourses = array_values(array_filter(array_map('strval', array_keys($offeredCourses)), static fn (string $courseId): bool => $courseId !== $classCourseId));
    $courseLineWhen = $courseChosen && $otherCourses !== [] ? 'courseId:'.implode(' ', $otherCourses) : null;
    $knownCourseName = $classCourse instanceof Course ? $classCourse->name : $class?->course?->name;
@endphp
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
            A class is what its course is: its name, text, categories, who can attend, whether agreements are required, its prices, its duration and its seats are the course's, and change on the course.
            @if ($form !== 'event')
                The course changes only until the event is published.
            @endif
        </div>
        @if ($courses instanceof ShownRefusal)
            <x-refusal :refusal="$courses" />
        @endif
    </div>
@endif

@if ($courseLineWhen !== null)
    <p class="form-hint mb-3" data-testid="courseFactsLine" data-mh-shown-when="{{ $courseLineWhen }}">Its name, description, categories, who can attend, whether agreements are required, prices, duration and seats are the course's.</p>
@endif
@if ($isClass || $scheduledCourse !== null)
    @php
        $facts = $scheduledCourse instanceof Course ? $scheduledCourse : $class;
        $factsCourseId = $scheduledCourse instanceof Course ? $scheduledCourse->id : $class?->course?->id;
    @endphp
    <section class="mb-3" aria-labelledby="{{ $form }}-courseFacts" data-testid="classCourseFacts"@if ($classPricesWhen !== null) data-mh-shown-when="{{ $classPricesWhen }}"@endif>
        <h3 class="h4" id="{{ $form }}-courseFacts">From its course</h3>
        @if ($scheduledCourse instanceof ShownRefusal)
            <x-refusal :refusal="$scheduledCourse" />
        @else
            <p class="mb-1"><strong>{{ $facts instanceof Course ? $facts->name : $facts->title }}</strong></p>
            @foreach (array_filter(explode("\n", (string) $facts->description), static fn (string $line): bool => trim($line) !== '') as $line)
                <p class="text-secondary mb-1">{{ $line }}</p>
            @endforeach
            <p class="mb-2">Categories: {{ ($facts->categories ?? []) === [] ? 'none' : implode(', ', array_map(static fn ($category): string => $category->name, $facts->categories ?? [])) }}. Agreements required: {{ $facts->agreementsAsked ? 'yes' : 'no' }}.</p>
            <x-who-can-come :form="$form" :faults="$faults" :group="$facts->whoCanCome" :read-only="true" :course="$factsCourseId === null ? null : route('admin.courses.show', ['courseId' => $factsCourseId])" testid="classWhoCanCome" />
        @endif
    </section>
@else
    <div data-testid="generalFacts"@if ($ownPricesWhen !== null) data-mh-shown-when="{{ $ownPricesWhen }}"@endif>
        @if (! $courseFixed && $keptCourse === null)
            <p class="form-hint mt-0">For a general event alone. A class is sent none of these: it takes them from its course.</p>
        @endif
        <x-field :form="$form" :faults="$faults" field="title" label="Title" :value="$values['title'] ?? ''" hint="A general event's name. A class is called by its course's name." />

        <x-field :form="$form" :faults="$faults" field="description" label="What it is" type="textarea" :value="$values['description'] ?? ''" :hint="'Plain text.'.($fromLabel !== null ? ' Left empty, it is the text of the event it starts from.' : '')" />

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

        <x-who-can-come :form="$form" :faults="$faults" :group="$group" testid="eventWhoCanCome" />

        <div class="mb-3">
            <x-choices name="agreementsAsked" id="{{ $form }}-agreementsAsked" label="Agreements required" :value="$now('agreementsAsked')" :choices="['1' => 'Yes', '0' => 'No']" />
            @if ($fault('agreementsAsked') !== null)
                <div class="invalid-feedback d-block" data-testid="agreementsAskedRefused">{{ $fault('agreementsAsked') }}</div>
            @endif
            <div class="form-hint">The event asks the agreements of the place it is held in, and none online. The doors there ask them either way. An event that asks them takes no guests.</div>
            @if ($fromLabel !== null)
                <div class="form-hint">{{ $fromLabel }}</div>
            @endif
        </div>
    </div>
@endif

@if ($privateOffered)
    <div class="mb-3">
        <x-choices name="private" id="{{ $form }}-private" label="A private use of an area" :value="$now('private')" :choices="['0' => 'No', '1' => 'Yes']" />
        @if ($fault('private') !== null)
            <div class="invalid-feedback d-block">{{ $fault('private') }}</div>
        @endif
        <div class="form-hint">A private event books its area and only admins see it: it is on no calendar and is never published.</div>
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
    @if ($classCourse !== null)
        <div class="mb-3" data-testid="classPricesAndSeats"@if ($classPricesWhen !== null) data-mh-shown-when="{{ $classPricesWhen }}"@endif>
            @if ($classCourse instanceof ShownRefusal)
                <x-refusal :refusal="$classCourse" />
            @else
                <dl class="row mb-1">
                    @php
                        $classLevels = CourseWords::offered($classCourse->pricingLevels);
                    @endphp
                    @if (count($classLevels) <= 1)
                        <dt class="col-7">A member's price</dt><dd class="col-5" data-testid="classMemberPrice">{{ CourseWords::price(($classLevels[0] ?? null)?->memberPrice) }}</dd>
                        <dt class="col-7">A nonmember's price</dt><dd class="col-5" data-testid="classNonmemberPrice">{{ CourseWords::price(($classLevels[0] ?? null)?->nonmemberPrice) }}</dd>
                        <dt class="col-7">Materials fee</dt><dd class="col-5" data-testid="classMaterialsFee">{{ CourseWords::fee(($classLevels[0] ?? null)?->materialsFee) }}</dd>
                    @else
                        @foreach ($classLevels as $classLevel)
                            <dt class="col-7" data-testid="classPricingLevelName">{{ $classLevel->name }}</dt><dd class="col-5" data-testid="classPricingLevelPrices">{{ CourseWords::levelPrices($classLevel) }}</dd>
                        @endforeach
                    @endif
                    <dt class="col-7">Seats</dt><dd class="col-5" data-testid="classSeats">{{ CourseWords::seats($classCourse->seats) }}</dd>
                    <dt class="col-7">Duration of a meeting</dt><dd class="col-5" data-testid="classLength">{{ CourseWords::length($classCourse->lengthSeconds) }}</dd>
                    @foreach ($classTaxClasses['lines'] ?? [] as [$taxLine, $taxLabel, $taxName])
                        <dt class="col-7">{{ $taxLabel }}</dt><dd class="col-5" data-testid="classTaxClass-{{ $taxLine }}">{{ $taxName }}</dd>
                    @endforeach
                </dl>
                @if (($classTaxClasses['refusal'] ?? null) !== null)
                    <x-refusal :refusal="$classTaxClasses['refusal']" />
                @endif
                <p class="form-hint mb-0" data-testid="classPricesAndSeats-course">They are set on the course, for every class of it. <a href="{{ route('admin.courses.show', ['courseId' => $classCourse->id]) }}">Edit them on the course</a>.</p>
            @endif
        </div>
    @endif
    @if ($ownPrices)
        <div data-testid="ownPricesAndSeats"@if ($ownPricesWhen !== null) data-mh-shown-when="{{ $ownPricesWhen }}"@endif>
            <p class="form-hint mt-0">
                {{ $fromLabel !== null ? 'Left empty, its pricing levels are those of the event it starts from. ' : '' }}Where registration is not needed, none is sent. An event for members takes no nonmember's price.
            </p>
            @include('admin.shared.pricingLevels', ['form' => $form, 'levels' => $levels ?? null, 'currency' => $currency ?? '', 'nonmemberWhy' => 'Only for an event for members and nonmembers.'])
            @php
                $eventTaxLevels = \App\Support\Admin\Events\LevelTaxClasses::drawnLevels($levels ?? null);
            @endphp
            @if ($taxChoices !== null && $taxChoices['refusal'] !== null)
                <x-refusal :refusal="$taxChoices['refusal']" />
            @elseif ($taxChoices !== null && $taxChoices['classes'] !== null)
                <div data-testid="eventTaxClassFields">
                    @foreach ($eventTaxLevels as $taxLevel)
                        <fieldset class="mb-2" data-testid="taxClassLevel">
                            <legend class="form-label">{{ $taxLevel->name ?? 'Option '.($loop->index + 1) }}</legend>
                            @foreach ([[InvoiceLineType::ClassSeat, 'Tax class of the seat', 'As class seats'], [InvoiceLineType::MaterialsFee, 'Tax class of the materials fee', 'As materials fees']] as [$taxLine, $taxLabel, $taxDefault])
                                @php
                                    $taxHint = $taxChoices['mayTax'] ? null : NoPermission::WORDS;
                                    $taxField = \App\Support\Admin\Events\LevelTaxClasses::field($taxLevel->id, $taxLine);
                                    $taxId = $form.'-taxClasses-'.$taxLevel->id.'-'.$taxLine->value;
                                    $taxChosen = $now($taxField);
                                @endphp
                                <div class="mb-3">
                                    <label class="form-label" for="{{ $taxId }}">{{ $taxLabel }}</label>
                                    <select @class(['form-select', 'is-invalid' => $fault($taxField) !== null]) id="{{ $taxId }}" name="{{ EventTaxClasses::FIELD }}[{{ \App\Support\Admin\Events\LevelTaxClasses::LEVELS }}][{{ $taxLevel->id }}][{{ $taxLine->value }}]" data-testid="taxClass-{{ $taxLevel->id }}-{{ $taxLine->value }}" {{ $taxChoices['mayTax'] ? '' : 'disabled' }} @if ($taxHint !== null) aria-describedby="{{ $taxId }}-hint" @endif>
                                        @if ($taxChoices['classes'] !== [] || $taxChosen === '')
                                            <option value="" @selected($taxChosen === '')>{{ $taxDefault }}</option>
                                        @endif
                                        @foreach ($taxChoices['classes'] as $taxClass)
                                            <option value="{{ $taxClass->key }}" @selected($taxChosen === $taxClass->key)>{{ $taxClass->name }}{{ $taxClass->taxed ? '' : ' (not taxed)' }}</option>
                                        @endforeach
                                    </select>
                                    @if ($taxHint !== null)
                                        <div class="form-hint" id="{{ $taxId }}-hint">{{ $taxHint }}</div>
                                    @endif
                                    @if ($fault($taxField) !== null)
                                        <div class="invalid-feedback d-block">{{ $fault($taxField) }}</div>
                                    @endif
                                </div>
                            @endforeach
                        </fieldset>
                    @endforeach
                    @foreach ($eventTaxLevels !== [] ? [] : [[InvoiceLineType::ClassSeat, 'Tax class of the seat', 'As class seats'], [InvoiceLineType::MaterialsFee, 'Tax class of the materials fee', 'As materials fees']] as [$taxLine, $taxLabel, $taxDefault])
                        @php
                            $taxHint = $taxChoices['mayTax'] ? null : NoPermission::WORDS;
                            $taxField = EventTaxClasses::FIELD.'.'.$taxLine->value;
                            $taxId = $form.'-'.EventTaxClasses::FIELD.'-'.$taxLine->value;
                            $taxChosen = $now($taxField);
                        @endphp
                        <div class="mb-3">
                            <label class="form-label" for="{{ $taxId }}">{{ $taxLabel }}</label>
                            <select @class(['form-select', 'is-invalid' => $fault($taxField) !== null]) id="{{ $taxId }}" name="{{ EventTaxClasses::FIELD }}[{{ $taxLine->value }}]" data-testid="taxClass-{{ $taxLine->value }}" {{ $taxChoices['mayTax'] ? '' : 'disabled' }} @if ($taxHint !== null) aria-describedby="{{ $taxId }}-hint" @endif>
                                @if ($taxChoices['classes'] !== [] || $taxChosen === '')
                                    <option value="" @selected($taxChosen === '')>{{ $taxDefault }}</option>
                                @endif
                                @foreach ($taxChoices['classes'] as $taxClass)
                                    <option value="{{ $taxClass->key }}" @selected($taxChosen === $taxClass->key)>{{ $taxClass->name }}{{ $taxClass->taxed ? '' : ' (not taxed)' }}</option>
                                @endforeach
                            </select>
                            @if ($taxHint !== null)
                                <div class="form-hint" id="{{ $taxId }}-hint">{{ $taxHint }}</div>
                            @endif
                            @if ($fault($taxField) !== null)
                                <div class="invalid-feedback d-block">{{ $fault($taxField) }}</div>
                            @endif
                        </div>
                    @endforeach
                    <x-field :form="$form" :faults="$faults" :field="EventTaxClasses::ADVISED_BY" :name="EventTaxClasses::ADVISED_BY" label="Advised by" value="" autocomplete="off" :no-permission="! $taxChoices['mayTax']" />
                </div>
            @endif
            <x-field :form="$form" :faults="$faults" field="seats" label="Seats" type="number" :value="$values['seats'] ?? ''" :hint="'How many people may attend. An instructor never takes a seat. '.($fromLabel !== null ? 'Left empty, it is as in the event it starts from.' : 'Empty is no limit.')" />
            <x-field :form="$form" :faults="$faults" :field="\App\Http\Controllers\Admin\Events\EventInput::CHANGE_HOURS" label="Change of option, hours before the event" type="number" :value="$values[\App\Http\Controllers\Admin\Events\EventInput::CHANGE_HOURS] ?? ''" :hint="\App\Support\Admin\Events\PricingLevelForm::CHANGE_HOURS_HINT" />
        </div>
    @endif
    <x-field :form="$form" :faults="$faults" field="guestLimit" label="Guests each person may bring" type="number" :value="$values['guestLimit'] ?? ''" hint="From 0 to 8. Each guest takes a seat and is not named. Only an event that is free, requires no agreements and is open to every age alone takes guests." />
    <div class="mb-3" data-testid="waitlistModeChoices">
        <x-choices name="waitlistMode" id="{{ $form }}-waitlistMode" label="When a seat frees" :value="$now('waitlistMode')" :choices="EventWords::WAITLIST_MODES" />
        @if ($fault('waitlistMode') !== null)
            <div class="invalid-feedback d-block">{{ $fault('waitlistMode') }}</div>
        @endif
    </div>
</fieldset>

<x-field :form="$form" :faults="$faults" field="note" label="A note for this one" type="textarea" :value="$values['note'] ?? ''" hint="Plain text, shown with this event alone, such as what to bring this time. Left empty, there is none." />
