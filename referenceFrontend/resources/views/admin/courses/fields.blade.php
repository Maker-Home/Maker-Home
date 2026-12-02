{{--
    A course's fields for the form 'course', named as the course operations name them, but the length,
    typed in minutes and sent in seconds (App\Http\Controllers\Admin\Courses\CourseInput): what it is, its
    name, text and categories; its rules, who can come (<x-who-can-come>) and whether agreements are required, which every class
    of it follows; and its pricing levels (admin.shared.pricingLevels), duration and seats, which every class of it takes. $course is the course they
    start from, or null for a new one; $currency is the organization's currency, which every price is typed
    in and which the form carries; $categories the categories the API lists, or a ShownRefusal. With a
    course, the form also carries what each field was drawn with, so that only what is chosen otherwise is
    sent: its pricing levels are carried as one text, and sent whole where they were typed otherwise. A price left empty is not set: it is never sent as zero, which is free. Under who can come stand
    its certifications, ticked as the categories are, over those the admin may see ($certifications, a
    ShownRefusal, or null for an admin who may see none): what completing a class of it grants, and what a
    person must hold to register. A refusal is shown at its group. A group the admin may not change is
    drawn with the kit's sentence and never sent: Grants with its boxes disabled where $mayGrant is false (the admin may not call changeCertification),
    and each group with its heading and no box where the admin may see no certification. Roster is a
    choice among the roster types the API declares ($rosterTypes, or a ShownRefusal), by name: a new
    course starts on the standard roster, and a course keeps its own type chosen, a key no longer
    declared listed by itself and marked "(not installed)". It is drawn disabled with the kit's sentence,
    and never sent, for an admin who may not manage courses ($mayManage false). Under it, its roster scope
    and the fields its instructors can edit (admin/courses/rosterScopeFields.blade.php, from $editableFields). After
    the pricing levels, the tax class of the seat and of the materials fee of every class of it
    (admin/courses/taxClassFields.blade.php, from $taxChoices). Last, what a class's
    registrations open, the usual arrangement every class of it takes when it is made (R392): the one
    partial admin/shared/eventAccessFields.blade.php, offered from $accessChoices, which a new course draws
    as it starts and a course draws as the server answered it, with what it drew so a save sends it only
    where it differs, and under them that classes already scheduled keep their access. Where the server gives no access of the course, the fieldset says the kit's sentence
    and sends nothing.

    `$only` draws one part of them, where the course's page lays them out in its sections
    (admin/courses/show.blade.php): `about` (the hidden fields, the name, the description and the
    categories), `attend` (who can come, what a person must hold to register, and whether agreements are
    required), `grants`, `roster` (the roster type, its scope and the fields its instructors can edit),
    `prices` (the pricing levels to the seats) and `access`. Unset or null, it draws them all, in the
    order above, as the new course's form does. A list of choices stands in columns on the course's page
    (.mh-options).
--}}
@use('App\Http\Controllers\Admin\Courses\CourseInput')
@use('App\Support\Events\RosterTypeWords')
@php
    $form = 'course';
    $only ??= null;
    $shows = static fn (string $part): bool => $only === null || $only === $part;
    $drawn = $course === null ? null : [
        'name' => $course->name,
        'description' => $course->description,
        \App\Support\Admin\Events\PricingLevelForm::FIELD => \App\Support\Admin\Events\PricingLevelForm::signatureOf($course->pricingLevels),
        CourseInput::LENGTH => $course->lengthSeconds === null ? '' : (string) intdiv($course->lengthSeconds, CourseInput::MINUTE),
        'seats' => $course->seats === null ? '' : (string) $course->seats,
        CourseInput::CHANGE_HOURS => $course->pricingLevelChangeHoursBefore === null ? '' : (string) $course->pricingLevelChangeHoursBefore,
        \App\Support\Admin\Events\PricingLevelForm::KEEPS_FEE => $course->keepsMaterialsFee ? '1' : '0',
        CourseInput::CATEGORIES => implode(' ', array_map(static fn (\App\ApiClient\CalendarNamed $category): string => $category->id, $course->categories)),
        CourseInput::AGREEMENTS => $course->agreementsAsked ? '1' : '0',
        CourseInput::ROSTER_TYPE => $course->rosterType,
    ];
    $certificationIds = static fn (array $named): array => array_map(static fn (\App\ApiClient\Reference $certification): string => $certification->id, $named);
    $certificationGroups = [
        CourseInput::GRANTED => ['Grants', 'Completing a class of it grants these.', $course?->grantedCertifications ?? [], 'courseGrants', $certifications !== null && $mayGrant],
        CourseInput::REQUIRED => ['Required before registering', 'A person must hold these to register.', $course?->requiredCertifications ?? [], 'courseRequires', $certifications !== null],
    ];
    if ($drawn !== null) {
        foreach ($certificationGroups as $field => [, , $named, , $sent]) {
            if ($sent) {
                $drawn[$field] = implode(' ', $certificationIds($named));
            }
        }
    }
    $refused = $faults->form === $form;
    $ticked = $refused ? array_values(array_filter((array) old(CourseInput::CATEGORIES, []), 'is_string')) : ($course === null ? [] : array_map(static fn (\App\ApiClient\CalendarNamed $category): string => $category->id, $course->categories));
    $offered = [];
    foreach ($categories instanceof \App\Support\Api\ShownRefusal ? [] : $categories as $category) {
        $offered[$category->id] = $category->name;
    }
    foreach ($course?->categories ?? [] as $category) {
        $offered[$category->id] ??= $category->name;
    }
    $keepsFee = $refused && is_string(old(\App\Support\Admin\Events\PricingLevelForm::KEEPS_FEE)) ? old(\App\Support\Admin\Events\PricingLevelForm::KEEPS_FEE) : ($course !== null && $course->keepsMaterialsFee ? '1' : '0');
    $agreements = $refused && is_string(old(CourseInput::AGREEMENTS)) ? old(CourseInput::AGREEMENTS) : ($course === null || $course->agreementsAsked ? '1' : '0');
    $categoryFault = $faults->fieldFor($form, CourseInput::CATEGORIES);
    $rosterChoices = [];
    foreach ($rosterTypes instanceof \App\Support\Api\ShownRefusal ? [] : $rosterTypes as $rosterType) {
        $rosterChoices[$rosterType->key] = $rosterType->name;
    }
    if ($course !== null && ! isset($rosterChoices[$course->rosterType])) {
        $rosterChoices[$course->rosterType] = $course->rosterTypeDeclared ? $course->rosterType : $course->rosterType.' '.RosterTypeWords::NOT_INSTALLED_MARK;
    }
    $rosterChosen = $refused && is_string(old(CourseInput::ROSTER_TYPE)) ? old(CourseInput::ROSTER_TYPE) : ($course?->rosterType ?? RosterTypeWords::STANDARD);
    $rosterFault = $faults->fieldFor($form, CourseInput::ROSTER_TYPE);
@endphp
@if ($shows('about'))
<input type="hidden" name="{{ CourseInput::CURRENCY }}" value="{{ $currency }}">
@if ($drawn !== null)
    @foreach ($drawn as $field => $text)
        <input type="hidden" name="{{ CourseInput::DRAWN }}[{{ $field }}]" value="{{ $text }}">
    @endforeach
@endif
<x-field :form="$form" :faults="$faults" field="name" label="Name" :value="$course?->name ?? ''" required autocomplete="off" />
<x-field :form="$form" :faults="$faults" field="description" label="Description" type="textarea" :value="$course?->description ?? ''" hint="What every class of it is about, as plain text. Say here what a person needs before they attend." />
<fieldset class="mb-3" data-testid="courseCategories">
    <legend class="form-label">Categories</legend>
    @if ($offered !== [])
        <div class="mh-options">
            @foreach ($offered as $categoryId => $categoryName)
                <label class="form-check">
                    <input @class(['form-check-input', 'is-invalid' => $categoryFault !== null]) type="checkbox" name="{{ CourseInput::CATEGORIES }}[]" value="{{ $categoryId }}" @checked(in_array($categoryId, $ticked, true))>
                    <span class="form-check-label">{{ $categoryName }}</span>
                </label>
            @endforeach
        </div>
    @else
        <p class="text-secondary mb-1">No category is set up yet. An admin who keeps the categories creates one first.</p>
    @endif
    @if ($categoryFault !== null)
        <div class="invalid-feedback d-block">{{ $categoryFault }}</div>
    @endif
    <div class="form-hint">Every class of it is listed under these on the calendar. Up to eight.</div>
    @if ($categories instanceof \App\Support\Api\ShownRefusal)
        <x-refusal :refusal="$categories" />
    @endif
</fieldset>
@endif
@if ($shows('attend'))
<x-who-can-come :form="$form" :faults="$faults" :group="$course?->whoCanCome" testid="courseWhoCanCome" />
@endif
@foreach ($certificationGroups as $field => [$legend, $hint, $named, $testid, $sent])
    @continue(! $shows($field === CourseInput::GRANTED ? 'grants' : 'attend'))
    @php
        $offeredCertifications = [];
        foreach ($certifications instanceof \App\Support\Api\ShownRefusal || $certifications === null ? [] : $certifications as $certification) {
            $offeredCertifications[$certification->id] = $certification->name;
        }
        foreach ($named as $certification) {
            $offeredCertifications[$certification->id] ??= $certification->name;
        }
        $tickedCertifications = $refused ? array_values(array_filter((array) old($field, []), 'is_string')) : $certificationIds($named);
        $certificationFault = $faults->fieldFor($form, $field);
    @endphp
    <fieldset class="mb-3" data-testid="{{ $testid }}" @disabled(! $sent)>
        <legend class="form-label">{{ $legend }}</legend>
        @if ($certifications !== null && $offeredCertifications !== [])
            <div class="mh-options">
                @foreach ($offeredCertifications as $certificationId => $certificationName)
                    <label class="form-check">
                        <input @class(['form-check-input', 'is-invalid' => $certificationFault !== null]) type="checkbox" name="{{ $field }}[]" value="{{ $certificationId }}" @checked(in_array($certificationId, $tickedCertifications, true))>
                        <span class="form-check-label">{{ $certificationName }}</span>
                    </label>
                @endforeach
            </div>
        @elseif ($certifications !== null)
            <p class="text-secondary mb-1">No certification is set up yet.</p>
        @endif
        @if ($certificationFault !== null)
            <div class="invalid-feedback d-block">{{ $certificationFault }}</div>
        @endif
        <div class="form-hint">{{ $sent ? $hint : \App\Support\Kit\NoPermission::WORDS }}</div>
        @if ($certifications instanceof \App\Support\Api\ShownRefusal)
            <x-refusal :refusal="$certifications" />
        @endif
    </fieldset>
@endforeach
@if ($shows('roster'))
<div class="mb-3" data-testid="courseRosterType">
    <x-choices :name="CourseInput::ROSTER_TYPE" :id="$form.'-rosterType'" label="Roster" :value="$rosterChosen" :choices="$rosterChoices" :disabled="! $mayManage || $rosterChoices === []" />
    @if ($rosterFault !== null)
        <div class="invalid-feedback d-block" data-testid="rosterTypeRefused">{{ $rosterFault }}</div>
    @endif
    <div class="form-hint">{{ $mayManage ? 'The page this course\'s instructors use for each class\'s people. Onboarding opens the onboarding tool with them.' : \App\Support\Kit\NoPermission::WORDS }}</div>
    @if ($rosterTypes instanceof \App\Support\Api\ShownRefusal)
        <x-refusal :refusal="$rosterTypes" />
    @endif
</div>
@include('admin.courses.rosterScopeFields')
@endif
@if ($shows('attend'))
<div class="mb-3">
    <x-choices :name="CourseInput::AGREEMENTS" :id="$form.'-agreementsAsked'" label="Agreements required" :value="$agreements" :choices="['1' => 'Yes', '0' => 'No']" />
    <div class="form-hint">Each class asks the agreements of the place it is held in, and none online. The doors there ask them either way.</div>
</div>
@endif
@if ($shows('prices'))
@include('admin.shared.pricingLevels', ['form' => $form, 'levels' => $course?->pricingLevels, 'currency' => $currency, 'rowTaxChoices' => $course === null && $taxChoices !== null && $taxChoices['refusal'] === null && $taxChoices['classes'] !== null ? $taxChoices : null])
<x-field :form="$form" :faults="$faults" :field="CourseInput::CHANGE_HOURS" label="Change of option, hours before the class" type="number" :hint="\App\Support\Admin\Events\PricingLevelForm::CHANGE_HOURS_HINT" :value="$drawn[CourseInput::CHANGE_HOURS] ?? ''" />
@include('admin.shared.keepsMaterialsFee', ['form' => $form, 'faults' => $faults, 'value' => $keepsFee])
@include('admin.courses.taxClassFields')
<div class="row g-3">
    <div class="col-12 col-md-6">
        <x-field :form="$form" :faults="$faults" :field="CourseInput::LENGTH" :name="CourseInput::LENGTH" label="Duration of a meeting, in minutes" type="number" :value="$drawn[CourseInput::LENGTH] ?? ''" hint="Empty is not set." :api-field="CourseInput::LENGTH_SENT" />
    </div>
    <div class="col-12 col-md-6">
        <x-field :form="$form" :faults="$faults" field="seats" label="Seats" type="number" :value="$drawn['seats'] ?? ''" hint="The people who attend, never the instructor. Empty is no limit." />
    </div>
</div>
@endif
@if ($shows('access'))
    @if ($course === null || $course->access !== null)
        @include('admin.shared.eventAccessFields', ['accessForm' => $form, 'accessPrefix' => \App\Support\Admin\Events\EventAccessFields::GROUP.'.', 'access' => $course?->access, 'accessChoices' => $accessChoices, 'accessDrawn' => $course !== null, 'accessNote' => \App\Support\Admin\EventAccessWords::COURSE_KEEPS])
    @else
        <fieldset class="mb-3" data-testid="eventAccessFields" disabled>
            <legend class="form-label">Access</legend>
            <div class="form-hint">{{ \App\Support\Kit\NoPermission::WORDS }}</div>
        </fieldset>
    @endif
@endif
